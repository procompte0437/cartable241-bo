<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\Course;
use App\Models\Evaluation;
use App\Models\Grade;
use App\Models\Remark;
use App\Models\Report;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;

/**
 * Calcul des bulletins d'une classe.
 *
 * - Moyenne d'une matière : notes ramenées sur 20, pondérées par le poids de chaque
 *   évaluation. Une absence ou une note manquante ne compte pas (ce n'est pas un zéro).
 * - Moyenne générale : moyennes des matières pondérées par leur coefficient. Une
 *   matière sans aucune note est ignorée.
 * - Tout est arrondi au centième à chaque étape, pour qu'on retrouve le résultat à la
 *   main à partir du bulletin imprimé. À égalité, les élèves ont le même rang.
 */
class ReportService
{
    /** Bulletins de la classe, dans l'ordre alphabétique. */
    public function compute(School $school, string $classUid, int $term): array
    {
        $class = SchoolClass::query()->where('school_id', $school->id)->where('uid', $classUid)->where('deleted', false)->firstOrFail();
        $students = Student::query()->where('school_id', $school->id)->where('class_uid', $classUid)->where('deleted', false)
            ->orderBy('last_name')->orderBy('first_name')->get();
        $courses = Course::query()->where('school_id', $school->id)->where('class_uid', $classUid)->where('deleted', false)->get();
        $subjects = Subject::query()->where('school_id', $school->id)->get()->keyBy('uid');
        $staff = Staff::query()->where('school_id', $school->id)->pluck('name', 'uid');
        $courses = $courses->sortBy(fn (Course $c) => [$subjects[$c->subject_uid]?->position ?? 0, $subjects[$c->subject_uid]?->name ?? ''])->values();
        $uids = $students->pluck('uid')->all();

        $averages = $this->averages($school, $courses, $uids, $term);
        $general = $this->generals($courses, $averages, $uids);
        $ranks = self::ranks($general);
        $scored = array_filter($general, fn ($a) => $a !== null);

        $annual = [];
        $annualRanks = [];
        if ($term === $school->terms) {
            $byTerm = [];
            for ($t = 1; $t < $term; $t++) {
                $byTerm[] = $this->generals($courses, $this->averages($school, $courses, $uids, $t), $uids);
            }
            $byTerm[] = $general;
            foreach ($uids as $uid) {
                $annual[$uid] = self::mean(array_filter(array_column($byTerm, $uid), fn ($a) => $a !== null));
            }
            $annualRanks = self::ranks($annual);
        }

        $remarks = Remark::query()->where('school_id', $school->id)->where('term', $term)->where('deleted', false)
            ->whereIn('student_uid', $uids)->get()->keyBy(fn (Remark $r) => ($r->course_uid ?? '_').'.'.$r->student_uid);
        $absences = $this->absences($school, $uids, $term);

        return $students->map(function (Student $s) use ($school, $class, $term, $courses, $subjects, $staff, $averages, $general, $ranks, $scored, $annual, $annualRanks, $remarks, $absences, $students) {
            $lines = [];
            $coefs = 0;
            $total = 0;
            foreach ($courses as $c) {
                $all = array_filter($averages[$c->uid], fn ($a) => $a !== null);
                $avg = $averages[$c->uid][$s->uid];
                if ($avg !== null) {
                    $coefs += $c->coef;
                    $total += $avg * $c->coef;
                }
                $lines[] = [
                    'subject' => $subjects[$c->subject_uid]?->name ?? '—', 'teacher' => $staff[$c->staff_uid] ?? null, 'coef' => $c->coef,
                    'avg' => $avg, 'points' => $avg === null ? null : round($avg * $c->coef, 2),
                    'classAvg' => self::mean($all), 'min' => $all ? min($all) : null, 'max' => $all ? max($all) : null,
                    'rank' => self::ranks($averages[$c->uid])[$s->uid] ?? null,
                    'remark' => $remarks->get($c->uid.'.'.$s->uid)?->text,
                ];
            }

            return [
                'uid' => $s->uid, 'name' => $s->fullName(), 'matricule' => $s->matricule, 'sex' => $s->sex, 'birth_date' => $s->birth_date, 'birth_place' => $s->birth_place,
                'school' => ['name' => $school->name, 'city' => $school->city, 'phone' => $school->phone, 'head' => $school->head],
                'year' => $school->year, 'term' => $term, 'terms' => $school->terms, 'class' => $class->name, 'size' => $students->count(),
                'lines' => $lines, 'coefs' => $coefs, 'total' => round($total, 2),
                'avg' => $general[$s->uid], 'rank' => $ranks[$s->uid] ?? null, 'ranked' => count($scored),
                'classAvg' => self::mean($scored), 'min' => $scored ? min($scored) : null, 'max' => $scored ? max($scored) : null,
                'annual' => $annual[$s->uid] ?? null, 'annualRank' => $annualRanks[$s->uid] ?? null,
                'mention' => self::mention($general[$s->uid]),
                'absences' => $absences[$s->uid],
                'remark' => $remarks->get('_.'.$s->uid)?->text,
            ];
        })->all();
    }

    /** Fige et montre aux familles les bulletins de la classe. */
    public function publish(School $school, string $classUid, int $term): int
    {
        return DB::transaction(function () use ($school, $classUid, $term) {
            $locked = School::query()->lockForUpdate()->findOrFail($school->id);
            $now = now()->getTimestampMs();
            $this->withdraw($locked, $classUid, $term); // un élève parti entre-temps ne garde pas l'ancien
            $done = [];
            foreach ($this->compute($locked, $classUid, $term) as $data) {
                if ($data['avg'] === null) {
                    continue; // aucune note : pas de bulletin vide
                }
                Report::query()->updateOrCreate(['school_id' => $locked->id, 'uid' => $locked->year.'.'.$term.'.'.$data['uid']], [
                    'year' => $locked->year,
                    'student_uid' => $data['uid'], 'class_uid' => $classUid, 'term' => $term, 'data' => $data + ['publishedAt' => $now],
                    'deleted' => false, 'client_updated_at' => $now, 'rev' => ++$locked->rev,
                ]);
                $done[] = $data['uid'];
            }
            $locked->save();
            app(AlertService::class)->reportsPublished($locked, $classUid, $term, $done);

            return count($done);
        });
    }

    public function unpublish(School $school, string $classUid, int $term): void
    {
        DB::transaction(function () use ($school, $classUid, $term) {
            $locked = School::query()->lockForUpdate()->findOrFail($school->id);
            app(AlertService::class)->reportsWithdrawn($locked, $term, $this->withdraw($locked, $classUid, $term));
            $locked->save();
        });
    }

    /** @return string[] élèves dont le bulletin est retiré */
    private function withdraw(School $locked, string $classUid, int $term): array
    {
        $students = [];
        foreach (Report::query()->where('school_id', $locked->id)->where('year', $locked->year)->where('class_uid', $classUid)->where('term', $term)->where('deleted', false)->get() as $report) {
            $report->forceFill(['deleted' => true, 'rev' => ++$locked->rev])->save();
            $students[] = $report->student_uid;
        }

        return $students;
    }

    /** @return array<string, array<string, float|null>> moyenne par matière puis par élève */
    private function averages(School $school, $courses, array $uids, int $term): array
    {
        $evals = Evaluation::query()->where('school_id', $school->id)->whereIn('course_uid', $courses->pluck('uid'))
            ->where('year', $school->year)->where('term', $term)->where('deleted', false)->get()->keyBy('uid');
        $sums = [];
        Grade::query()->where('school_id', $school->id)->whereIn('eval_uid', $evals->keys())->whereIn('student_uid', $uids)
            ->where('deleted', false)->where('absent', false)->whereNotNull('value')->get()
            ->each(function (Grade $g) use ($evals, &$sums) {
                $e = $evals[$g->eval_uid];
                $sums[$e->course_uid][$g->student_uid][0] = ($sums[$e->course_uid][$g->student_uid][0] ?? 0) + $g->value / $e->max * 20 * $e->weight;
                $sums[$e->course_uid][$g->student_uid][1] = ($sums[$e->course_uid][$g->student_uid][1] ?? 0) + $e->weight;
            });

        $out = [];
        foreach ($courses as $c) {
            foreach ($uids as $uid) {
                $s = $sums[$c->uid][$uid] ?? null;
                $out[$c->uid][$uid] = $s ? round($s[0] / $s[1], 2) : null;
            }
            $out[$c->uid] ??= [];
        }

        return $out;
    }

    /** @return array<string, float|null> moyenne générale par élève */
    private function generals($courses, array $averages, array $uids): array
    {
        $out = [];
        foreach ($uids as $uid) {
            $points = 0;
            $coefs = 0;
            foreach ($courses as $c) {
                if ($averages[$c->uid][$uid] !== null) {
                    $points += $averages[$c->uid][$uid] * $c->coef;
                    $coefs += $c->coef;
                }
            }
            $out[$uid] = $coefs > 0 ? round($points / $coefs, 2) : null;
        }

        return $out;
    }

    /** Absences et retards de la période, avec le cumul depuis la rentrée dans « year ». */
    private function absences(School $school, array $uids, int $term): array
    {
        [$from, $until] = $school->termRange($term);
        $none = ['total' => 0, 'unjustified' => 0, 'late' => 0];
        $out = array_fill_keys($uids, $none + ['year' => $none]);
        Absence::query()->where('school_id', $school->id)->whereIn('student_uid', $uids)->where('deleted', false)
            ->where('day', '>=', $school->yearStart())->when($until, fn ($q) => $q->where('day', '<', $until))->get()
            ->each(function (Absence $a) use (&$out, $from) {
                $add = function (array &$sum) use ($a) {
                    if ($a->kind === 'retard') {
                        $sum['late']++;
                    } else {
                        $sum['total']++;
                        $sum['unjustified'] += $a->justified ? 0 : 1;
                    }
                };
                $add($out[$a->student_uid]['year']);
                if ($a->day >= $from) {
                    $add($out[$a->student_uid]);
                }
            });

        return $out;
    }

    /** @return array<string, int> */
    private static function ranks(array $scores): array
    {
        $scores = array_filter($scores, fn ($a) => $a !== null);
        arsort($scores);
        $ranks = [];
        $i = 0;
        $previous = null;
        $rank = 0;
        foreach ($scores as $uid => $score) {
            $i++;
            if ($score !== $previous) {
                $rank = $i;
                $previous = $score;
            }
            $ranks[$uid] = $rank;
        }

        return $ranks;
    }

    private static function mean(array $values): ?float
    {
        return $values ? round(array_sum($values) / count($values), 2) : null;
    }

    private static function mention(?float $avg): ?string
    {
        return match (true) {
            $avg === null => null,
            $avg >= 16 => 'Très bien',
            $avg >= 14 => 'Bien',
            $avg >= 12 => 'Assez bien',
            $avg >= 10 => 'Passable',
            default => 'Insuffisant',
        };
    }
}
