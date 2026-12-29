<?php

namespace App\Services;

use App\Models\CodeDelivery;
use App\Models\School;
use App\Models\Staff;
use App\Models\Student;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Envoie à chacun ses codes, par SMS et par e-mail, et suit la réception. Un parent reçoit un seul message
 * avec son code et celui de chacun de ses enfants : les élèves n'ont pas de numéro à eux.
 */
class CodeDeliveryService
{
    /** Personnes par demande : la page en enchaîne plusieurs. */
    public const BATCH = 10;

    /** Sans confirmation après ce délai, on considère que le message n'est pas arrivé. */
    private const PATIENCE_HOURS = 24;

    public function __construct(private BrevoService $brevo) {}

    /** Numéro complet sans « + », ou null si aucun SMS ne peut y arriver. */
    public static function international(?string $phone): ?string
    {
        $written = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $written);
        $foreign = str_starts_with($written, '+') || str_starts_with($digits, '00');
        $digits = preg_replace('/^00/', '', $digits);
        if ($foreign && ! str_starts_with($digits, '241')) {
            return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
        }
        $local = SiblingService::key($phone);

        return $local !== null && strlen($local) === 8 ? '241'.$local : null;
    }

    public static function email(mixed $email): ?string
    {
        $email = is_string($email) ? Str::lower(trim($email)) : '';

        return strlen($email) <= 120 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public static function staffKey(Staff $staff): string
    {
        return 'p.'.$staff->uid;
    }

    public static function familyKey(Student $student): string
    {
        return 'f.'.substr(hash('sha256', $student->parent_key ?? $student->uid), 0, 40);
    }

    /**
     * Toutes les personnes de l'école avec l'état de leur envoi :
     * missing (ni téléphone ni e-mail), todo, waiting, received ou failed.
     *
     * @return Collection<string, array{key: string, name: string, detail: string, phone: ?string, email: ?string, to: array<string, ?string>, codes: array<string, ?string>, state: string, reason: ?string, channels: array<string, array{state: string, reason: ?string, id: ?string}>}>
     */
    public function people(School $school): Collection
    {
        $saved = CodeDelivery::query()->where('school_id', $school->id)->get()->keyBy(fn (CodeDelivery $d) => $d->recipient.'|'.$d->channel);
        $people = [];
        foreach ($school->staff()->where('disabled', false)->orderBy('name')->get() as $t) {
            $people[] = ['key' => self::staffKey($t), 'name' => $t->name, 'detail' => $t->roleName(), 'phone' => $t->phone, 'email' => $t->email, 'codes' => ['' => $t->invite_code]];
        }
        $families = $school->students()->orderBy('last_name')->orderBy('first_name')->get()->groupBy(fn (Student $s) => self::familyKey($s));
        foreach ($families as $key => $children) {
            $pick = fn (string $field) => $children->pluck($field)->filter()->first();
            $people[] = [
                'key' => $key, 'name' => $pick('parent_name') ?? 'Parent de '.$children[0]->fullName(), 'detail' => 'Parent de '.$children->map(fn (Student $s) => $s->fullName())->join(', '),
                'phone' => $pick('parent_phone'), 'email' => $pick('parent_email'),
                'codes' => ['' => $children[0]->parent_code] + $children->mapWithKeys(fn (Student $s) => [$s->uid => $s->student_code])->all(),
                'children' => $children->mapWithKeys(fn (Student $s) => [$s->uid => $s->first_name ?: $s->last_name])->all(),
            ];
        }

        return collect($people)->map(function (array $p) use ($saved) {
            $p['to'] = ['sms' => self::international($p['phone']), 'mail' => self::email($p['email'])];
            $p['channels'] = [];
            foreach (array_filter($p['to']) as $channel => $address) {
                $p['channels'][$channel] = $this->channel($saved->get($p['key'].'|'.$channel), $this->fingerprint($address, $p['codes']));
            }

            return $p + $this->summary($p['channels']);
        })->keyBy('key');
    }

    /** @return array{state: string, reason: ?string, id: ?string} */
    private function channel(?CodeDelivery $d, string $fingerprint): array
    {
        if ($d === null || ! hash_equals($d->fingerprint, $fingerprint)) {
            return ['state' => 'todo', 'reason' => null, 'id' => null];
        }
        if ($d->status === 'sent' && $d->sent_at->lt(now()->subHours(self::PATIENCE_HOURS))) {
            return ['state' => 'failed', 'reason' => 'Aucune confirmation après '.self::PATIENCE_HOURS.' h.', 'id' => $d->provider_id];
        }

        return ['state' => $d->status === 'sent' ? 'waiting' : $d->status, 'reason' => $d->reason, 'id' => $d->provider_id];
    }

    /**
     * Un seul message reçu suffit.
     *
     * @param  array<string, array{state: string, reason: ?string, id: ?string}>  $channels
     * @return array{state: string, reason: ?string}
     */
    private function summary(array $channels): array
    {
        $states = array_column($channels, 'state');
        $state = collect(['received', 'waiting', 'todo', 'failed'])->first(fn (string $s) => in_array($s, $states, true)) ?? 'missing';
        $names = ['sms' => 'SMS', 'mail' => 'E-mail'];
        $reasons = array_map(fn (string $c) => $names[$c].' : '.$channels[$c]['reason'], array_keys(array_filter($channels, fn (array $c) => $c['reason'] !== null)));

        return ['state' => $state, 'reason' => $state === 'failed' ? implode(' ', $reasons) : null];
    }

    /** @param  array<string, ?string>  $codes */
    private function fingerprint(string $address, array $codes): string
    {
        ksort($codes);

        return hash_hmac('sha256', $address.'|'.implode('|', $codes), (string) config('app.key'));
    }

    /**
     * Ce qui est déjà reçu ou en route ne repart pas, même si la page est ouverte deux fois.
     *
     * @param  list<string>  $keys
     */
    public function send(School $school, array $keys): int
    {
        return $this->alone($school, function () use ($school, $keys) {
            $people = $this->people($school)->only($keys);
            if ($people->contains(fn (array $p) => in_array(null, $p['codes'], true))) {
                app(AccountService::class)->fillCodes($school);
                $people = $this->people($school)->only($keys);
            }
            $messages = $rows = [];
            foreach ($people as $p) {
                foreach ($p['channels'] as $channel => $c) {
                    if (in_array($c['state'], ['todo', 'failed'], true)) {
                        $id = $p['key'].'|'.$channel;
                        $messages[$id] = ['channel' => $channel, 'to' => $p['to'][$channel], 'name' => $p['name'], 'subject' => 'Votre code Cartable241', 'text' => $this->text($school, $p, $channel)];
                        $rows[$id] = [$p['key'], $channel, $this->fingerprint($p['to'][$channel], $p['codes'])];
                    }
                }
            }
            if ($messages === []) {
                return 0;
            }

            ['results' => $results, 'stop' => $stop] = $this->brevo->send($messages);
            foreach ($results as $id => $r) {
                [$recipient, $channel, $fingerprint] = $rows[$id];
                CodeDelivery::query()->updateOrCreate(['school_id' => $school->id, 'recipient' => $recipient, 'channel' => $channel], [
                    'status' => $r['reason'] === null ? 'sent' : 'failed', 'fingerprint' => $fingerprint, 'provider_id' => $r['id'], 'reason' => $r['reason'], 'sent_at' => now(),
                ]);
            }
            if ($stop !== null) {
                throw new DomainException($stop);
            }

            return count(array_filter($results, fn (array $r) => $r['reason'] === null));
        });
    }

    /**
     * Demande à Brevo si les messages en attente sont arrivés.
     *
     * @param  list<string>  $keys
     * @return int messages dont l'état a changé
     */
    public function refresh(School $school, array $keys): int
    {
        $messages = [];
        foreach ($this->people($school)->only($keys) as $p) {
            foreach ($p['channels'] as $channel => $c) {
                if ($c['id'] && $c['state'] !== 'received') {
                    $messages[$p['key'].'|'.$channel] = ['channel' => $channel, 'to' => $p['to'][$channel], 'id' => $c['id']];
                }
            }
        }
        $changed = 0;
        foreach ($messages === [] ? [] : $this->brevo->outcomes($messages) as $id => $r) {
            [$recipient, $channel] = explode('|', $id);
            $row = CodeDelivery::query()->where(['school_id' => $school->id, 'recipient' => $recipient, 'channel' => $channel, 'provider_id' => $messages[$id]['id']])->first();
            $row?->fill(['status' => $r['received'] ? 'received' : 'failed', 'reason' => $r['reason']])->save();
            $changed += $row?->wasChanged() ? 1 : 0;
        }

        return $changed;
    }

    /** Complète le téléphone et l'e-mail d'une personne ; pour un parent, chez tous ses enfants. */
    public function saveContact(School $school, string $key, ?string $phone, ?string $email): void
    {
        DB::transaction(function () use ($school, $key, $phone, $email) {
            $school = School::query()->lockForUpdate()->findOrFail($school->id);
            $touch = fn (Staff|Student $r) => $r->forceFill(['client_updated_at' => max(now()->getTimestampMs(), (int) $r->client_updated_at + 1), 'rev' => ++$school->rev])->save();

            if (str_starts_with($key, 'p.')) {
                $staff = $school->staff()->where('uid', substr($key, 2))->firstOrFail();
                $touch($staff->fill(['phone' => $phone ?? $staff->phone, 'email' => $email]));
                $school->save();

                return;
            }
            $children = $school->students()->orderBy('id')->get()->filter(fn (Student $s) => self::familyKey($s) === $key);
            abort_if($children->isEmpty(), 404);
            $old = $children->first()->parent_key;
            $new = $phone === null ? $old : SiblingService::key($phone);
            $known = $new === null || $new === $old ? null : $school->students()->where('parent_key', $new)->orderBy('id')->get();
            $name = $known?->pluck('parent_name')->filter()->first();
            $email ??= $known?->pluck('parent_email')->filter()->first();
            foreach ($children as $child) {
                $touch($child->fill(['parent_phone' => $phone ?? $child->parent_phone, 'parent_key' => $new, 'parent_email' => $email, 'parent_name' => $name ?? $child->parent_name]));
            }
            foreach ($known ?? [] as $sibling) {
                if ($email !== null && $sibling->parent_email !== $email) {
                    $touch($sibling->fill(['parent_email' => $email]));
                }
            }
            if ($new !== $old) {
                app(SiblingService::class)->moved($children->first(), $old, $school);
            }
            $school->save();
        });
    }

    /** @param  array<string, mixed>  $p */
    private function text(School $school, array $p, string $channel): string
    {
        $codes = $p['codes'];
        $own = $codes[''];
        unset($codes['']);
        if ($channel === 'sms') {
            $lines = array_map(fn (string $uid) => ' Code de '.Str::limit($p['children'][$uid], 15, '').' : '.$codes[$uid].'.', array_keys($codes));

            return 'Cartable241, '.Str::limit($school->name, 30, '').'. '.($codes ? 'Code parent' : 'Votre code').' : '.$own.'.'.implode('', $lines).' Touchez Se connecter et entrez votre code.';
        }
        $lines = array_map(fn (string $uid) => 'Code de '.$p['children'][$uid].' : '.$codes[$uid], array_keys($codes));

        return implode("\n", ['Bonjour,', '', $school->name.' vous donne accès à Cartable241.', '', ($codes ? 'Votre code parent' : 'Votre code').' : '.$own, ...$lines, '',
            'Ouvrez Cartable241, touchez « Se connecter » et entrez votre code.', 'Gardez-le : il sert à chaque connexion. Ne le donnez à personne d\'autre.']);
    }

    private function alone(School $school, callable $work): int
    {
        $lock = Cache::lock('envoi-codes.'.$school->id, 90);
        if (! $lock->get()) {
            throw new DomainException('Un envoi est déjà en cours pour cette école. Attendez une minute.');
        }
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }
}
