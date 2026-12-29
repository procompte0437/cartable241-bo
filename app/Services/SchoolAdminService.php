<?php

namespace App\Services;

use App\Models\Account;
use App\Models\City;
use App\Models\School;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Écoles et comptes ajoutés, corrigés ou supprimés depuis le back-office. */
class SchoolAdminService
{
    public const RULES = ['name' => ['required', 'string', 'max:80'], 'city_id' => ['required', 'integer', 'exists:villes,id'], 'type' => ['nullable', 'in:college,lycee,autre']];

    public const MESSAGES = ['name.required' => 'Écrivez le nom de l\'école.', 'city_id.required' => 'Choisissez une ville.'];

    public function __construct(private AccountService $accounts) {}

    /**
     * Ajoute l'école (pas encore ouverte) ou la corrige. Deux écoles d'une même ville n'ont pas le même nom.
     *
     * @param  array{name: string, city_id: int, phone?: ?string, type?: ?string}  $data
     */
    public function save(School $school, array $data): School
    {
        $fields = ['name' => Str::squish($data['name'])] + City::fields($data);
        $key = School::directoryKey($fields['name'], $fields['city']);
        if (School::query()->whereKeyNot($school->id)->get(['id', 'name', 'city'])->contains(fn (School $s) => School::directoryKey($s->name, $s->city) === $key)) {
            throw ValidationException::withMessages(['name' => "« {$fields['name']} » existe déjà à {$fields['city']}."]);
        }
        if (! $school->exists) {
            $fields += ['year' => AccountService::currentYear(), 'trial_started_at' => now(), 'rev' => 0];
        }
        $school->fill($fields + array_intersect_key($data, ['phone' => true, 'type' => true]))->save();

        return $school;
    }

    /** Une école qui a des élèves ou des enseignants connectés ne s'efface pas : on la ferme. */
    public function destroy(School $school): void
    {
        DB::transaction(function () use ($school) {
            School::query()->lockForUpdate()->findOrFail($school->id);
            $students = $school->students()->count();
            if ($students > 0) {
                throw new DomainException("{$school->name} a $students élève(s) : elle ne peut pas être supprimée. Vous pouvez la fermer.");
            }
            if ($school->staff()->whereNotNull('account_id')->where('uid', '!=', 'owner')->exists()) {
                throw new DomainException("{$school->name} a du personnel connecté : elle ne peut pas être supprimée. Vous pouvez la fermer.");
            }
            $school->delete();
        });
    }

    /** Le nom corrigé change aussi dans les écoles où il était écrit de la même façon. */
    public function saveAccount(Account $account, string $name, ?string $phone): void
    {
        $name = Str::squish($name);
        $fields = ['name' => $name];
        if ($account->phone !== null) { // connexion par numéro : il ne peut pas manquer
            $fields['phone'] = AccountService::normalizePhone((string) $phone);
            if (! preg_match('/^\+?\d{8,15}$/', $fields['phone'])) {
                throw new DomainException('Numéro de téléphone invalide.');
            }
            if (Account::query()->whereKeyNot($account->id)->where('phone', $fields['phone'])->exists()) {
                throw new DomainException('Ce numéro a déjà un compte.');
            }
        }
        DB::transaction(function () use ($account, $name, $fields) {
            foreach ($account->staff()->where('name', $account->name)->where('name', '!=', $name)->get() as $staff) {
                $school = School::query()->lockForUpdate()->findOrFail($staff->school_id);
                $staff->forceFill(['name' => $name, 'client_updated_at' => now()->getTimestampMs(), 'rev' => ++$school->rev])->save();
                if ($staff->uid === 'owner') {
                    $school->head = $name;
                }
                $school->save();
            }
            $account->update($fields);
        });
    }

    /** Un proviseur garde son compte tant que son école existe. Les autres reçoivent un nouveau code dans leur école. */
    public function destroyAccount(Account $account): void
    {
        $school = School::query()->where('owner_id', $account->id)->value('name');
        if ($school !== null) {
            throw new DomainException("{$account->name} dirige « $school » : ce compte ne peut pas être supprimé. Vous pouvez le suspendre.");
        }
        $this->accounts->destroy($account, false);
    }
}
