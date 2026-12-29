<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountToken;
use App\Models\City;
use App\Models\School;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Comptes et rattachements.
 *
 * Personne ne se donne lui-même accès à une école : on y entre avec un code remis
 * par l'école ou par Cartable241, et ce code suffit : ni numéro, ni mot de passe. Il reste
 * valable jusqu'à ce qu'on le change. Les anciennes versions de l'application se connectent
 * encore avec un numéro et un code à 6 chiffres.
 */
class AccountService
{
    /** Sans 0/O, 1/I/L : les codes sont recopiés à la main depuis un papier. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    /** Téléphones connectés pour un même enfant, tous parents confondus. */
    public const MAX_PARENTS = 8;

    private const MAX_LOGIN_FAILURES = 8;

    /** « 077 12 34 56 » devient « 077123456 ». */
    public static function normalizePhone(string $phone): string
    {
        $phone = trim($phone);

        return (str_starts_with($phone, '+') ? '+' : '').preg_replace('/\D+/', '', $phone);
    }

    private static function validPhone(string $phone): string
    {
        $phone = self::normalizePhone($phone);
        $digits = strlen(ltrim($phone, '+'));
        if ($digits < 8 || $digits > 15) {
            throw new RuntimeException('Numéro de téléphone invalide.');
        }

        return $phone;
    }

    /** Un code facile (111111, 123456…) est accepté : l'application prévient seulement qu'il est faible. */
    public static function assertCode(string $code): void
    {
        if (! preg_match('/^\d{6}$/', $code)) {
            throw new RuntimeException('Le code doit avoir 6 chiffres.');
        }
    }

    public static function normalizeInvite(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $code) ?? '');
    }

    public static function inviteCode(string $prefix): string
    {
        $code = $prefix;
        for ($i = 0; $i < 8; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    /** Année scolaire en cours : elle commence en septembre. */
    public static function currentYear(): string
    {
        $y = (int) now()->format('Y') - ((int) now()->format('n') < 8 ? 1 : 0);

        return $y.'-'.($y + 1);
    }

    /**
     * @param  array{phone:string, code:string, name:string, device?:?string, invite?:?string, invites?:?array, school?:?array}  $data
     * @return array{0: Account, 1: string}
     */
    public function register(array $data): array
    {
        $phone = self::validPhone($data['phone']);
        self::assertCode($data['code']);
        $name = Str::limit(trim($data['name']), 60, '');
        if ($name === '') {
            throw new RuntimeException('Entrez votre nom.');
        }
        if (Account::query()->where('phone', $phone)->exists()) {
            throw new RuntimeException('Ce numéro a déjà un compte. Connectez-vous, puis ajoutez votre code dans « Mon compte ».');
        }

        return DB::transaction(function () use ($data, $phone, $name) {
            $account = Account::query()->create([
                'phone' => $phone, 'name' => $name, 'code_hash' => Hash::make($data['code']),
                'last_device' => $this->device($data['device'] ?? null),
            ]);

            // Un parent peut donner les codes de tous ses enfants d'un coup : tous passent, ou aucun compte n'est créé.
            $codes = array_values(array_unique(array_map(self::normalizeInvite(...), array_filter([$data['invite'] ?? null, ...($data['invites'] ?? [])]))));
            if (count($codes) > 1 && array_filter($codes, fn (string $c) => ! str_starts_with($c, 'P'))) {
                throw new RuntimeException('Plusieurs codes à la fois : seulement des codes parent (P…).');
            }
            if ($codes !== []) {
                foreach ($codes as $code) {
                    $this->attach($account, $code); // un frère ou une sœur a pu déjà être ajouté par le code précédent
                }
            } elseif (! empty($data['school']['id']) || trim((string) ($data['school']['name'] ?? '')) !== '') {
                $this->createSchool($account, $data['school']);
            } else {
                throw new RuntimeException('Entrez le code qui vous a été remis. Le compte du proviseur ou directeur est créé par Cartable241.');
            }

            return [$account->refresh(), $this->issueToken($account, $data['device'] ?? null)];
        });
    }

    public function login(string $phone, string $code, ?string $device): array
    {
        $phone = self::normalizePhone($phone);
        // Le code est court : on compte les échecs par numéro, d'où qu'ils viennent.
        $key = 'login:'.$phone;
        if (RateLimiter::tooManyAttempts($key, self::MAX_LOGIN_FAILURES)) {
            throw new RuntimeException('Trop d\'essais. Réessayez dans '.ceil(RateLimiter::availableIn($key) / 60).' min.');
        }

        $account = Account::query()->where('phone', $phone)->first();
        if (! $account || ! Hash::check($code, $account->code_hash)) {
            RateLimiter::hit($key, 900);
            throw new RuntimeException('Numéro ou code incorrect.');
        }
        RateLimiter::clear($key);
        if ($account->blocked) {
            throw new RuntimeException('Ce compte est suspendu. Contactez Cartable241.');
        }

        $account->last_device = $this->device($device) ?? $account->last_device;
        $account->save();

        return [$account, $this->issueToken($account, $device)];
    }

    /**
     * Le code remis suffit pour entrer. Le personnel retrouve toujours le même compte ; chez les familles,
     * chaque téléphone a le sien, pour qu'un parent ne voie jamais ce que l'autre a ajouté de son côté.
     *
     * @return array{0: Account, 1: string}
     */
    public function enter(string $code, ?string $device): array
    {
        $invite = $this->findInvite($code);
        $record = $invite['record'];

        return DB::transaction(function () use ($code, $device, $invite, $record) {
            School::query()->lockForUpdate()->findOrFail($record->school_id);
            $record->refresh();
            $account = $invite['type'] === 'staff' ? $record->account : null;
            if (! $account) {
                if ($invite['type'] !== 'staff') {
                    $this->makeRoom($record, $invite['type']);
                }
                $name = match ($invite['type']) {
                    'staff' => $record->name,
                    'parent' => $record->parent_name ?: 'Parent de '.$record->fullName(),
                    default => $record->fullName(),
                };
                $account = Account::query()->create(['name' => Str::limit($name, 57)]);
                $this->attach($account, $code, true);
            }
            if ($account->blocked) {
                throw new RuntimeException('Ce compte est suspendu. Contactez Cartable241.');
            }
            $account->last_device = $this->device($device) ?? $account->last_device;
            $account->save();
            $account->scope = $invite['type'] === 'staff' ? ['s'.$record->school_id] : null;

            return [$account, $this->issueToken($account, $device)];
        });
    }

    /** Trop de téléphones pour cet enfant : le plus ancien compte ouvert par un code laisse sa place. */
    private function makeRoom(Student $student, string $relation): void
    {
        $links = $student->links()->with('account')->where('relation', $relation)->orderBy('id')->get();
        $old = $links->filter(fn (StudentLink $l) => $this->disposable($l->account))->take(max(0, $links->count() - self::MAX_PARENTS + 1));
        foreach ($old as $link) {
            $this->destroy($link->account, false);
        }
    }

    /** Compte de famille ouvert par un code : il se recrée en entrant le code de nouveau. */
    private function disposable(Account $account): bool
    {
        return $account->phone === null && ! $account->blocked && ! Staff::query()->where('account_id', $account->id)->where('deleted', false)->exists();
    }

    /** Vérifie le code d'un compte déjà connecté, avec la même limite d'essais que la connexion. */
    public function assertOwnCode(Account $account, string $code): void
    {
        $key = 'login:'.$account->phone;
        if (RateLimiter::tooManyAttempts($key, self::MAX_LOGIN_FAILURES)) {
            throw new RuntimeException('Trop d\'essais. Réessayez dans quelques minutes.');
        }
        if (! ($account->code_hash && Hash::check($code, $account->code_hash)) && ! $this->opens($account, $code)) {
            RateLimiter::hit($key, 900);
            throw new RuntimeException('Code incorrect.');
        }
    }

    /** Ce code remis par l'école est-il un de ceux de ce compte ? */
    private function opens(Account $account, string $code): bool
    {
        $code = self::normalizeInvite($code);

        return strlen($code) === 9 && ($account->staff()->where('invite_code', $code)->exists()
            || $account->links()->whereHas('student', fn ($q) => $q->where('parent_code', $code)->orWhere('student_code', $code))->exists());
    }

    /** Un nouveau code déconnecte les autres téléphones. */
    public function setCode(Account $account, string $code, ?string $keepToken = null): void
    {
        self::assertCode($code);
        $account->code_hash = Hash::make($code);
        $account->save();
        $account->tokens()->when($keepToken, fn ($q) => $q->where('token_hash', '!=', hash('sha256', $keepToken)))->delete();
        RateLimiter::clear('login:'.$account->phone);
    }

    /** Ouvre une école avec un compte qui existe déjà (école de démonstration). */
    public function createSchool(Account $account, array $data): School
    {
        return DB::transaction(fn () => $this->open($data, $account->name, $account->phone, $account)->school);
    }

    /**
     * L'administration crée l'accès du proviseur : l'école est ouverte et un code l'attend.
     * Tant qu'il n'est pas connecté, on peut corriger son nom et son numéro ; son code ne change pas.
     *
     * @param  array{id?: int, name?: string, city_id?: int}  $data
     */
    public function inviteHead(array $data, string $name, string $phone): Staff
    {
        $name = trim($name);
        $phone = self::validPhone($phone);

        return DB::transaction(function () use ($data, $name, $phone) {
            $school = empty($data['id']) ? null : School::query()->lockForUpdate()->findOrFail($data['id']);
            $head = $school?->staff()->where('uid', 'owner')->first();
            if (! $head) {
                $head = $this->open($data, $name, $phone);
                app(ClassTemplateService::class)->open(School::query()->findOrFail($head->school_id));

                return $head;
            }
            if ($head->account_id) {
                throw new RuntimeException('Le proviseur est déjà connecté.');
            }
            $school->fill(['head' => $name, 'phone' => $phone])->forceFill(['rev' => $school->rev + 1])->save();
            $head->forceFill(['name' => $name, 'phone' => $phone, 'client_updated_at' => now()->getTimestampMs(), 'rev' => $school->rev])->save();

            return $head;
        });
    }

    /** La direction reçoit toujours un code, qui l'attend si elle n'a pas encore de compte. */
    private function open(array $data, string $name, string $phone, ?Account $account = null): Staff
    {
        $fields = [
            'owner_id' => $account?->id,
            'head' => $name,
            'phone' => $phone,
            'year' => self::currentYear(),
            'terms' => 3,
            'trial_started_at' => now(),
            'rev' => 1,
        ] + (empty($data['type']) ? [] : ['type' => $data['type']]);

        $school = empty($data['id']) ? $this->schoolByName($data, $fields) : $this->claim((int) $data['id'], $fields);

        return Staff::query()->create([
            'school_id' => $school->id, 'uid' => 'owner', 'account_id' => $account?->id, 'invite_code' => self::inviteCode('E'), 'name' => $name,
            'phone' => $phone, 'role' => 'direction', 'client_updated_at' => now()->getTimestampMs(), 'rev' => 1,
        ]);
    }

    /** École choisie dans la liste : la direction reprend sa fiche du répertoire. */
    private function claim(int $id, array $fields): School
    {
        // Condition vérifiée à l'écriture : deux inscriptions simultanées ne prennent pas la même fiche.
        if (School::query()->whereKey($id)->whereNull('owner_id')->where('rev', 0)->where('blocked', false)->update($fields) !== 1) {
            throw new RuntimeException('Cet établissement a déjà son espace, ou il est suspendu.');
        }

        return School::query()->findOrFail($id);
    }

    /** Nom écrit à la main : s'il existe déjà dans cette ville, on reprend sa fiche ; sinon on crée l'école. */
    private function schoolByName(array $data, array $fields): School
    {
        $name = Str::limit(trim($data['name']), 80, '');
        $place = City::fields($data);
        $key = School::directoryKey($name, $place['city']);
        $same = School::query()->orderBy('id')->get(['id', 'name', 'city'])->first(fn (School $s) => School::directoryKey($s->name, $s->city) === $key);

        return $same ? $this->claim($same->id, $fields) : School::query()->create(['name' => $name] + $place + $fields);
    }

    /**
     * Retrouve à qui appartient un code remis par l'école.
     *
     * @return array{type:string, record:Staff|Student}
     */
    public function findInvite(string $code): array
    {
        $code = self::normalizeInvite($code);
        $found = null;
        if (strlen($code) === 9) {
            $found = match ($code[0]) {
                'E' => ['staff', Staff::query()->where('invite_code', $code)->where('deleted', false)->first()],
                'P' => ['parent', Student::query()->where('parent_code', $code)->where('deleted', false)->first()],
                'S' => ['student', Student::query()->where('student_code', $code)->where('deleted', false)->first()],
                default => null,
            };
        }
        if (! $found || ! $found[1] || $found[1]->school->blocked) {
            throw new RuntimeException('Code inconnu. Vérifiez-le auprès de l\'école.');
        }

        if ($found[0] === 'staff' && $found[1]->disabled) {
            throw new RuntimeException('Cet accès est désactivé. Voyez avec votre établissement.');
        }

        return ['type' => $found[0], 'record' => $found[1]];
    }

    /**
     * Nom et téléphone écrits par l'école, pour remplir l'inscription du parent. Rien si ce numéro
     * a déjà un compte : c'est alors l'autre parent qui s'inscrit, avec ses propres informations.
     *
     * @return array{name: ?string, phone: string}|null
     */
    public function parentToRegister(Student $student): ?array
    {
        if ($student->parent_key === null) {
            return null;
        }
        $phone = $this->phoneToRegister($student->parent_phone);

        return $phone === null ? null : ['name' => $student->parent_name, 'phone' => $phone];
    }

    /** Le numéro que la personne tapera pour se connecter ; null s'il manque ou s'il a déjà un compte. */
    public function phoneToRegister(?string $written): ?string
    {
        $key = SiblingService::key($written);
        if ($key === null) {
            return null;
        }
        $phone = self::normalizePhone((string) $written);
        $local = preg_match('/^(\+|00)?241/', $phone) ? '0'.$key : $phone;

        return Account::query()->whereIn('phone', [$phone, $local, '+241'.$key, '0'.$key])->exists() ? null : $local;
    }

    /** Rattache le compte grâce à un code. Renvoie l'espace à ouvrir. */
    public function join(Account $account, string $code, ?string $token = null): string
    {
        return DB::transaction(function () use ($account, $code, $token) {
            $space = $this->attach($account, $code);
            $invite = $this->findInvite($code);
            $opened = ($invite['type'] === 'staff' ? 's' : 'f').$invite['record']->school_id;
            if ($account->scope !== null && ! in_array($opened, $account->scope, true)) {
                $space ??= 'family';
                $account->scope = [...$account->scope, $opened];
                AccountToken::query()->where('token_hash', hash('sha256', (string) $token))->first()?->update(['scope' => $account->scope]);
            }

            return $space ?? throw new RuntimeException('Cet élève est déjà dans votre espace.');
        });
    }

    /** Un code parent ouvre l'élève et ses frères et sœurs. Renvoie null si le code n'apporte rien de nouveau. */
    private function attach(Account $account, string $code, bool $many = false): ?string
    {
        $invite = $this->findInvite($code);
        $record = $invite['record'];

        return DB::transaction(function () use ($account, $invite, $record, $many) {
            $school = School::query()->lockForUpdate()->findOrFail($record->school_id);
            $record->refresh();

            if ($invite['type'] === 'staff') {
                if ($record->account_id === $account->id) {
                    return 's'.$school->id;
                }
                if ($record->account_id) {
                    throw new RuntimeException('Ce code est déjà utilisé par un autre compte. Déconnectez-vous, puis entrez-le dans « Se connecter ».');
                }
                if (Staff::query()->where('school_id', $school->id)->where('account_id', $account->id)->where('deleted', false)->exists()) {
                    throw new RuntimeException('Vous faites déjà partie de cette école.');
                }
                $record->account_id = $account->id;
                $record->rev = ++$school->rev;
                $record->save();
                if ($record->uid === 'owner' && $school->owner_id === null) {
                    $school->owner_id = $account->id;
                    $school->trial_started_at = now(); // l'essai part de sa première connexion
                }
                $school->save();

                return 's'.$school->id;
            }

            $siblings = app(SiblingService::class);
            $link = $record->links()->where('account_id', $account->id)->first();
            if ($link) {
                if ($invite['type'] !== 'parent' || $link->relation !== 'parent') {
                    return null;
                }
                $before = $account->links()->count();
                $link->update(['auto' => false]);
                $siblings->settle($siblings->family($record), $school);

                return $account->links()->count() > $before ? 'family' : null;
            }
            $same = $record->links()->where('relation', $invite['type'])->count();
            if (! $many && $invite['type'] === 'student' && $same >= 1) {
                throw new RuntimeException('Cet élève a déjà son compte.');
            }
            if ($same >= self::MAX_PARENTS) {
                throw new RuntimeException('Nombre maximum de parents atteint pour cet élève. Voyez avec l\'école.');
            }
            StudentLink::query()->create(['account_id' => $account->id, 'student_id' => $record->id, 'relation' => $invite['type']]);
            $this->refreshLinks($record, $school);
            if ($invite['type'] === 'parent') {
                $siblings->settle($siblings->family($record), $school);
            }

            return 'family';
        });
    }

    /** Prépare d'un coup les codes qui manquent à une école. Un code déjà donné ne change jamais. */
    public function fillCodes(School $school): void
    {
        DB::transaction(function () use ($school) {
            $locked = School::query()->lockForUpdate()->findOrFail($school->id);
            $fill = function (iterable $rows, array $codes) use ($locked) {
                foreach ($rows as $row) {
                    foreach ($codes as $column => $prefix) {
                        $row->{$column} ??= self::inviteCode($prefix);
                    }
                    $row->rev = ++$locked->rev;
                    $row->save();
                }
            };
            $fill($locked->staff()->whereNull('invite_code')->get(), ['invite_code' => 'E']);
            $fill($locked->students()->where(fn ($q) => $q->whereNull('parent_code')->orWhereNull('student_code'))->get(), ['parent_code' => 'P', 'student_code' => 'S']);
            $fill($locked->classes()->whereNull('grades_code')->get(), ['grades_code' => 'N']);
            $locked->save();
        });
    }

    /** Recompte les comptes rattachés pour que la direction les voie. L'école doit être verrouillée. */
    public function refreshLinks(Student $student, School $school): void
    {
        $student->parents = $student->links()->where('relation', 'parent')->count();
        $student->has_account = $student->links()->where('relation', 'student')->exists();
        $student->rev = ++$school->rev;
        $student->save();
        $school->save();
    }

    public function unlink(StudentLink $link): void
    {
        DB::transaction(function () use ($link) {
            $student = $link->student;
            $school = School::query()->lockForUpdate()->findOrFail($student->school_id);
            if ($link->relation === 'parent') {
                app(SiblingService::class)->keepOthers($student, $link->account);
            }
            $link->delete();
            $this->refreshLinks($student, $school);
        });
    }

    /** Suppression par le titulaire (exigée par Google Play). L'école dont il est le créateur part avec lui. */
    public function destroy(Account $account, bool $withSchools): void
    {
        DB::transaction(function () use ($account, $withSchools) {
            $schools = School::query()->where('owner_id', $account->id)->when($account->scope !== null, fn ($q) => $q->whereIn('id', $account->staff()->select('school_id')))->get();
            if ($schools->isNotEmpty() && ! $withSchools) {
                throw new RuntimeException('Ce compte a créé « '.$schools->pluck('name')->join(' », « ').' ». Le supprimer efface aussi l\'école et toutes ses données.');
            }
            foreach ($schools as $school) {
                $school->delete();
            }
            foreach ($account->links()->with('student')->get() as $link) {
                $this->unlink($link);
            }
            foreach ($account->staff()->get() as $staff) {
                $school = School::query()->lockForUpdate()->findOrFail($staff->school_id);
                $staff->forceFill(['account_id' => null, 'invite_code' => self::inviteCode('E'), 'rev' => ++$school->rev])->save();
                $school->save();
            }
            $account->scope = null;
            if ($account->staff()->exists() || $account->links()->exists()) {
                $account->tokens()->whereNotNull('scope')->delete(); // le reste du compte appartient à d'autres écoles

                return;
            }
            $account->delete();
        });
    }

    public function resolveToken(?string $token): ?Account
    {
        if (! is_string($token) || $token === '') {
            return null;
        }
        $row = AccountToken::query()->where('token_hash', hash('sha256', $token))->first();
        if (! $row) {
            return null;
        }
        if (! $row->last_used_at || $row->last_used_at->lt(now()->subMinutes(5))) {
            $row->forceFill(['last_used_at' => now()])->save();
        }
        if ($row->account) {
            $row->account->scope = $row->scope;
        }

        return $row->account;
    }

    public function forgetToken(string $token): void
    {
        $row = AccountToken::query()->where('token_hash', hash('sha256', $token))->first();
        $row?->delete();
        if ($row?->account && $this->disposable($row->account) && ! $row->account->tokens()->exists()) {
            $this->destroy($row->account, false);
        }
    }

    /** Ce que le téléphone garde du compte : ses espaces (écoles, famille). */
    public function payload(Account $account): array
    {
        $spaces = $account->staff()->with('school')->orderBy('id')->get()
            ->map(fn (Staff $s) => ['key' => 's'.$s->school_id, 'role' => $s->role, 'staff' => $s->uid, 'owner' => $s->school->owner_id === $account->id, 'school' => $s->school->payload()])
            ->all();
        $relations = $account->links()->pluck('relation');
        if ($relations->isNotEmpty()) {
            $spaces[] = ['key' => 'family', 'role' => $relations->contains('parent') ? 'parent' : 'student'];
        }

        return [
            'phone' => $account->phone, 'name' => $account->name, 'blocked' => $account->blocked,
            'serverTime' => now()->getTimestampMs(), 'spaces' => $spaces,
        ];
    }

    private function issueToken(Account $account, ?string $device): string
    {
        $token = Str::random(48);
        $account->tokens()->create(['token_hash' => hash('sha256', $token), 'device' => $this->device($device), 'last_used_at' => now(), 'scope' => $account->scope]);

        return $token;
    }

    private function device(?string $device): ?string
    {
        return $device ? Str::limit($device, 120, '') : null;
    }
}
