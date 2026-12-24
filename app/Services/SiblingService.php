<?php

namespace App\Services;

use App\Models\Account;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentLink;
use Illuminate\Database\Eloquent\Collection;

/**
 * Frères et sœurs : les élèves d'une même école qui ont le même numéro de parent.
 * Le code parent de l'un ouvre tous les autres. On ne relie jamais deux écoles : le numéro
 * est écrit par l'école, une autre école ne doit pas pouvoir s'en servir pour voir un élève.
 */
class SiblingService
{
    /** « +241 77 12 34 56 » et « 077 12 34 56 » donnent la même clé. */
    public static function key(?string $phone): ?string
    {
        $digits = preg_replace('/^00/', '', preg_replace('/\D+/', '', (string) $phone));
        if (str_starts_with($digits, '241') && strlen($digits) >= 11) {
            $digits = substr($digits, 3);
        }
        $digits = ltrim($digits, '0');

        return strlen($digits) >= 7 ? substr($digits, 0, 20) : null;
    }

    /** @return Collection<int, Student> l'élève lui-même et ses frères et sœurs */
    public function family(Student $student): Collection
    {
        return $student->parent_key === null ? new Collection([$student]) : $this->withKey($student->school_id, $student->parent_key);
    }

    /** Le numéro du parent a changé : chaque famille retrouve ses propres parents. L'école doit être verrouillée. */
    public function moved(Student $student, ?string $oldKey, School $school): void
    {
        if ($oldKey !== null) {
            $this->settle($this->withKey($school->id, $oldKey), $school);
        }
        $this->settle($this->family($student), $school);
    }

    /**
     * Les parents entrés avec un code voient tous les enfants de la famille, et eux seuls.
     *
     * @param  Collection<int, Student>  $family
     */
    public function settle(Collection $family, School $school): void
    {
        $links = StudentLink::query()->whereIn('student_id', $family->modelKeys())->get()->groupBy('student_id');
        $parents = $links->flatten()->where('relation', 'parent')->where('auto', false)->pluck('account_id')->unique();

        foreach ($family as $student) {
            $own = $links->get($student->id) ?? new Collection;
            $extra = $own->where('relation', 'parent')->where('auto', true)->whereNotIn('account_id', $parents);
            $extra->each->delete();
            $room = AccountService::MAX_PARENTS - $own->where('relation', 'parent')->count() + $extra->count();
            $missing = $parents->diff($own->pluck('account_id'))->take(max(0, $room));
            foreach ($missing as $account) {
                StudentLink::query()->create(['account_id' => $account, 'student_id' => $student->id, 'relation' => 'parent', 'auto' => true]);
            }
            if ($extra->isNotEmpty() || $missing->isNotEmpty()) {
                app(AccountService::class)->refreshLinks($student, $school);
            }
        }
    }

    /** L'enfant dont le parent avait le code s'en va : le parent garde ses autres enfants. */
    public function keepOthers(Student $student, ?Account $account = null): void
    {
        $accounts = $student->links()->where('relation', 'parent')->where('auto', false)
            ->when($account, fn ($q) => $q->where('account_id', $account->id))->pluck('account_id');
        StudentLink::query()->whereIn('student_id', $this->family($student)->modelKeys())->where('student_id', '!=', $student->id)
            ->whereIn('account_id', $accounts)->where('relation', 'parent')->update(['auto' => false]);
    }

    private function withKey(int $school, string $key): Collection
    {
        return Student::query()->where('school_id', $school)->where('parent_key', $key)->where('deleted', false)->orderBy('id')->get();
    }
}
