<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\Alert;
use App\Models\Course;
use App\Models\Evaluation;
use App\Models\Fee;
use App\Models\Grade;
use App\Models\Lesson;
use App\Models\Notice;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Remark;
use App\Models\Report;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Synchronisation des données d'une école avec les téléphones de son personnel.
 *
 * Même principe qu'Ardoise241 : le téléphone travaille hors ligne, envoie ses
 * lignes modifiées puis récupère tout ce dont la révision dépasse son curseur ;
 * en cas de conflit la modification la plus récente gagne.
 *
 * En plus, ici, chacun n'a pas les mêmes droits : la direction voit et modifie
 * tout, un enseignant seulement ses matières et ses classes, où il peut corriger
 * le nom d'un élève qui s'est inscrit lui-même. Toute ligne non
 * autorisée est refusée (« rejected ») et le téléphone l'annule.
 */
class SyncService
{
    /** Dans l'ordre des dépendances : une évaluation arrive avant ses notes. */
    public const TABLES = [
        'classes' => SchoolClass::class,
        'subjects' => Subject::class,
        'staff' => Staff::class,
        'courses' => Course::class,
        'lessons' => Lesson::class,
        'programs' => Program::class,
        'students' => Student::class,
        'evaluations' => Evaluation::class,
        'grades' => Grade::class,
        'absences' => Absence::class,
        'remarks' => Remark::class,
        'notices' => Notice::class,
        'reports' => Report::class,
        'fees' => Fee::class,
        'payments' => Payment::class,
    ];

    public const MAX_ROWS = 1000;

    public const MAX_IMAGES = 5;

    public const MAX_CHAPTERS = 100;

    public const MAX_SUBJECTS = 30;

    /** Colonnes envoyées au téléphone, en plus de uid, deleted et updatedAt. */
    private const COLUMNS = [
        'classes' => ['name', 'level', 'position', 'grades_code'],
        'subjects' => ['name', 'position'],
        'staff' => ['name', 'phone', 'email', 'role', 'subject_uids', 'invite_code', 'account_id', 'disabled'],
        'courses' => ['class_uid', 'subject_uid', 'staff_uid', 'coef'],
        'lessons' => ['course_uid', 'weekday', 'starts_at', 'ends_at', 'room'],
        'programs' => ['course_uid', 'year', 'chapters'],
        'students' => ['class_uid', 'matricule', 'last_name', 'first_name', 'sex', 'birth_date', 'birth_place', 'parent_name', 'parent_phone', 'parent_email', 'parent_code', 'student_code', 'parents', 'has_account', 'photo_hash', 'self_signup', 'class_history'],
        'evaluations' => ['course_uid', 'year', 'term', 'title', 'held_on', 'max', 'weight'],
        'grades' => ['eval_uid', 'student_uid', 'value', 'absent', 'history'],
        'absences' => ['student_uid', 'class_uid', 'day', 'slot', 'kind', 'justified', 'reason', 'parent_reason'],
        'remarks' => ['student_uid', 'course_uid', 'term', 'text'],
        'notices' => ['kind', 'audience', 'class_uid', 'title', 'body', 'due_on', 'author_uid', 'author_name', 'sent_at', 'images'],
        'reports' => ['student_uid', 'class_uid', 'year', 'term', 'data'],
        'fees' => ['name', 'class_uid', 'student_uid', 'year', 'amount', 'due_on'],
        'payments' => ['student_uid', 'year', 'amount', 'paid_on', 'method', 'number', 'reference', 'author_uid', 'author_name', 'cancelled', 'cancel_reason', 'cancelled_by'],
    ];

    /** @var array{classes: string[], courses: string[], students: string[]}|null portée d'un enseignant, null pour la direction */
    private ?array $scope = null;

    private School $school;

    private Staff $me;

    /** @var array<string, string[]> évaluation => élèves dont la note a changé */
    private array $graded = [];

    /** @var array<string, array{string, string, string}> appels modifiés : classe, jour, moment */
    private array $rolls = [];

    public function __construct(private GradeLockService $locks) {}

    public function sync(School $school, Staff $me, array $changes, int $since, ?string $scopeTag): array
    {
        $this->me = $me;
        $touched = $rejected = [];

        DB::transaction(function () use ($school, $changes, &$touched, &$rejected) {
            $this->school = School::query()->lockForUpdate()->findOrFail($school->id);
            $this->loadScope();

            [$touched, $rejected] = $this->write($changes);
            $this->school->last_sync_at = now();
            $this->school->save();
            $this->loadScope(); // la direction a pu changer ses propres classes
        });

        $tag = $this->scope === null ? 'direction' : md5(json_encode($this->scope));
        $reset = $since > 0 && $scopeTag !== $tag; // ce qu'il a le droit de voir a changé : on repart de zéro
        $from = $reset ? 0 : $since;

        $rows = [];
        foreach (array_keys(self::TABLES) as $table) {
            $rows[$table] = $this->pull($table, $from, $touched[$table] ?? []);
        }

        return ['cursor' => $this->school->rev, 'scope' => $tag, 'reset' => $reset, 'rejected' => $rejected, 'rows' => $rows];
    }

    /**
     * Lignes écrites depuis le back-office, avec les droits et les règles de la direction ; les téléphones
     * les reçoivent à leur prochaine synchronisation.
     *
     * @param  array<string, list<array<string, mixed>>>  $changes
     */
    public function administer(School $school, array $changes): void
    {
        $this->me = new Staff(['uid' => 'admin', 'name' => 'Administration', 'role' => 'direction']);
        DB::transaction(function () use ($school, $changes) {
            $this->school = School::query()->lockForUpdate()->findOrFail($school->id);
            $this->loadScope();
            [, $rejected] = $this->write($changes);
            if ($rejected !== []) {
                throw new DomainException('Ces informations ne peuvent pas être enregistrées. Vérifiez-les.');
            }
            $this->school->save();
        });
    }

    /**
     * L'école est déjà verrouillée.
     *
     * @return array{array<string, list<string>>, list<array{table: string, uid: string}>} lignes traitées, puis lignes refusées
     */
    private function write(array $changes): array
    {
        $touched = $rejected = [];
        foreach (self::TABLES as $table => $model) {
            $rows = array_slice(array_filter((array) ($changes[$table] ?? []), 'is_array'), 0, self::MAX_ROWS);
            if ($rows === []) {
                continue;
            }
            $uids = array_values(array_filter(array_map(fn ($r) => self::uid($r['uid'] ?? null, 100), $rows)));
            $existing = $model::query()->where('school_id', $this->school->id)->whereIn('uid', $uids)->get()->keyBy('uid');
            $refs = $this->references($table, $rows);

            foreach ($rows as $row) {
                $uid = self::uid($row['uid'] ?? null, 100);
                if ($uid === null) {
                    continue;
                }
                $record = $existing->get($uid);
                if (! $this->apply($table, $model, $uid, $row, $record, $refs)) {
                    $rejected[] = ['table' => $table, 'uid' => $uid];
                } else {
                    // Renvoyée même si elle était ancienne : le téléphone reprend la version du serveur.
                    $touched[$table][] = $uid;
                }
            }
        }
        $this->announce();

        return [$touched, $rejected];
    }

    // ---------------------------------------------------------------- lecture

    private function loadScope(): void
    {
        if ($this->me->isDirection()) {
            $this->scope = null;

            return;
        }
        $courses = Course::query()->where('school_id', $this->school->id)->where('deleted', false)
            ->where('staff_uid', $this->me->uid)->orderBy('uid')->get(['uid', 'class_uid']);
        $classes = $courses->pluck('class_uid')->unique()->sort()->values()->all();

        $this->scope = [
            'courses' => $courses->pluck('uid')->all(),
            'classes' => $classes,
            'students' => Student::query()->where('school_id', $this->school->id)->where('deleted', false)
                ->whereIn('class_uid', $classes)->orderBy('uid')->pluck('uid')->all(),
        ];
        if ($this->me->isCenseur()) {
            $this->scope['role'] = 'censeur'; // il voit plus qu'un enseignant : changer de rôle relit tout
        }
    }

    /** Messages que cette personne peut lire, donc aussi leurs photos. */
    public function noticesFor(School $school, Staff $me): Builder
    {
        $this->school = $school;
        $this->me = $me;
        $this->loadScope();

        return $this->visible('notices')->where('deleted', false);
    }

    private function visible(string $table): Builder
    {
        $query = self::TABLES[$table]::query()->where('school_id', $this->school->id);
        if ($this->scope === null) {
            return $query;
        }
        if ($this->me->isCenseur() && in_array($table, ['classes', 'students'], true)) {
            return $query; // il distribue les codes de toutes les classes
        }
        $mine = fn (string $column) => fn ($q) => $q->from('enseignements')->select($column)->where('school_id', $this->school->id)
            ->where('deleted', false)->where('staff_uid', $this->me->uid);

        return match ($table) {
            'classes' => $query->whereIn('uid', $mine('class_uid')),
            'subjects' => $query,
            'staff' => $query->where('uid', $this->me->uid),
            'courses' => $query->where('staff_uid', $this->me->uid),
            'students', 'absences' => $query->whereIn('class_uid', $mine('class_uid')),
            'evaluations', 'remarks', 'lessons', 'programs' => $query->whereIn('course_uid', $mine('uid')),
            'grades' => $query->whereIn('eval_uid', Evaluation::query()->select('uid')->where('school_id', $this->school->id)->whereIn('course_uid', $mine('uid'))),
            'notices' => $query->where(fn ($q) => $q->whereIn('audience', ['all', 'staff'])
                ->orWhere(fn ($w) => $w->where('audience', 'class')->whereIn('class_uid', $mine('class_uid')))),
            'reports', 'fees', 'payments' => $query->whereRaw('1 = 0'), // réservés à la direction
        };
    }

    private function pull(string $table, int $since, array $also): array
    {
        $columns = self::COLUMNS[$table];

        return $this->visible($table)
            ->where(fn ($q) => $q->where('rev', '>', $since)->when($also, fn ($w) => $w->orWhereIn('uid', $also)))
            ->when($since === 0 && ! $also, fn ($q) => $q->where('deleted', false))
            ->get(['uid', 'deleted', 'client_updated_at', ...$columns])
            ->map(function (SchoolRecord $r) use ($table, $columns) {
                $out = ['uid' => $r->uid, 'deleted' => $r->deleted, 'updatedAt' => $r->client_updated_at];
                foreach ($columns as $c) {
                    $out[$c] = $r->{$c};
                }
                if ($table === 'staff') {
                    $out['joined'] = $r->account_id !== null;
                    unset($out['account_id']);
                    if ($r->uid === 'owner' && $this->me->uid !== 'owner') {
                        unset($out['invite_code']); // ce code ouvre l'école entière : lui seul le voit
                    }
                }
                if ($this->scope !== null && ! $this->me->isCenseur()) {
                    unset($out['parent_code'], $out['student_code'], $out['grades_code'], $out['parent_name'], $out['parent_phone'], $out['parent_email'], $out['email']); // réservés à la direction et au censeur
                }

                return $out;
            })->all();
    }

    // ---------------------------------------------------------------- écriture

    /** Lignes citées par le lot (élèves, évaluations), chargées en une fois. */
    private function references(string $table, array $rows): array
    {
        $refs = ['students' => collect(), 'evaluations' => collect()];
        $pick = fn (string $key) => array_values(array_unique(array_filter(array_map(fn ($r) => self::uid($r[$key] ?? null), $rows))));
        if (in_array($table, ['grades', 'absences', 'remarks', 'payments'], true)) {
            $refs['students'] = Student::query()->where('school_id', $this->school->id)->whereIn('uid', $pick('student_uid'))->get(['uid', 'class_uid'])->keyBy('uid');
        }
        if ($table === 'grades') {
            $refs['evaluations'] = Evaluation::query()->where('school_id', $this->school->id)->whereIn('uid', $pick('eval_uid'))->get()->keyBy('uid');
        }

        return $refs;
    }

    /** Renvoie false si la ligne est refusée. */
    private function apply(string $table, string $model, string $uid, array $row, ?SchoolRecord $record, array $refs): bool
    {
        $values = $this->values($table, $row);
        $deleted = (bool) ($row['deleted'] ?? false);
        if ($values === null || ! $this->allowed($table, $uid, $values, $record, $refs, $deleted)) {
            return false;
        }

        // Une horloge de téléphone en avance ne doit pas verrouiller la ligne.
        $updatedAt = min(max(0, (int) ($row['updatedAt'] ?? 0)), now()->getTimestampMs() + 60_000);
        if ($record && $record->client_updated_at > $updatedAt) {
            return true; // le serveur a plus récent : il la renvoie
        }

        if ($this->scope !== null && $record && $this->locks->needsCode($table, $record, $values, $deleted, $updatedAt) && ! $this->locks->opens($record, $row['code'] ?? null)) {
            return false;
        }

        $record ??= new $model(['school_id' => $this->school->id, 'uid' => $uid]);

        if ($table === 'staff') {
            if (! array_key_exists('subject_uids', $row)) {
                unset($values['subject_uids']); // ancienne version de l'application
            }
            if (! array_key_exists('email', $row)) {
                unset($values['email']);
            }
            if ($uid === 'owner') { // le créateur reste à la direction de son école
                $values['role'] = 'direction';
                $deleted = false;
            }
            if ($deleted) {
                $record->account_id = null;
                $record->invite_code = null;
                $values['email'] = null;
            } elseif (! $record->invite_code) {
                $record->invite_code = AccountService::inviteCode('E');
            }
        }
        if ($table === 'classes' && ! $deleted) {
            $record->grades_code ??= AccountService::inviteCode('N');
        }
        if ($table === 'students' && ! $deleted) {
            $record->parent_code ??= AccountService::inviteCode('P');
            $record->student_code ??= AccountService::inviteCode('S');
        }
        $family = $table === 'students' ? $record->parent_key : null;
        if ($table === 'students') {
            if (! array_key_exists('parent_phone', $row)) {
                unset($values['parent_name'], $values['parent_phone']); // ancienne version de l'application
            } else {
                $values['parent_key'] = SiblingService::key($values['parent_phone']);
            }
            if (! array_key_exists('parent_email', $row)) { // ancienne version : l'adresse ne suit pas un autre parent
                unset($values['parent_email']);
                if ($family !== null && array_key_exists('parent_key', $values) && $values['parent_key'] !== $family) {
                    $values['parent_email'] = null;
                }
            }
        }
        if ($table === 'students' && $this->scope !== null) {
            $values = array_intersect_key($values, ['last_name' => true, 'first_name' => true]); // un enseignant corrige le nom, rien d'autre
        }
        if ($table === 'absences' && $this->scope !== null) {
            unset($values['justified'], $values['reason']); // seule la direction justifie
        }
        if ($table === 'notices' && ! $record->exists) {
            $values += ['author_uid' => $this->me->uid, 'author_name' => $this->me->name];
        }

        if ($table === 'notices' && ! array_key_exists('images', $row)) {
            unset($values['images']); // ancienne version de l'application : elle ne connaît pas les photos
        }
        $images = $table === 'notices' ? (array) $record->images : [];

        if ($table === 'evaluations' && $record->exists) {
            unset($values['year']); // une évaluation reste dans l'année où elle a été créée
        }

        if ($table === 'payments') {
            if ($deleted) {
                return false; // un paiement ne disparaît jamais, il s'annule
            }
            if ($record->exists && $record->year !== $this->school->year && $values['cancelled'] && ! $record->cancelled) {
                return false; // année close : le reste à payer a déjà été reporté
            }
            if (! $record->exists) {
                $values['year'] = $this->school->year; // encaissé hors ligne avant le passage d'année : il compte sur la dette reportée
            }
            if ($record->exists) { // seule l'annulation peut changer, et elle est définitive
                $values = $values['cancelled'] && ! $record->cancelled ? ['cancelled' => true, 'cancel_reason' => $values['cancel_reason']] : [];
            } else {
                $values += ['author_uid' => $this->me->uid, 'author_name' => $this->me->name];
            }
            if ($values['cancelled'] ?? false) {
                $values['cancelled_by'] = $this->me->name;
            }
        }

        $known = $record->exists && ! $record->deleted;
        $kind = $table === 'absences' && $known ? $record->kind : null;
        $mark = $table === 'grades' && $known ? [$record->value, $record->absent] : [null, false];

        $record->fill($values);
        if ($table === 'grades' && $mark !== [null, false] && ! $deleted && $mark != [$record->value, $record->absent]) {
            $record->history = array_slice([...(array) $record->history, ['value' => $mark[0], 'absent' => $mark[1], 'by' => $this->me->name, 'at' => $updatedAt]], -10);
        }
        $record->deleted = $deleted;
        $record->client_updated_at = $updatedAt;
        $record->rev = ++$this->school->rev;
        $record->save();

        if ($table === 'absences') {
            $new = $deleted ? null : $record->kind;
            app(AlertService::class)->absenceChanged($record, $kind, $new);
            if ($kind !== $new) {
                $this->rolls[$record->class_uid.'.'.$record->day.'.'.$record->slot] = [$record->class_uid, $record->day, $record->slot];
            }
        }
        if ($table === 'grades' && $mark != ($deleted ? [null, false] : [$record->value, $record->absent])) {
            $this->graded[$record->eval_uid][] = $record->student_uid;
        }
        if ($table === 'evaluations' && $deleted && $known) {
            app(AlertService::class)->forget($this->school->id, 'note.'.$uid);
        }
        if ($table === 'notices' && $deleted) {
            app(AlertService::class)->forget($this->school->id, 'message.'.$uid);
        } elseif ($table === 'notices' && ! $known) {
            app(AlertService::class)->noticePosted($this->school, $this->me, $record);
        }
        if ($table === 'payments' && $values !== []) {
            app(AlertService::class)->paid($this->school, $this->me, $record);
        }
        if ($table === 'students' && $deleted) {
            $this->erase($record);
        } elseif ($table === 'students' && $record->parent_key !== $family) {
            app(SiblingService::class)->moved($record, $family, $this->school);
        }
        if ($images !== []) {
            app(ImageService::class)->prune($this->school->id, $deleted ? $images : array_diff($images, (array) $record->images));
        }

        return true;
    }

    /** Notes et appels arrivent ligne par ligne : on prévient une seule fois, quand tout le lot est enregistré. */
    private function announce(): void
    {
        $alerts = app(AlertService::class);
        foreach ($this->graded as $evaluation => $students) {
            $alerts->graded($this->school, $this->me, (string) $evaluation, $students);
        }
        foreach ($this->rolls as [$class, $day, $slot]) {
            $alerts->rollCalled($this->school, $this->me, $class, $day, $slot);
        }
        $this->graded = $this->rolls = [];
    }

    /** Élève retiré : ses proches perdent l'accès et ses données personnelles sont effacées, ici puis sur les téléphones. */
    private function erase(Student $student): void
    {
        app(SiblingService::class)->keepOthers($student);
        $student->links()->delete();
        Alert::query()->where('student_id', $student->id)->delete();
        DB::table('photos_eleves')->where('student_id', $student->id)->delete();
        $student->forceFill([
            'last_name' => 'Élève retiré', 'first_name' => null, 'matricule' => null, 'sex' => null, 'birth_date' => null, 'birth_place' => null,
            'parent_name' => null, 'parent_phone' => null, 'parent_email' => null, 'parent_key' => null, 'parent_code' => null, 'student_code' => null, 'parents' => 0, 'has_account' => false, 'photo_hash' => null, 'class_history' => null,
        ])->save();

        // Les paiements restent dans les comptes de l'école, sans la référence de la famille.
        foreach (Payment::query()->where('school_id', $this->school->id)->where('student_uid', $student->uid)->whereNotNull('reference')->get() as $row) {
            $row->forceFill(['reference' => null, 'rev' => ++$this->school->rev])->save();
        }

        foreach (Fee::query()->where('school_id', $this->school->id)->where('student_uid', $student->uid)->where('deleted', false)->get() as $row) {
            $row->forceFill(['deleted' => true, 'rev' => ++$this->school->rev])->save();
        }

        $blank = [
            Grade::class => ['value' => null, 'history' => null], Absence::class => ['reason' => null, 'parent_reason' => null],
            Remark::class => ['text' => ''], Report::class => ['data' => []],
        ];
        foreach ($blank as $model => $empty) {
            foreach ($model::query()->where('school_id', $this->school->id)->where('student_uid', $student->uid)->get() as $row) {
                $row->forceFill($empty + ['deleted' => true, 'rev' => ++$this->school->rev])->save();
            }
        }
    }

    private function allowed(string $table, string $uid, array $v, ?SchoolRecord $record, array $refs, bool $deleted): bool
    {
        if ($table === 'reports') {
            return false; // calculés et publiés par le serveur
        }

        // Identifiants calculés : deux téléphones qui notent le même élève écrivent la même ligne.
        $student = isset($v['student_uid']) ? $refs['students']->get($v['student_uid']) : null;
        if ($table === 'grades') {
            $eval = $refs['evaluations']->get($v['eval_uid']);
            if (! $student || ! $eval || $uid !== $v['eval_uid'].'.'.$v['student_uid'] || ($v['value'] !== null && $v['value'] > $eval->max)) {
                return false;
            }
        }
        if ($table === 'absences' && (! $student || $uid !== $v['day'].'.'.$v['slot'].'.'.$v['student_uid'])) {
            return false;
        }
        if ($table === 'remarks' && (! $student || $uid !== $v['term'].'.'.($v['course_uid'] ?? '_').'.'.$v['student_uid'])) {
            return false;
        }

        if ($table === 'programs' && $uid !== $v['course_uid'].'.'.$v['year']) {
            return false;
        }

        if ($table === 'payments' && ! $student) {
            return false;
        }

        if ($this->scope === null) {
            return true;
        }

        $course = fn (?string $c) => $c !== null && in_array($c, $this->scope['courses'], true);
        $class = fn (?string $c) => $c !== null && in_array($c, $this->scope['classes'], true);

        return match ($table) {
            'students' => $record && ! $record->deleted && $record->self_signup && $class($record->class_uid) && (! $deleted || ! $this->hasGrades($record)),
            'programs' => $course($v['course_uid']),
            'evaluations' => $course($v['course_uid']) && (! $record || $course($record->course_uid)),
            'grades' => $course($refs['evaluations']->get($v['eval_uid'])->course_uid) && $class($student->class_uid),
            'absences' => $class($v['class_uid']) && $class($student->class_uid) && $student->class_uid === $v['class_uid'],
            'remarks' => $course($v['course_uid']) && $class($student->class_uid),
            'notices' => $v['audience'] === 'class' && $class($v['class_uid']) && (! $record || $record->author_uid === $this->me->uid),
            default => false,
        };
    }

    /** Un enseignant retire une fausse inscription, jamais un élève déjà noté. */
    private function hasGrades(SchoolRecord $student): bool
    {
        return Grade::query()->where('school_id', $this->school->id)->where('student_uid', $student->uid)->where('deleted', false)->exists();
    }

    /** Nettoie une ligne venue du téléphone. Null si elle est inutilisable. */
    private function values(string $table, array $r): ?array
    {
        $text = fn (string $k, int $max) => self::text($r[$k] ?? null, $max);
        $ref = fn (string $k) => self::uid($r[$k] ?? null);
        $date = fn (string $k) => self::date($r[$k] ?? null);
        $num = fn (string $k, float $min, float $max, float $default) => is_numeric($r[$k] ?? null) ? min($max, max($min, (float) $r[$k])) : $default;
        $time = fn (string $k) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($r[$k] ?? '')) ? $r[$k] : null;
        $term = min($this->school->terms, max(1, (int) ($r['term'] ?? 1)));

        $amount = is_numeric($r['amount'] ?? null) && $r['amount'] >= 1 && $r['amount'] <= 100_000_000 ? (int) $r['amount'] : null;
        $year = preg_match('/^\d{4}-\d{4}$/', (string) ($r['year'] ?? '')) ? $r['year'] : $this->school->year;

        $v = match ($table) {
            'classes' => ['name' => $text('name', 40), 'level' => $text('level', 40), 'position' => (int) $num('position', 0, 9999, 0)],
            'subjects' => ['name' => $text('name', 60), 'position' => (int) $num('position', 0, 9999, 0)],
            'staff' => ['name' => $text('name', 60), 'phone' => $text('phone', 30), 'email' => CodeDeliveryService::email($r['email'] ?? null), 'role' => ($r['role'] ?? '') === 'direction' ? 'direction' : (($r['role'] ?? '') === 'censeur' ? 'censeur' : 'teacher'),
                'subject_uids' => array_slice(array_values(array_unique(array_filter(array_map(fn ($m) => self::uid($m), (array) ($r['subject_uids'] ?? []))))), 0, self::MAX_SUBJECTS)],
            'courses' => ['class_uid' => $ref('class_uid'), 'subject_uid' => $ref('subject_uid'), 'staff_uid' => $ref('staff_uid'), 'coef' => $num('coef', 0.5, 20, 1)],
            'students' => [
                'class_uid' => $ref('class_uid'), 'matricule' => $text('matricule', 30), 'last_name' => $text('last_name', 60), 'first_name' => $text('first_name', 60),
                'sex' => in_array($r['sex'] ?? null, ['M', 'F'], true) ? $r['sex'] : null, 'birth_date' => $date('birth_date'), 'birth_place' => $text('birth_place', 60),
                'parent_name' => $text('parent_name', 60), 'parent_phone' => $text('parent_phone', 30), 'parent_email' => CodeDeliveryService::email($r['parent_email'] ?? null),
            ],
            'lessons' => ['course_uid' => $ref('course_uid'), 'weekday' => in_array($r['weekday'] ?? null, [1, 2, 3, 4, 5, 6]) ? (int) $r['weekday'] : null, 'starts_at' => $time('starts_at'), 'ends_at' => $time('ends_at'), 'room' => $text('room', 30)],
            'programs' => ['course_uid' => $ref('course_uid'), 'year' => $year, 'chapters' => $this->chapters($r['chapters'] ?? [])],
            'evaluations' => ['course_uid' => $ref('course_uid'), 'year' => $year, 'term' => $term, 'title' => $text('title', 60) ?? 'Devoir', 'held_on' => $date('held_on') ?? now()->format('Y-m-d'), 'max' => $num('max', 1, 100, 20), 'weight' => $num('weight', 0.5, 10, 1)],
            'grades' => [
                'eval_uid' => $ref('eval_uid'), 'student_uid' => $ref('student_uid'), 'absent' => (bool) ($r['absent'] ?? false),
                'value' => ! ($r['absent'] ?? false) && is_numeric($r['value'] ?? null) ? round(max(0, (float) $r['value']), 2) : null,
            ],
            'absences' => [
                'student_uid' => $ref('student_uid'), 'class_uid' => $ref('class_uid'), 'day' => $date('day'),
                'slot' => preg_match('/^(M|A|0[6-9]|1[0-9])$/', (string) ($r['slot'] ?? '')) ? $r['slot'] : null,
                'kind' => ($r['kind'] ?? '') === 'retard' ? 'retard' : 'absence', 'justified' => (bool) ($r['justified'] ?? false), 'reason' => $text('reason', 200),
            ],
            'remarks' => ['student_uid' => $ref('student_uid'), 'course_uid' => $ref('course_uid'), 'term' => $term, 'text' => $text('text', 200) ?? ''],
            'notices' => [
                'kind' => ($r['kind'] ?? '') === 'devoir' ? 'devoir' : 'info',
                'audience' => in_array($r['audience'] ?? null, ['all', 'families', 'staff', 'class'], true) ? $r['audience'] : 'all',
                'class_uid' => $ref('class_uid'), 'title' => $text('title', 80), 'body' => $text('body', 2000), 'due_on' => $date('due_on'),
                'sent_at' => (int) $num('sent_at', 0, now()->getTimestampMs(), now()->getTimestampMs()),
                'images' => array_slice(array_values(array_unique(array_filter((array) ($r['images'] ?? []), fn ($h) => is_string($h) && preg_match('/^[0-9a-f]{40}$/', $h)))), 0, self::MAX_IMAGES),
            ],
            'fees' => ['name' => $text('name', 60), 'class_uid' => $ref('class_uid'), 'student_uid' => $ref('student_uid'), 'year' => $year, 'amount' => $amount, 'due_on' => $date('due_on')],
            'payments' => [
                'student_uid' => $ref('student_uid'), 'year' => $year, 'amount' => $amount, 'paid_on' => $date('paid_on'),
                'method' => in_array($r['method'] ?? null, Payment::METHODS, true) ? $r['method'] : null,
                'number' => self::uid($r['number'] ?? null, 20), 'reference' => $text('reference', 60),
                'cancelled' => (bool) ($r['cancelled'] ?? false), 'cancel_reason' => $text('cancel_reason', 200),
            ],
            default => [],
        };

        $required = [
            'classes' => ['name'], 'subjects' => ['name'], 'staff' => ['name'], 'courses' => ['class_uid', 'subject_uid'], 'students' => ['last_name'],
            'lessons' => ['course_uid', 'weekday', 'starts_at', 'ends_at'], 'programs' => ['course_uid'], 'evaluations' => ['course_uid'], 'grades' => ['eval_uid', 'student_uid'], 'absences' => ['student_uid', 'class_uid', 'day', 'slot'],
            'remarks' => ['student_uid'], 'notices' => ['title'],
            'fees' => ['name', 'amount'], 'payments' => ['student_uid', 'amount', 'paid_on', 'method', 'number'],
        ][$table] ?? [];
        foreach ($required as $key) {
            if ($v[$key] === null) {
                return null;
            }
        }
        if ($table === 'lessons' && $v['ends_at'] <= $v['starts_at']) {
            return null;
        }

        return $v;
    }

    /** @return array<array{title: string, term: int, done: bool}> */
    private function chapters(mixed $rows): array
    {
        $out = [];
        foreach (array_slice(array_filter((array) $rows, 'is_array'), 0, self::MAX_CHAPTERS) as $row) {
            $title = self::text($row['title'] ?? null, 160);
            if ($title !== null) {
                $out[] = ['title' => $title, 'term' => min($this->school->terms, max(1, (int) ($row['term'] ?? 1))), 'done' => (bool) ($row['done'] ?? false)];
            }
        }

        return $out;
    }

    private static function uid(mixed $uid, int $max = 40): ?string
    {
        return is_string($uid) && preg_match('/^[A-Za-z0-9_.-]{1,'.$max.'}$/', $uid) ? $uid : null;
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = is_scalar($value) ? Str::limit(trim((string) $value), $max, '') : '';

        return $value !== '' ? $value : null;
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
