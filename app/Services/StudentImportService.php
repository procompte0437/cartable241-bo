<?php

namespace App\Services;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Inscrit une liste d'élèves dans une école, depuis le back-office. Mêmes règles que l'application
 * (fo/src/studentList.js) : un élève connu reçoit seulement ce qui lui manque, rien n'est remplacé.
 */
class StudentImportService
{
    public const MAX_ROWS = 5000;

    private const TEXTS = ['last_name' => 60, 'first_name' => 60, 'class' => 40, 'birth_place' => 60, 'matricule' => 30, 'parent_phone' => 30, 'parent_name' => 60, 'parent_email' => 120];

    private const FILL = ['first_name', 'sex', 'birth_date', 'birth_place', 'matricule', 'parent_phone', 'parent_name', 'parent_email'];

    /**
     * Sans $save, rien n'est écrit : on compte seulement ce qui serait fait.
     *
     * @param  array<int, mixed>  $rows
     * @return array{added: int, completed: int, same: int, no_class: int, classes: list<string>}
     */
    public function import(School $school, array $rows, ?string $fallback, bool $save): array
    {
        return DB::transaction(function () use ($school, $rows, $fallback, $save) {
            $school = School::query()->when($save, fn ($q) => $q->lockForUpdate())->findOrFail($school->id);
            $classes = $school->classes()->get(['uid', 'name', 'position']);
            $byClass = $classes->mapWithKeys(fn (SchoolClass $c) => [self::classKey($c->name) => $c->uid])->all();
            $fallback = $classes->contains('uid', $fallback) ? $fallback : null;
            $students = $school->students()->orderBy('id')->get();
            $rows = array_values(array_filter(array_map($this->clean(...), $rows)));

            $byMatricule = $byName = $parents = [];
            foreach ($students as $s) {
                $this->index($s, $byMatricule, $byName);
                $this->parent($parents, $s->parent_phone, $s->parent_name);
            }
            foreach ($rows as $r) {
                $this->parent($parents, $r['parent_phone'], $r['parent_name']);
            }

            $created = $changed = [];
            $same = $noClass = 0;
            foreach ($rows as $r) {
                $name = $r['class'];
                unset($r['class']);
                $known = $r['matricule'] === null ? null : ($byMatricule[Str::slug($r['matricule'])] ?? null);
                $class = $name === null ? $fallback : ($byClass[self::classKey($name)] ?? null);
                if ($class === null && $known === null) {
                    if ($name === null) {
                        $noClass++;

                        continue;
                    }
                    $class = $byClass[self::classKey($name)] = 'k'.Str::lower(Str::random(16));
                    $created[$class] = $name;
                }
                $key = SiblingService::key($r['parent_phone']);
                $r['parent_name'] = $parents[$key] ?? $r['parent_name'];

                $student = $known ?? $byName[$class.'|'.SignupService::nameKey($r['last_name'].' '.$r['first_name'])] ?? null;
                if ($student === null) {
                    $student = new Student(['school_id' => $school->id, 'uid' => 'e'.Str::lower(Str::random(16)), 'class_uid' => $class] + $r);
                    $this->index($student, $byMatricule, $byName);
                    $changed[$student->uid] = $student;

                    continue;
                }
                // Le nom et l'e-mail d'un parent ne vont jamais avec le téléphone d'un autre.
                $conflict = $student->parent_phone && $key !== null && SiblingService::key($student->parent_phone) !== $key;
                $missing = array_filter($r, fn ($v, $k) => in_array($k, self::FILL, true) && $v !== null && ! $student->{$k} && ! (in_array($k, ['parent_name', 'parent_email'], true) && $conflict), ARRAY_FILTER_USE_BOTH);
                if ($missing === []) {
                    $same++;

                    continue;
                }
                if (! $student->exists) {
                    $same++; // doublon dans la liste elle-même
                }
                $student->fill($missing);
                $this->index($student, $byMatricule, $byName);
                $changed[$student->uid] = $student;
            }

            $added = count(array_filter($changed, fn (Student $s) => ! $s->exists));
            if ($save) {
                $this->save($school, $created, $changed, (int) $classes->max('position'));
            }

            return ['added' => $added, 'completed' => count($changed) - $added, 'same' => $same, 'no_class' => $noClass, 'classes' => array_values($created)];
        });
    }

    /**
     * @param  array<string, string>  $created
     * @param  array<string, Student>  $changed
     */
    private function save(School $school, array $created, array $changed, int $position): void
    {
        $now = now()->getTimestampMs();
        foreach ($created as $uid => $name) {
            $class = new SchoolClass(['school_id' => $school->id, 'uid' => $uid, 'name' => $name, 'position' => ++$position, 'grades_code' => AccountService::inviteCode('N')]);
            $class->forceFill(['client_updated_at' => $now, 'rev' => ++$school->rev])->save();
        }
        $families = [];
        foreach ($changed as $student) {
            $student->parent_key = SiblingService::key($student->parent_phone);
            if ($student->parent_key !== null && $student->isDirty('parent_key')) {
                $families[$student->parent_key] = $student;
            }
            $student->parent_code ??= AccountService::inviteCode('P');
            $student->student_code ??= AccountService::inviteCode('S');
            $student->forceFill(['client_updated_at' => max($now, (int) $student->client_updated_at + 1), 'rev' => ++$school->rev])->save();
        }
        foreach ($families as $student) {
            app(SiblingService::class)->settle(app(SiblingService::class)->family($student), $school);
        }
        $school->save();
    }

    /** « 6e A », « 6ème A », « 6 A » et « 6A » sont la même classe ; « 6E » seul est la classe E. */
    public static function classKey(string $name): string
    {
        $name = preg_replace('/(\d)\s*(?:[èe]me|[èe]re|nde|nd|re|e)(?![a-zà-ÿ])/u', '$1 ', $name);
        $name = preg_replace('/(\d)\s*(?:[ÈE]ME|[ÈE]RE|NDE|ND|RE|E)(?=\s*[A-Z0-9])/u', '$1 ', $name);
        $name = preg_replace('/^\s*(?:terminale|term|tle|t)(?![a-zà-ÿ])/iu', 'tle ', $name);

        return str_replace('-', '', Str::slug($name));
    }

    /** @return array<string, string|null>|null */
    private function clean(mixed $row): ?array
    {
        if (! is_array($row)) {
            return null;
        }
        $out = [];
        foreach (self::TEXTS as $k => $max) {
            $text = is_scalar($row[$k] ?? null) ? trim(mb_substr(trim((string) $row[$k]), 0, $max)) : '';
            $out[$k] = $text === '' ? null : $text;
        }
        if (! preg_match('/\p{L}/u', (string) $out['last_name'])) {
            return null;
        }
        if (SiblingService::key($out['parent_phone']) === null) {
            $out['parent_phone'] = null;
        }
        $out['parent_email'] = CodeDeliveryService::email($out['parent_email']);
        $out['sex'] = in_array($row['sex'] ?? null, ['F', 'M'], true) ? $row['sex'] : null;
        $date = $row['birth_date'] ?? null;
        $out['birth_date'] = is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d) && checkdate((int) $d[2], (int) $d[3], (int) $d[1]) && $date <= now()->format('Y-m-d') ? $date : null;

        return $out;
    }

    /**
     * @param  array<string, Student>  $byMatricule
     * @param  array<string, Student>  $byName
     */
    private function index(Student $s, array &$byMatricule, array &$byName): void
    {
        if ($s->matricule) {
            $byMatricule[Str::slug($s->matricule)] ??= $s;
        }
        $byName[$s->class_uid.'|'.SignupService::nameKey($s->fullName())] ??= $s;
    }

    /** @param  array<string, string>  $parents */
    private function parent(array &$parents, ?string $phone, ?string $name): void
    {
        $key = SiblingService::key($phone);
        if ($key !== null && $name) {
            $parents[$key] ??= $name;
        }
    }
}
