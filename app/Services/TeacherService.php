<?php

namespace App\Services;

use App\Models\Course;
use App\Models\School;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Inscrit un enseignant depuis le back-office, avec ses matières et ses classes. Mêmes règles que
 * l'application (fo/src/teachers.js) : une matière n'a qu'un enseignant par classe, le nouveau remplace
 * l'ancien, et une matière retirée à un enseignant reste dans la classe avec ses notes.
 */
class TeacherService
{
    /**
     * @param  array{name: string, phone: ?string, email: ?string}  $identity
     * @param  array<string, list<string>>  $plan  classes de chaque matière
     */
    public function save(School $school, ?string $uid, array $identity, array $plan): Staff
    {
        return DB::transaction(function () use ($school, $uid, $identity, $plan) {
            $school = School::query()->lockForUpdate()->findOrFail($school->id);
            $teacher = $uid === null
                ? new Staff(['school_id' => $school->id, 'uid' => 't'.Str::lower(Str::random(16)), 'role' => 'teacher'])
                : $school->staff()->where('uid', $uid)->where('role', 'teacher')->firstOrFail();
            $teacher->invite_code ??= AccountService::inviteCode('E');
            $this->touch($teacher->fill($identity + ['subject_uids' => array_map('strval', array_keys($plan))]), $school);

            $courses = Course::query()->where('school_id', $school->id)->where('deleted', false)->get();
            foreach ($courses->where('staff_uid', $teacher->uid) as $course) {
                if (! in_array($course->class_uid, $plan[$course->subject_uid] ?? [], true)) {
                    $this->touch($course->fill(['staff_uid' => null]), $school);
                }
            }
            foreach ($plan as $subject => $classes) {
                foreach ($classes as $class) {
                    $course = $courses->first(fn (Course $c) => $c->class_uid === $class && $c->subject_uid === (string) $subject)
                        ?? new Course(['school_id' => $school->id, 'uid' => 'c'.Str::lower(Str::random(16)), 'class_uid' => $class, 'subject_uid' => $subject, 'coef' => 1]);
                    if ($course->staff_uid !== $teacher->uid) {
                        $this->touch($course->fill(['staff_uid' => $teacher->uid]), $school);
                    }
                }
            }
            $school->save();

            return $teacher;
        });
    }

    /** L'ancien code ne marche plus, et la personne déjà connectée perd l'accès. */
    public function renewCode(School $school, string $uid): Staff
    {
        return DB::transaction(function () use ($school, $uid) {
            $school = School::query()->lockForUpdate()->findOrFail($school->id);
            $staff = $school->staff()->where('uid', $uid)->firstOrFail();
            if ($uid === 'owner') { // l'école reste à lui : seuls ses téléphones sont déconnectés
                $staff->account?->tokens()->delete();
            }
            $staff->forceFill(['account_id' => $uid === 'owner' ? $staff->account_id : null, 'invite_code' => AccountService::inviteCode('E'), 'rev' => ++$school->rev])->save();
            $school->save();

            return $staff;
        });
    }

    private function touch(Staff|Course $record, School $school): void
    {
        $record->forceFill(['client_updated_at' => max(now()->getTimestampMs(), (int) $record->client_updated_at + 1), 'rev' => ++$school->rev])->save();
    }
}
