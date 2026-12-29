<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Evaluation;
use App\Models\Fee;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Classes, matières, élèves et personnel d'une école, gérés depuis le back-office. Mêmes règles que
 * l'application (fo/src/School.jsx, Staff.jsx et parents.js) ; l'écriture passe par SyncService.
 */
class SchoolDataService
{
    public function __construct(private SyncService $sync, private ClassTemplateService $templates) {}

    /** @param  array{name: string}  $data */
    public function saveClass(School $school, ?string $uid, array $data): void
    {
        $this->locked($school, function (School $school) use ($uid, $data) {
            $class = $uid === null ? null : $this->find($school, SchoolClass::class, $uid);
            $key = StudentImportService::classKey($data['name']);
            if ($school->classes()->where('uid', '!=', $uid ?? '')->pluck('name')->contains(fn (string $n) => StudentImportService::classKey($n) === $key)) {
                throw new DomainException("La classe « {$data['name']} » existe déjà.");
            }
            $this->write($school, 'classes', $class, [
                'uid' => $uid ?? $this->newUid('k'), 'name' => $data['name'], 'level' => $class?->name === $data['name'] ? $class->level : null,
                'position' => $class->position ?? (int) $school->classes()->max('position') + 1,
            ]);
            $this->templates->arrange($school);
        });
    }

    /** Une classe vide s'en va avec ses matières, sauf si l'une a déjà des notes. */
    public function destroyClass(School $school, string $uid): void
    {
        $this->locked($school, function (School $school) use ($uid) {
            $class = $this->find($school, SchoolClass::class, $uid);
            $students = $school->students()->where('class_uid', $uid)->count();
            if ($students > 0) {
                throw new DomainException("{$class->name} a $students élève(s). Changez-les de classe avant de la supprimer.");
            }
            if (Fee::query()->where('school_id', $school->id)->where('deleted', false)->where('class_uid', $uid)->exists()) {
                throw new DomainException("{$class->name} a des frais de scolarité : elle ne peut pas être supprimée.");
            }
            $courses = $this->courses($school)->where('class_uid', $uid)->get();
            if ($this->graded($school, $courses->pluck('uid')->all())) {
                throw new DomainException("{$class->name} a déjà des évaluations : elle ne peut pas être supprimée.");
            }
            foreach ($courses as $course) {
                $this->remove($school, 'courses', $course);
            }
            $this->remove($school, 'classes', $class);
        });
    }

    /** @param  array{name: string}  $data */
    public function saveSubject(School $school, ?string $uid, array $data): void
    {
        $this->locked($school, function (School $school) use ($uid, $data) {
            $subject = $uid === null ? null : $this->find($school, Subject::class, $uid);
            $others = Subject::query()->where('school_id', $school->id)->where('deleted', false)->where('uid', '!=', $uid ?? '')->get();
            if ($others->contains(fn (Subject $m) => Str::slug($m->name) === Str::slug($data['name']))) {
                throw new DomainException("La matière « {$data['name']} » existe déjà.");
            }
            $this->write($school, 'subjects', $subject, ['uid' => $uid ?? $this->newUid('m'), 'name' => $data['name'], 'position' => $subject->position ?? (int) $others->max('position') + 1]);
        });
    }

    public function destroySubject(School $school, string $uid): void
    {
        $this->locked($school, function (School $school) use ($uid) {
            $subject = $this->find($school, Subject::class, $uid);
            $classes = $this->courses($school)->where('subject_uid', $uid)->count();
            if ($classes > 0) {
                throw new DomainException("{$subject->name} est enseignée dans $classes classe(s). Retirez-la d'abord de ces classes.");
            }
            $this->remove($school, 'subjects', $subject);
        });
    }

    /**
     * Matière d'une classe. Une fois créée, sa classe et sa matière ne changent plus : ses notes en dépendent.
     *
     * @param  array{class_uid?: string, subject_uid?: string, staff_uid?: ?string, coef: float}  $data
     */
    public function saveCourse(School $school, ?string $uid, array $data): void
    {
        $this->locked($school, function (School $school) use ($uid, $data) {
            $course = $uid === null ? null : $this->find($school, Course::class, $uid);
            $place = $course ? $course->only(['class_uid', 'subject_uid']) : ['class_uid' => $data['class_uid'], 'subject_uid' => $data['subject_uid']];
            if (! $course && $this->courses($school)->where($place)->exists()) {
                throw new DomainException('Cette matière est déjà dans la classe.');
            }
            $this->write($school, 'courses', $course, ['uid' => $uid ?? $this->newUid('c'), 'staff_uid' => $data['staff_uid'] ?? null, 'coef' => $data['coef']] + $place);
        });
    }

    public function destroyCourse(School $school, string $uid): void
    {
        $this->locked($school, function (School $school) use ($uid) {
            $course = $this->find($school, Course::class, $uid);
            if ($this->graded($school, [$uid])) {
                throw new DomainException('Cette matière a déjà des évaluations dans cette classe : elle ne peut pas être retirée.');
            }
            $this->remove($school, 'courses', $course);
        });
    }

    /**
     * Un parent n'est écrit qu'une fois : ses informations vont chez tous ses enfants.
     *
     * @param  array<string, ?string>  $data
     * @param  bool  $family  le nouveau numéro vaut aussi pour les frères et sœurs
     */
    public function saveStudent(School $school, ?string $uid, array $data, bool $family): void
    {
        $this->locked($school, function (School $school) use ($uid, $data, $family) {
            $student = $uid === null ? null : $this->find($school, Student::class, $uid);
            $name = SignupService::nameKey($data['last_name'].' '.($data['first_name'] ?? ''));
            if ($school->students()->where('class_uid', $data['class_uid'])->where('uid', '!=', $uid ?? '')->get()->contains(fn (Student $s) => SignupService::nameKey($s->fullName()) === $name)) {
                throw new DomainException('Un élève de ce nom est déjà inscrit dans cette classe.');
            }
            $key = SiblingService::key($data['parent_phone'] ?? null);
            $old = $student?->parent_key;
            $others = $key === null ? collect() : $school->students()->where('parent_key', $key)->where('uid', '!=', $uid ?? '')->get();
            if ($key !== $old) { // parent déjà connu de l'école : on reprend ce qui n'est pas écrit
                foreach (['parent_name', 'parent_email'] as $field) {
                    $data[$field] ??= $others->pluck($field)->filter()->first();
                }
                if ($old !== null && $family) {
                    $others = $others->concat($school->students()->where('parent_key', $old)->where('uid', '!=', $uid)->get());
                }
            }
            $parent = ['parent_name' => $data['parent_name'] ?? null, 'parent_phone' => $data['parent_phone'] ?? null, 'parent_email' => $data['parent_email'] ?? null];
            $this->write($school, 'students', $student, ['uid' => $uid ?? $this->newUid('e')] + $parent + $data);
            foreach ($others as $child) {
                if ($child->only(array_keys($parent)) !== $parent) {
                    $this->write($school, 'students', $child, $parent + $child->attributesToArray());
                }
            }
        });
    }

    /** Ses proches perdent l'accès et ses données personnelles sont effacées. */
    public function destroyStudent(School $school, string $uid): void
    {
        $this->locked($school, fn (School $school) => $this->remove($school, 'students', $this->find($school, Student::class, $uid)));
    }

    /** @param  array{name: string, role?: string, phone?: ?string, email?: ?string}  $data */
    public function saveStaff(School $school, ?string $uid, array $data): void
    {
        $this->locked($school, function (School $school) use ($uid, $data) {
            $staff = $uid === null ? null : $this->find($school, Staff::class, $uid);
            $this->write($school, 'staff', $staff, ['uid' => $uid ?? $this->newUid('t'), 'phone' => null, 'email' => null] + $data);
            if ($uid === 'owner') {
                School::query()->whereKey($school->id)->update(['head' => $data['name']]);
            }
        });
    }

    /** Désactivée, la personne n'entre plus dans l'école ; son code, ses classes et ses notes l'attendent. */
    public function disableStaff(School $school, string $uid, bool $disabled): Staff
    {
        return DB::transaction(function () use ($school, $uid, $disabled) {
            $school = School::query()->lockForUpdate()->findOrFail($school->id);
            $staff = $this->find($school, Staff::class, $uid);
            $staff->forceFill(['disabled' => $disabled, 'rev' => ++$school->rev])->save();
            $school->save();

            return $staff;
        });
    }

    /** Ses matières restent dans les classes, avec leurs notes, sans enseignant. */
    public function destroyStaff(School $school, string $uid): void
    {
        $this->locked($school, function (School $school) use ($uid) {
            $staff = $this->find($school, Staff::class, $uid);
            if ($uid === 'owner') {
                throw new DomainException("{$staff->name} dirige l'école : vous pouvez corriger son nom, mais pas le supprimer.");
            }
            foreach ($this->courses($school)->where('staff_uid', $uid)->get() as $course) {
                $this->write($school, 'courses', $course, ['staff_uid' => null] + $course->attributesToArray());
            }
            $this->remove($school, 'staff', $staff);
        });
    }

    private function locked(School $school, Closure $work): void
    {
        DB::transaction(fn () => $work(School::query()->lockForUpdate()->findOrFail($school->id)));
    }

    /** @param  class-string<SchoolRecord>  $model */
    private function find(School $school, string $model, string $uid): SchoolRecord
    {
        return $model::query()->where('school_id', $school->id)->where('deleted', false)->where('uid', $uid)->firstOrFail();
    }

    private function courses(School $school): Builder
    {
        return Course::query()->where('school_id', $school->id)->where('deleted', false);
    }

    /** @param  list<string>  $courses */
    private function graded(School $school, array $courses): bool
    {
        return Evaluation::query()->where('school_id', $school->id)->where('deleted', false)->whereIn('course_uid', $courses)->exists();
    }

    private function remove(School $school, string $table, SchoolRecord $record): void
    {
        $this->write($school, $table, $record, ['deleted' => true] + $record->attributesToArray());
    }

    /** @param  array<string, mixed>  $row */
    private function write(School $school, string $table, ?SchoolRecord $record, array $row): void
    {
        $this->sync->administer($school, [$table => [['updatedAt' => max(now()->getTimestampMs(), (int) $record?->client_updated_at + 1)] + $row]]);
    }

    private function newUid(string $prefix): string
    {
        return $prefix.Str::lower(Str::random(16));
    }
}
