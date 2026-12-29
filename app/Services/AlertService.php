<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Course;
use App\Models\Evaluation;
use App\Models\Grade;
use App\Models\Notice;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentLink;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Prévient chacun de ce qui le concerne : la famille pour ses enfants, l'enseignant pour ses classes,
 * le censeur et la direction pour leur école. L'auteur d'une action n'est jamais prévenu de la sienne.
 * Le téléphone relève ces alertes en arrière-plan ; l'application les garde dans « Notifications ».
 */
class AlertService
{
    /** Un appel envoyé très en retard n'alarme plus personne : il reste visible dans l'application. */
    private const MAX_AGE_DAYS = 7;

    private const KEEP_DAYS = 30;

    private const LIST = 50;

    // ---------------------------------------------------------------- ce qui se passe à l'école

    /** $before et $after : 'absence', 'retard', ou null si l'élève est présent. */
    public function absenceChanged(Absence $absence, ?string $before, ?string $after): void
    {
        if ($before === $after || $this->tooOld($absence->day)) {
            return;
        }
        $student = Student::query()->with('school')->where('school_id', $absence->school_id)->where('uid', $absence->student_uid)->first();
        if (! $student) {
            return;
        }
        $class = $this->className($absence->school_id, $student->class_uid);

        foreach (StudentLink::query()->where('student_id', $student->id)->pluck('account_id') as $account) {
            $mine = Alert::query()->where('account_id', $account)->where('student_id', $student->id)->where('topic', $absence->uid);
            // Erreur d'appel corrigée avant que la famille l'apprenne : rien à annoncer.
            (clone $mine)->whereNull('sent_at')->delete();
            $told = $mine->latest('id')->value('kind'); // ce que la famille croit aujourd'hui
            if ($told === $after) {
                continue;
            }
            $what = ['absence' => 'Absence signalée', 'retard' => 'Retard signalé'][$after] ?? 'Élève présent';
            Alert::query()->create([
                'account_id' => $account, 'student_id' => $student->id, 'school_id' => $absence->school_id, 'topic' => $absence->uid, 'kind' => $after,
                'title' => $told === null ? $what : 'Correction : '.mb_strtolower($what),
                'body' => $this->who($student, $class).' : '.$this->moment($absence->day, $absence->slot).'. '.$student->school->name,
            ]);
        }
    }

    /** Appel d'une classe : un seul résumé pour la direction, remplacé tant que l'appel continue. */
    public function rollCalled(School $school, Staff $by, string $class, string $day, string $slot): void
    {
        if ($this->tooOld($day)) {
            return;
        }
        $topic = "appel.$class.$day.$slot";
        $counts = Absence::query()->where('school_id', $school->id)->where('class_uid', $class)->where('day', $day)->where('slot', $slot)->where('deleted', false)->pluck('kind')->countBy();
        $parts = array_filter([$this->count($counts['absence'] ?? 0, 'absent'), $this->count($counts['retard'] ?? 0, 'retard')]);
        if ($parts === [] && ! Alert::query()->where('school_id', $school->id)->where('topic', $topic)->whereNotNull('sent_at')->exists()) {
            $this->forget($school->id, $topic);

            return;
        }
        $this->tellStaff($school, $this->direction($school), $by, $topic, 'appel', 'Appel en '.$this->className($school->id, $class),
            $by->name.' : '.($parts === [] ? 'aucun absent' : implode(', ', $parts)).'. '.Str::ucfirst($this->moment($day, $slot)).'.', $class);
    }

    /**
     * Notes d'une évaluation : chaque famille reçoit celle de son enfant, la direction un résumé.
     *
     * @param  string[]  $students  élèves dont la note vient de changer
     */
    public function graded(School $school, Staff $by, string $evaluation, array $students): void
    {
        $topic = 'note.'.$evaluation;
        $eval = Evaluation::query()->where('school_id', $school->id)->where('uid', $evaluation)->where('deleted', false)->first();
        $course = $eval ? Course::query()->where('school_id', $school->id)->where('uid', $eval->course_uid)->where('deleted', false)->first() : null;
        if (! $course) {
            $this->forget($school->id, $topic);

            return;
        }
        if ($eval->year !== $school->year) {
            return;
        }
        $subject = Subject::query()->where('school_id', $school->id)->where('uid', $course->subject_uid)->value('name');
        $class = $this->className($school->id, $course->class_uid);
        $given = Grade::query()->where('school_id', $school->id)->where('eval_uid', $evaluation)->where('deleted', false)
            ->where(fn ($q) => $q->whereNotNull('value')->orWhere('absent', true))->get()->keyBy('student_uid');
        $links = $this->links($school, fn (Builder $q) => $q->whereIn('uid', $students));
        $old = Alert::query()->where('school_id', $school->id)->where('topic', $topic)->whereNotNull('student_id')->whereNotNull('sent_at')->get()->keyBy(fn (Alert $a) => $a->account_id.'.'.$a->student_id);
        Alert::query()->where('school_id', $school->id)->where('topic', $topic)->whereIn('student_id', $links->pluck('student_id'))->delete();

        $this->insert($links->filter(fn (StudentLink $l) => $given->has($l->student->uid))->map(function (StudentLink $l) use ($given, $eval, $subject, $class, $school, $old, $topic) {
            $grade = $given[$l->student->uid];

            return [
                'account_id' => $l->account_id, 'student_id' => $l->student_id, 'school_id' => $school->id, 'topic' => $topic, 'kind' => 'note',
                'title' => ($old->has($l->account_id.'.'.$l->student_id) ? 'Note modifiée' : 'Nouvelle note').' : '.$subject,
                'body' => $this->who($l->student, $class).' : '.$eval->title.', '.($grade->absent ? 'absent au devoir' : $this->number($grade->value).'/'.$this->number($eval->max)).'. '.$school->name,
            ];
        }));

        if ($given->isEmpty()) {
            $this->forget($school->id, $topic);
        } else {
            $this->tellStaff($school, $this->direction($school), $by, $topic, 'note', 'Notes en '.$class.' : '.$subject,
                $by->name.' : '.$eval->title.', '.$this->count($given->count(), 'élève').' avec une note.', $course->class_uid);
        }
    }

    /** Devoir ou message qui vient d'être envoyé. */
    public function noticePosted(School $school, Staff $by, Notice $notice): void
    {
        $topic = 'message.'.$notice->uid;
        $this->forget($school->id, $topic);
        $class = $notice->audience === 'class' ? $this->className($school->id, $notice->class_uid) : null;
        $title = ($notice->kind === 'devoir' ? 'Devoir' : 'Message de l\'école').($class ? ' : '.$class : '');
        $due = $notice->due_on ? ' Pour le '.Carbon::parse($notice->due_on)->locale('fr')->isoFormat('dddd D MMMM').'.' : '';
        $body = rtrim($notice->title, '.').'.'.($notice->body ? ' '.Str::limit($notice->body, 120) : '').$due.' '.$school->name;
        $told = collect([$by->account_id]);

        if ($notice->audience !== 'staff') {
            // Un seul avis par compte, même avec plusieurs enfants concernés.
            $links = $this->links($school, fn (Builder $q) => $q->when($notice->audience === 'class', fn ($w) => $w->where('class_uid', $notice->class_uid)))
                ->reject(fn (StudentLink $l) => $l->account_id === $by->account_id)->unique('account_id');
            $this->insert($links->map(fn (StudentLink $l) => ['account_id' => $l->account_id, 'student_id' => $l->student_id, 'school_id' => $school->id, 'topic' => $topic, 'kind' => $notice->kind === 'devoir' ? 'devoir' : 'message', 'title' => $title, 'body' => $body]));
            $told = $told->merge($links->pluck('account_id'));
        }
        if ($notice->audience !== 'families') {
            $staff = $notice->audience === 'class' ? $this->teachersOf($school, $notice->class_uid) : $this->staff($school);
            $this->tellStaff($school, $staff->diff($told), $by, $topic, $notice->kind === 'devoir' ? 'devoir' : 'message', $title, $body, $notice->class_uid);
        }
    }

    /** Un paiement ne regarde que les parents. */
    public function paid(School $school, Staff $by, Payment $payment): void
    {
        $topic = 'paiement.'.$payment->uid;
        $links = $this->links($school, fn (Builder $q) => $q->where('uid', $payment->student_uid))->where('relation', 'parent')->where('account_id', '!=', $by->account_id);
        $this->forget($school->id, $topic);
        $this->insert($links->map(fn (StudentLink $l) => [
            'account_id' => $l->account_id, 'student_id' => $l->student_id, 'school_id' => $school->id, 'topic' => $topic, 'kind' => 'paiement',
            'title' => $payment->cancelled ? 'Paiement annulé' : 'Paiement reçu',
            'body' => $l->student->fullName().' : '.number_format($payment->amount, 0, ',', ' ').' F, reçu n° '.$payment->number.'. '.$school->name,
        ]));
    }

    /** @param string[] $students */
    public function reportsPublished(School $school, string $class, int $term, array $students): void
    {
        $topic = "bulletin.{$school->year}.$term";
        $links = $this->links($school, fn (Builder $q) => $q->whereIn('uid', $students));
        Alert::query()->where('school_id', $school->id)->where('topic', $topic)->whereIn('student_id', $links->pluck('student_id'))->delete();
        $name = $this->className($school->id, $class);
        $this->insert($links->map(fn (StudentLink $l) => [
            'account_id' => $l->account_id, 'student_id' => $l->student_id, 'school_id' => $school->id, 'topic' => $topic, 'kind' => 'bulletin',
            'title' => 'Bulletin disponible',
            'body' => $this->who($l->student, $name).' : '.($term === 1 ? '1er' : $term.'e').' '.($school->terms === 2 ? 'semestre' : 'trimestre').'. '.$school->name,
        ]));
    }

    /** @param string[] $students */
    public function reportsWithdrawn(School $school, int $term, array $students): void
    {
        Alert::query()->where('school_id', $school->id)->where('topic', "bulletin.{$school->year}.$term")
            ->whereIn('student_id', Student::query()->select('id')->where('school_id', $school->id)->whereIn('uid', $students))->delete();
    }

    /** Toute une classe peut s'inscrire en une heure : un seul avis par classe et par jour, mis à jour. */
    public function signedUp(School $school, Student $student): void
    {
        $names = $school->students()->where('class_uid', $student->class_uid)->where('self_signup', true)->where('created_at', '>=', now()->startOfDay())
            ->where('id', '!=', $student->id)->latest('id')->get()->prepend($student)->map(fn (Student $s) => $s->fullName());
        $class = $this->className($school->id, $student->class_uid);
        $staff = $this->staff($school, ['direction', 'censeur'])->merge($this->teachersOf($school, $student->class_uid))->unique();
        $more = $names->count() - 4;
        $this->tellStaff($school, $staff, null, 'inscrit.'.$student->class_uid.'.'.now()->format('Y-m-d'), 'inscrit',
            ($names->count() > 1 ? $names->count().' inscriptions' : 'Nouvelle inscription').' en '.$class,
            $names->take(4)->join(', ').($more > 0 ? ' et '.$this->count($more, 'autre') : '').'.', $student->class_uid);
    }

    /** Le motif lui-même ne s'affiche pas sur un écran verrouillé : il peut parler de santé. */
    public function reasonGiven(School $school, Absence $absence, Student $student): void
    {
        $this->tellStaff($school, $this->direction($school), null, 'motif.'.$absence->uid, 'motif', 'Motif d\'absence à vérifier',
            $this->who($student, $this->className($school->id, $student->class_uid)).' : '.$this->moment($absence->day, $absence->slot).'.', $student->class_uid);
    }

    /** Ce qui n'existe plus n'est plus annoncé. */
    public function forget(int $school, string $topic): void
    {
        Alert::query()->where('school_id', $school)->where('topic', $topic)->delete();
    }

    // ---------------------------------------------------------------- lecture

    /** Alertes reçues depuis $after. Sans curseur (premier appel du téléphone), rien d'ancien n'est annoncé. */
    public function since(Account $account, ?int $after): array
    {
        $mine = Alert::query()->where('account_id', $account->id);
        if ($after === null) {
            return ['alerts' => [], 'last' => (int) $mine->max('id')];
        }
        $rows = $this->readable($account)->where('id', '>', $after)->where('created_at', '>=', now()->subDays(self::MAX_AGE_DAYS))->orderBy('id')->limit(40)->get();
        $this->markSent($rows);

        return [
            'alerts' => $rows->map(fn (Alert $a) => [
                'key' => ($a->student_id ?? 'e'.$a->school_id).'.'.$a->topic, 'title' => $a->title, 'body' => $a->body,
                'channel' => in_array($a->kind, ['absence', 'retard', null], true) ? 'absences' : 'ecole',
            ])->all(),
            'last' => $rows->last()->id ?? $after,
        ];
    }

    /** Liste montrée dans l'application, la plus récente d'abord ; une correction remplace l'avis précédent. */
    public function recent(Account $account): array
    {
        Alert::query()->where('account_id', $account->id)->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        $rows = $this->readable($account)->latest('id')->limit(self::LIST)->get();
        $this->markSent($rows);

        return $rows->unique(fn (Alert $a) => $a->student_id.'.'.$a->school_id.'.'.$a->topic)->map(fn (Alert $a) => [
            'id' => $a->id, 'kind' => $a->kind ?? 'present', 'title' => $a->title, 'body' => $a->body, 'at' => $a->created_at->getTimestampMs(),
            'space' => $a->student_id ? 'family' : 's'.$a->school_id, 'student' => $a->student_id, 'class' => $a->target,
        ])->values()->all();
    }

    /** Un parent détaché ou un enseignant parti ne lit plus rien, même ce qui l'attendait. */
    private function readable(Account $account): Builder
    {
        return Alert::query()->where('account_id', $account->id)->where(fn ($q) => $q
            ->whereIn('student_id', $account->links()->select('student_id'))
            ->orWhere(fn ($w) => $w->whereNull('student_id')->whereIn('school_id', $account->staff()->select('school_id'))));
    }

    /** @param Collection<int, Alert> $rows */
    private function markSent(Collection $rows): void
    {
        Alert::query()->whereIn('id', $rows->whereNull('sent_at')->pluck('id'))->update(['sent_at' => now()]);
    }

    // ---------------------------------------------------------------- destinataires

    /** @return Collection<int, int> comptes de la direction */
    private function direction(School $school): Collection
    {
        return $this->staff($school, ['direction']);
    }

    /**
     * @param  string[]|null  $roles
     * @return Collection<int, int>
     */
    private function staff(School $school, ?array $roles = null): Collection
    {
        return $school->staff()->where('disabled', false)->whereNotNull('account_id')->when($roles, fn ($q) => $q->whereIn('role', $roles))->pluck('account_id');
    }

    /** @return Collection<int, int> */
    private function teachersOf(School $school, ?string $class): Collection
    {
        return $school->staff()->where('disabled', false)->whereNotNull('account_id')
            ->whereIn('uid', Course::query()->select('staff_uid')->where('school_id', $school->id)->where('class_uid', $class)->where('deleted', false)->whereNotNull('staff_uid'))->pluck('account_id');
    }

    /** @return Collection<int, StudentLink> comptes des parents et des élèves */
    private function links(School $school, callable $students): Collection
    {
        return StudentLink::query()->with('student')->whereIn('student_id', $students(Student::query()->select('id')->where('school_id', $school->id)->where('deleted', false)))->orderBy('id')->get()->toBase();
    }

    /** @param Collection<int, int> $accounts */
    private function tellStaff(School $school, Collection $accounts, ?Staff $by, string $topic, string $kind, string $title, string $body, ?string $target): void
    {
        $accounts = $accounts->reject(fn (int $id) => $id === $by?->account_id);
        Alert::query()->where('school_id', $school->id)->where('topic', $topic)->whereNull('student_id')->whereIn('account_id', $accounts)->delete();
        $this->insert($accounts->map(fn (int $id) => ['account_id' => $id, 'student_id' => null, 'school_id' => $school->id, 'topic' => $topic, 'kind' => $kind, 'title' => $title, 'body' => $body, 'target' => $target]));
    }

    /** @param Collection<int, array<string, mixed>> $rows */
    private function insert(Collection $rows): void
    {
        $now = now();
        foreach ($rows->values()->chunk(200) as $chunk) {
            Alert::query()->insert($chunk->map(fn (array $r) => ['title' => Str::limit($r['title'], 77), 'body' => Str::limit($r['body'], 297), 'created_at' => $now, 'updated_at' => $now] + $r)->values()->all());
        }
    }

    // ---------------------------------------------------------------- textes

    private function tooOld(string $day): bool
    {
        return $day < now()->subDays(self::MAX_AGE_DAYS)->format('Y-m-d');
    }

    private function className(int $school, ?string $uid): ?string
    {
        return SchoolClass::query()->where('school_id', $school)->where('uid', $uid)->value('name');
    }

    private function who(Student $student, ?string $class): string
    {
        return $student->fullName().($class ? ' ('.$class.')' : '');
    }

    private function moment(string $day, string $slot): string
    {
        return Carbon::parse($day)->locale('fr')->isoFormat('dddd D MMMM').', '.(['M' => 'matin', 'A' => 'après-midi'][$slot] ?? 'à '.(int) $slot.' h');
    }

    private function count(int $n, string $word): ?string
    {
        return $n === 0 ? null : $n.' '.$word.($n > 1 ? 's' : '');
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    }
}
