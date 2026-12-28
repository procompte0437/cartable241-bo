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
 * par la direction (enseignant, parent ou élève). Seule la création d'une nouvelle
 * école est libre.
 */
class AccountService
{
    /** Sans 0/O, 1/I/L : les codes sont recopiés à la main depuis un papier. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public const MAX_PARENTS = 4;

    private const MAX_LOGIN_FAILURES = 8;

    /** « 077 12 34 56 » devient « 077123456 ». */
    public static function normalizePhone(string $phone): string
    {
        $phone = trim($phone);

        return (str_starts_with($phone, '+') ? '+' : '').preg_replace('/\D+/', '', $phone);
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
        $phone = self::normalizePhone($data['phone']);
        $digits = strlen(ltrim($phone, '+'));
        if ($digits < 8 || $digits > 15) {
            throw new RuntimeException('Numéro de téléphone invalide.');
        }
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
                throw new RuntimeException('Entrez le code remis par l\'école, ou le nom de votre établissement.');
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

    /** Vérifie le code d'un compte déjà connecté, avec la même limite d'essais que la connexion. */
    public function assertOwnCode(Account $account, string $code): void
    {
        $key = 'login:'.$account->phone;
        if (RateLimiter::tooManyAttempts($key, self::MAX_LOGIN_FAILURES)) {
            throw new RuntimeException('Trop d\'essais. Réessayez dans quelques minutes.');
        }
        if (! Hash::check($code, $account->code_hash)) {
            RateLimiter::hit($key, 900);
            throw new RuntimeException('Code incorrect.');
        }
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

    public function createSchool(Account $account, array $data): School
    {
        $fields = [
            'owner_id' => $account->id,
            'head' => $account->name,
            'phone' => $account->phone,
            'year' => self::currentYear(),
            'terms' => 3,
            'trial_started_at' => now(),
            'rev' => 1,
        ];

        return DB::transaction(function () use ($account, $data, $fields) {
            $school = empty($data['id']) ? $this->schoolByName($data, $fields) : $this->claim((int) $data['id'], $fields);
            Staff::query()->create([
                'school_id' => $school->id, 'uid' => 'owner', 'account_id' => $account->id, 'name' => $account->name,
                'phone' => $account->phone, 'role' => 'direction', 'client_updated_at' => now()->getTimestampMs(), 'rev' => 1,
            ]);

            return $school;
        });
    }

    /** École choisie dans la liste : la direction reprend sa fiche du répertoire. */
    private function claim(int $id, array $fields): School
    {
        // Condition vérifiée à l'écriture : deux inscriptions simultanées ne prennent pas la même fiche.
        if (School::query()->whereKey($id)->whereNull('owner_id')->where('rev', 0)->where('blocked', false)->update($fields) !== 1) {
            throw new RuntimeException('Cet établissement a déjà son espace. Demandez un code à sa direction.');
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
        $phone = self::normalizePhone((string) $student->parent_phone);
        $local = preg_match('/^(\+|00)?241/', $phone) ? '0'.$student->parent_key : $phone; // le numéro qu'il tapera pour se connecter
        $known = Account::query()->whereIn('phone', [$phone, $local, '+241'.$student->parent_key, '0'.$student->parent_key])->exists();

        return $known ? null : ['name' => $student->parent_name, 'phone' => $local];
    }

    /** Rattache le compte grâce à un code. Renvoie l'espace à ouvrir. */
    public function join(Account $account, string $code): string
    {
        return $this->attach($account, $code) ?? throw new RuntimeException('Cet élève est déjà dans votre espace.');
    }

    /** Un code parent ouvre l'élève et ses frères et sœurs. Renvoie null si le code n'apporte rien de nouveau. */
    private function attach(Account $account, string $code): ?string
    {
        $invite = $this->findInvite($code);
        $record = $invite['record'];

        return DB::transaction(function () use ($account, $invite, $record) {
            $school = School::query()->lockForUpdate()->findOrFail($record->school_id);
            $record->refresh();

            if ($invite['type'] === 'staff') {
                if ($record->invite_code === null || $record->account_id) {
                    throw new RuntimeException('Ce code a déjà servi.');
                }
                if (Staff::query()->where('school_id', $school->id)->where('account_id', $account->id)->where('deleted', false)->exists()) {
                    throw new RuntimeException('Vous faites déjà partie de cette école.');
                }
                $record->account_id = $account->id;
                $record->invite_code = null;
                $record->rev = ++$school->rev;
                $record->save();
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
            if ($invite['type'] === 'student' && $same >= 1) {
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
            $schools = School::query()->where('owner_id', $account->id)->get();
            if ($schools->isNotEmpty() && ! $withSchools) {
                throw new RuntimeException('Ce compte a créé « '.$schools->pluck('name')->join(' », « ').' ». Le supprimer efface aussi l\'école et toutes ses données.');
            }
            foreach ($schools as $school) {
                $school->delete();
            }
            foreach ($account->links()->with('student')->get() as $link) {
                $this->unlink($link);
            }
            foreach (Staff::query()->where('account_id', $account->id)->get() as $staff) {
                $school = School::query()->lockForUpdate()->findOrFail($staff->school_id);
                $staff->forceFill(['account_id' => null, 'invite_code' => $staff->deleted ? null : self::inviteCode('E'), 'rev' => ++$school->rev])->save();
                $school->save();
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

        return $row->account;
    }

    public function forgetToken(string $token): void
    {
        AccountToken::query()->where('token_hash', hash('sha256', $token))->delete();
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
        $account->tokens()->create(['token_hash' => hash('sha256', $token), 'device' => $this->device($device), 'last_used_at' => now()]);

        return $token;
    }

    private function device(?string $device): ?string
    {
        return $device ? Str::limit($device, 120, '') : null;
    }
}
