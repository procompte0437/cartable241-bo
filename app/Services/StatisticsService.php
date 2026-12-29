<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\Course;
use App\Models\Evaluation;
use App\Models\Grade;
use App\Models\Report;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Support\Collection;

/**
 * Statistiques et documents à exporter. Les moyennes viennent de ReportService : ce sont celles des bulletins.
 * Période : le numéro du trimestre ou du semestre, ou null pour toute l'année en cours.
 *
 * @phpstan-type Sheet array{name: string, title: string, head: list<string>, rows: list<list<string|int|float|null>>}
 */
class StatisticsService
{
    private const NONE = ['total' => 0, 'justified' => 0, 'unjustified' => 0, 'late' => 0];

    public function __construct(private ReportService $reports) {}

    public static function period(School $school, ?int $term): string
    {
        return $term === null ? 'Année '.$school->year : self::term($school, $term).' '.$school->year;
    }

    public static function term(School $school, int $term): string
    {
        return ($term === 1 ? '1er' : $term.'e').($school->terms === 2 ? ' semestre' : ' trimestre');
    }

    /**
     * Une ligne par établissement. La moyenne est celle des bulletins publiés.
     *
     * @param  Collection<int, School>  $schools
     * @return Sheet
     */
    public function schools(Collection $schools, ?int $term): array
    {
        $rows = [];
        foreach ($schools as $school) {
            $sum = self::add($this->absences($school, $term));
            $published = $this->published($school, null, $term);
            $rows[] = [
                $school->name, $school->city, $school->classes()->count(), $school->students()->count(), $school->staff()->where('role', 'teacher')->count(),
                $sum['total'], $sum['unjustified'], $sum['late'], $published->count(), ReportService::mean($published->pluck('data.avg')->filter(fn ($a) => $a !== null)->map(fn ($a) => (float) $a)->all()),
            ];
        }

        return ['name' => 'Établissements', 'title' => 'Statistiques par établissement · '.($term === null ? 'année en cours' : 'période '.$term),
            'head' => ['Établissement', 'Ville', 'Classes', 'Élèves', 'Enseignants', 'Absences', 'Non justifiées', 'Retards', 'Bulletins publiés', 'Moyenne des bulletins'], 'rows' => $rows];
    }

    /**
     * Une ligne par classe, avec le résumé de l'établissement.
     *
     * @return array{sheet: Sheet, uids: list<string>, summary: array{students: int, average: ?float, success: ?float, absences: array{total: int, justified: int, unjustified: int, late: int}}}
     */
    public function classes(School $school, ?int $term): array
    {
        $absences = $this->absences($school, $term);
        $students = $school->students()->get(['uid', 'class_uid', 'sex'])->groupBy('class_uid');
        $published = $this->published($school, null, $term)->countBy('class_uid');
        $rows = $uids = $all = [];
        foreach ($this->list($school) as $class) {
            $mine = $students[$class->uid] ?? collect();
            $averages = array_filter($this->averages($school, $class, $term, $mine->isEmpty()), fn (?float $a) => $a !== null);
            $all = [...$all, ...array_values($averages)];
            $sum = self::add($absences->only($mine->pluck('uid')->all()));
            $rows[] = [$class->name, $mine->count(), $mine->where('sex', 'F')->count(), $mine->where('sex', 'M')->count(), $sum['total'], $sum['unjustified'], $sum['late'],
                ReportService::mean($averages), self::success($averages), $published[$class->uid] ?? 0];
            $uids[] = $class->uid;
        }

        return [
            'sheet' => ['name' => 'Classes', 'title' => $this->title($school, 'Statistiques par classe', null, $term),
                'head' => ['Classe', 'Élèves', 'Filles', 'Garçons', 'Absences', 'Non justifiées', 'Retards', 'Moyenne', 'Réussite %', 'Bulletins publiés'], 'rows' => $rows],
            'uids' => $uids,
            'summary' => ['students' => $students->flatten(1)->count(), 'average' => ReportService::mean($all), 'success' => self::success($all),
                'absences' => self::add($absences->only($students->flatten(1)->pluck('uid')->all()))],
        ];
    }

    /**
     * Une ligne par élève de la classe.
     *
     * @return array{sheet: Sheet, uids: list<string>, summary: array{students: int, average: ?float, success: ?float, absences: array{total: int, justified: int, unjustified: int, late: int}}}
     */
    public function students(School $school, SchoolClass $class, ?int $term): array
    {
        $absences = $this->absences($school, $term);
        $students = $this->pupils($school, $class);
        $averages = $this->averages($school, $class, $term, $students->isEmpty());
        $scored = array_filter($averages, fn (?float $a) => $a !== null);
        $ranks = ReportService::ranks($averages);
        $rows = $students->map(function (Student $s) use ($absences, $averages, $ranks) {
            $a = $absences[$s->uid] ?? self::NONE;

            return [$s->fullName(), $s->matricule, $a['total'], $a['unjustified'], $a['late'], $averages[$s->uid] ?? null, $ranks[$s->uid] ?? null];
        })->all();

        return [
            'sheet' => ['name' => $class->name, 'title' => $this->title($school, 'Statistiques', $class, $term), 'head' => ['Élève', 'Matricule', 'Absences', 'Non justifiées', 'Retards', 'Moyenne', 'Rang'], 'rows' => $rows],
            'uids' => $students->pluck('uid')->all(),
            'summary' => ['students' => $students->count(), 'average' => ReportService::mean($scored), 'success' => self::success($scored), 'absences' => self::add($absences->only($students->pluck('uid')->all()))],
        ];
    }

    /** @return list<Sheet> */
    public function studentSheets(School $school, ?SchoolClass $class): array
    {
        $names = $this->list($school)->pluck('name', 'uid');

        return [['name' => 'Élèves', 'title' => $this->title($school, 'Liste des élèves', $class, null), 'head' => ['Classe', 'Nom', 'Prénom', 'Matricule', 'Sexe', 'Date de naissance', 'Lieu de naissance'],
            'rows' => $this->pupils($school, $class)->map(fn (Student $s) => [$names[$s->class_uid] ?? 'Sans classe', $s->last_name, $s->first_name, $s->matricule, $s->sex, self::day($s->birth_date), $s->birth_place])->all()]];
    }

    /**
     * Le total de chaque élève, puis chaque absence avec sa date et son motif.
     *
     * @return list<Sheet>
     */
    public function absenceSheets(School $school, ?SchoolClass $class, ?int $term): array
    {
        $names = $this->list($school)->pluck('name', 'uid');
        $students = $this->pupils($school, $class);
        $sums = $this->absences($school, $term);
        $by = $students->keyBy('uid');
        $place = array_flip($by->keys()->all());

        return [
            ['name' => 'Par élève', 'title' => $this->title($school, 'Absences et retards', $class, $term), 'head' => ['Classe', 'Élève', 'Matricule', 'Absences', 'Justifiées', 'Non justifiées', 'Retards'],
                'rows' => $students->map(fn (Student $s) => [$names[$s->class_uid] ?? 'Sans classe', $s->fullName(), $s->matricule, ...array_values($sums[$s->uid] ?? self::NONE)])->all()],
            ['name' => 'Détail', 'title' => $this->title($school, 'Détail des absences', $class, $term), 'head' => ['Date', 'Moment', 'Classe', 'Élève', 'Type', 'Justifiée', 'Motif'],
                'rows' => $this->absenceRows($school, $term)->whereIn('student_uid', $by->keys())->sortBy(fn (Absence $a) => [$a->day, $a->slot, $place[$a->student_uid]])
                    ->map(fn (Absence $a) => [self::day($a->day), self::slot($a->slot), $names[$by[$a->student_uid]->class_uid] ?? 'Sans classe', $by[$a->student_uid]->fullName(), $a->kind === 'retard' ? 'Retard' : 'Absence', $a->justified ? 'Oui' : 'Non', $a->reason ?? $a->parent_reason])->values()->all()],
        ];
    }

    /**
     * Relevé de notes : les moyennes de chaque classe ; pour une seule classe, toutes les notes de chaque matière aussi.
     *
     * @return list<Sheet>
     */
    public function gradeSheets(School $school, ?SchoolClass $class, ?int $term): array
    {
        $sheets = [];
        foreach ($class ? [$class] : $this->list($school) as $c) {
            $sheets[] = $term === null ? $this->yearSheet($school, $c) : $this->termSheet($school, $c, $term);
        }

        return array_values(array_filter([...$sheets, ...($class ? $this->subjectSheets($school, $class, $term) : [])], fn (array $s) => $class !== null || $s['rows'] !== []));
    }

    /**
     * Résultats des bulletins, une feuille par période.
     *
     * @return list<Sheet>
     */
    public function reportSheets(School $school, ?SchoolClass $class, ?int $term): array
    {
        $sheets = [];
        foreach (collect($this->reportCards($school, $class, $term))->groupBy('term') as $t => $cards) {
            $sheets[] = ['name' => self::term($school, $t), 'title' => $this->title($school, 'Résultats des bulletins', $class, $t), 'head' => ['Classe', 'Élève', 'Matricule', 'Moyenne', 'Rang', 'Classés', 'Moyenne de la classe', 'Mention', 'Absences', 'Retards', 'Bulletin'],
                'rows' => $cards->map(fn (array $r) => [$r['class'], $r['name'], $r['matricule'], (float) $r['avg'], $r['rank'], $r['ranked'], $r['classAvg'] === null ? null : (float) $r['classAvg'], $r['mention'], $r['absences']['total'], $r['absences']['late'], isset($r['publishedAt']) ? 'Publié' : 'Non publié'])->values()->all()];
        }

        return $sheets;
    }

    /**
     * Bulletins à imprimer. Un bulletin publié est repris tel quel ; sinon c'est un aperçu, calculé maintenant.
     *
     * @return list<array<string, mixed>>
     */
    public function reportCards(School $school, ?SchoolClass $class, ?int $term): array
    {
        $published = $this->published($school, $class, $term)->keyBy(fn (Report $r) => $r->term.'.'.$r->student_uid);
        $filled = $this->filledClasses($school);
        $cards = [];
        foreach ($term === null ? $this->gradedTerms($school) : [$term] as $t) {
            foreach (($class ? collect([$class]) : $this->list($school))->whereIn('uid', $filled) as $c) {
                foreach ($this->reports->compute($school, $c->uid, $t) as $card) {
                    $card = $published->get($t.'.'.$card['uid'])?->data ?? $card;
                    if ($card['avg'] !== null) {
                        $cards[] = $card;
                    }
                }
            }
        }

        return $cards;
    }

    /**
     * Tout ce qu'une période dit d'un élève : le bulletin publié, sinon le calcul du moment. Les années passées viennent des bulletins publiés.
     *
     * @return list<array<string, mixed>> la plus récente d'abord
     */
    public function studentCards(School $school, Student $student): array
    {
        $cards = Report::query()->where('school_id', $school->id)->where('student_uid', $student->uid)->where('deleted', false)->get()->mapWithKeys(fn (Report $r) => [$r->year.'.'.$r->term => $r->data])->all();
        if ($student->class_uid !== null && $school->classes()->where('uid', $student->class_uid)->exists()) {
            foreach ($this->gradedTerms($school) as $term) {
                if (! isset($cards[$school->year.'.'.$term])) {
                    $card = collect($this->reports->compute($school, $student->class_uid, $term))->firstWhere('uid', $student->uid);
                    if ($card !== null && $card['avg'] !== null) {
                        $cards[$school->year.'.'.$term] = $card;
                    }
                }
            }
        }
        krsort($cards);

        return array_values($cards);
    }

    /**
     * Chaque note de l'année en cours, par période puis par matière.
     *
     * @return Sheet
     */
    public function studentGrades(School $school, Student $student): array
    {
        $subjects = Subject::query()->where('school_id', $school->id)->pluck('name', 'uid');
        $grades = Grade::query()->where('school_id', $school->id)->where('student_uid', $student->uid)->where('deleted', false)->get()->keyBy('eval_uid');
        $evaluations = Evaluation::query()->where('school_id', $school->id)->where('year', $school->year)->whereIn('uid', $grades->keys())->where('deleted', false)->get();
        $courses = Course::query()->where('school_id', $school->id)->whereIn('uid', $evaluations->pluck('course_uid'))->pluck('subject_uid', 'uid');
        $name = fn (Evaluation $e): string => $subjects[$courses[$e->course_uid] ?? ''] ?? 'Matière';

        return ['name' => 'Notes', 'title' => implode(' · ', [$school->name, 'Notes de '.$student->fullName(), self::period($school, null)]), 'head' => ['Période', 'Matière', 'Évaluation', 'Date', 'Note', 'Sur', 'Poids'],
            'rows' => $evaluations->filter(fn (Evaluation $e) => $grades[$e->uid]->absent || $grades[$e->uid]->value !== null)->sortBy(fn (Evaluation $e) => [$e->term, $name($e), $e->held_on])
                ->map(fn (Evaluation $e) => [self::term($school, $e->term), $name($e), $e->title, self::day($e->held_on), $grades[$e->uid]->absent ? 'Abs' : $grades[$e->uid]->value, $e->max, $e->weight])->values()->all()];
    }

    /**
     * @return array{sum: array{total: int, justified: int, unjustified: int, late: int}, sheet: Sheet}
     */
    public function studentAbsences(School $school, Student $student): array
    {
        $rows = $this->absenceRows($school, null)->where('student_uid', $student->uid);

        return ['sum' => $this->sum($rows), 'sheet' => ['name' => 'Absences', 'title' => implode(' · ', [$school->name, 'Absences de '.$student->fullName(), self::period($school, null)]), 'head' => ['Date', 'Moment', 'Type', 'Justifiée', 'Motif'],
            'rows' => $rows->sortBy(fn (Absence $a) => [$a->day, $a->slot])->map(fn (Absence $a) => [self::day($a->day), self::slot($a->slot), $a->kind === 'retard' ? 'Retard' : 'Absence', $a->justified ? 'Oui' : 'Non', $a->reason ?? $a->parent_reason])->values()->all()]];
    }

    private static function slot(string $slot): string
    {
        return ['M' => 'Matin', 'A' => 'Après-midi'][$slot] ?? ((int) $slot).' h';
    }

    /** @return Sheet */
    private function termSheet(School $school, SchoolClass $class, int $term): array
    {
        $cards = $this->reports->compute($school, $class->uid, $term);

        return ['name' => $class->name, 'title' => $this->title($school, 'Relevé de notes', $class, $term), 'head' => ['Élève', ...array_map(fn (array $l) => $l['subject'].' (coef. '.str_replace('.', ',', (string) $l['coef']).')', $cards[0]['lines'] ?? []), 'Moyenne', 'Rang', 'Mention'],
            'rows' => array_map(fn (array $r) => [$r['name'], ...array_column($r['lines'], 'avg'), $r['avg'], $r['rank'], $r['mention']], $cards)];
    }

    /** @return Sheet */
    private function yearSheet(School $school, SchoolClass $class): array
    {
        $students = $this->pupils($school, $class);
        $terms = range(1, $school->terms);
        $by = array_map(fn (int $t) => $students->isEmpty() ? [] : $this->generals($school, $class, $t), $terms);
        $year = $this->merge($by);
        $ranks = ReportService::ranks($year);

        return ['name' => $class->name, 'title' => $this->title($school, 'Relevé de notes', $class, null), 'head' => ['Élève', ...array_map(fn (int $t) => self::term($school, $t), $terms), 'Moyenne annuelle', 'Rang'],
            'rows' => $students->map(fn (Student $s) => [$s->fullName(), ...array_map(fn (array $a) => $a[$s->uid] ?? null, $by), $year[$s->uid] ?? null, $ranks[$s->uid] ?? null])->all()];
    }

    /** @return list<Sheet> chaque note, une feuille par matière */
    private function subjectSheets(School $school, SchoolClass $class, ?int $term): array
    {
        $students = $this->pupils($school, $class);
        $subjects = Subject::query()->where('school_id', $school->id)->get()->keyBy('uid');
        $courses = Course::query()->where('school_id', $school->id)->where('class_uid', $class->uid)->where('deleted', false)->get()->sortBy(fn (Course $c) => [$subjects[$c->subject_uid]?->position ?? 0, $subjects[$c->subject_uid]?->name ?? '']);
        $evaluations = Evaluation::query()->where('school_id', $school->id)->where('year', $school->year)->whereIn('course_uid', $courses->pluck('uid'))->where('deleted', false)
            ->when($term, fn ($q) => $q->where('term', $term))->orderBy('term')->orderBy('held_on')->get();
        $grades = Grade::query()->where('school_id', $school->id)->whereIn('eval_uid', $evaluations->pluck('uid'))->where('deleted', false)->get()->keyBy(fn (Grade $g) => $g->eval_uid.'|'.$g->student_uid);
        $value = fn (?Grade $g) => match (true) {
            $g === null => null, $g->absent => 'Abs', default => $g->value
        };
        $sheets = [];
        foreach ($courses as $course) {
            $mine = $evaluations->where('course_uid', $course->uid);
            if ($mine->isEmpty()) {
                continue;
            }
            $name = $subjects[$course->subject_uid]?->name ?? 'Matière';
            $sheets[] = ['name' => $name, 'title' => $this->title($school, 'Notes de '.$name, $class, $term),
                'head' => ['Élève', ...$mine->map(fn (Evaluation $e) => ($term === null ? 'P'.$e->term.' · ' : '').$e->title.' du '.self::day($e->held_on).' /'.str_replace('.', ',', (string) $e->max))->values()->all()],
                'rows' => $students->map(fn (Student $s) => [$s->fullName(), ...$mine->map(fn (Evaluation $e) => $value($grades->get($e->uid.'|'.$s->uid)))->values()->all()])->all()];
        }

        return $sheets;
    }

    /** @return array<string, float|null> moyenne de chaque élève sur la période */
    private function averages(School $school, SchoolClass $class, ?int $term, bool $empty): array
    {
        if ($empty) {
            return [];
        }

        return $term !== null ? $this->generals($school, $class, $term) : $this->merge(array_map(fn (int $t) => $this->generals($school, $class, $t), $this->gradedTerms($school)));
    }

    /** @return array<string, float|null> */
    private function generals(School $school, SchoolClass $class, int $term): array
    {
        return array_column($this->reports->compute($school, $class->uid, $term), 'avg', 'uid');
    }

    /**
     * Moyenne annuelle : celle des périodes déjà notées, comme sur le bulletin de fin d'année.
     *
     * @param  list<array<string, float|null>>  $terms
     * @return array<string, float|null>
     */
    private function merge(array $terms): array
    {
        $out = [];
        foreach (array_keys(array_merge(...$terms ?: [[]])) as $uid) {
            $out[$uid] = ReportService::mean(array_filter(array_column($terms, $uid), fn (?float $a) => $a !== null));
        }

        return $out;
    }

    /** @return list<int> */
    private function gradedTerms(School $school): array
    {
        return Evaluation::query()->where('school_id', $school->id)->where('year', $school->year)->where('deleted', false)->whereBetween('term', [1, $school->terms])->distinct()->orderBy('term')->pluck('term')->map(fn ($t) => (int) $t)->all();
    }

    /** @return Collection<int, string> */
    private function filledClasses(School $school): Collection
    {
        return $school->students()->whereNotNull('class_uid')->distinct()->pluck('class_uid');
    }

    /** @return Collection<int, Report> */
    private function published(School $school, ?SchoolClass $class, ?int $term): Collection
    {
        return Report::query()->where('school_id', $school->id)->where('year', $school->year)->where('deleted', false)
            ->when($class, fn ($q) => $q->where('class_uid', $class->uid))->when($term, fn ($q) => $q->where('term', $term))->get();
    }

    /** @return Collection<int, Absence> */
    private function absenceRows(School $school, ?int $term): Collection
    {
        [$from, $until] = $term === null ? [$school->yearStart(), null] : $school->termRange($term);

        return Absence::query()->where('school_id', $school->id)->where('deleted', false)->where('day', '>=', $from)->when($until, fn ($q) => $q->where('day', '<', $until))->get();
    }

    /** @return Collection<string, array{total: int, justified: int, unjustified: int, late: int}> par élève */
    private function absences(School $school, ?int $term): Collection
    {
        return $this->absenceRows($school, $term)->groupBy('student_uid')->map(fn (Collection $rows) => $this->sum($rows));
    }

    /**
     * @param  Collection<int, Absence>  $rows
     * @return array{total: int, justified: int, unjustified: int, late: int}
     */
    private function sum(Collection $rows): array
    {
        $away = $rows->where('kind', '!=', 'retard');
        $justified = $away->where('justified', true)->count();

        return ['total' => $away->count(), 'justified' => $justified, 'unjustified' => $away->count() - $justified, 'late' => $rows->count() - $away->count()];
    }

    /** @return array{total: int, justified: int, unjustified: int, late: int} */
    private static function add(Collection $sums): array
    {
        return ['total' => $sums->sum('total'), 'justified' => $sums->sum('justified'), 'unjustified' => $sums->sum('unjustified'), 'late' => $sums->sum('late')];
    }

    /** @param  array<float>  $averages  part des élèves notés qui ont 10 ou plus */
    private static function success(array $averages): ?float
    {
        return $averages ? round(count(array_filter($averages, fn (float $a) => $a >= 10)) * 100 / count($averages), 1) : null;
    }

    /** @return Collection<int, SchoolClass> */
    private function list(School $school): Collection
    {
        return $school->classes()->orderBy('position')->orderBy('name')->get();
    }

    /** @return Collection<int, Student> dans l'ordre des classes puis des noms */
    private function pupils(School $school, ?SchoolClass $class): Collection
    {
        $order = $this->list($school)->pluck('uid')->flip();

        return $school->students()->when($class, fn ($q) => $q->where('class_uid', $class->uid))->orderBy('last_name')->orderBy('first_name')->get()
            ->sortBy(fn (Student $s) => $order[$s->class_uid] ?? PHP_INT_MAX)->values();
    }

    private function title(School $school, string $what, ?SchoolClass $class, ?int $term): string
    {
        return implode(' · ', array_filter([$school->name, $what, $class?->name, self::period($school, $term)]));
    }

    public static function day(?string $iso): ?string
    {
        return $iso ? implode('/', array_reverse(explode('-', $iso))) : null;
    }
}
