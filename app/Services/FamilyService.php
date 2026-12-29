<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\Account;
use App\Models\Course;
use App\Models\Evaluation;
use App\Models\Fee;
use App\Models\Grade;
use App\Models\Lesson;
use App\Models\Notice;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentLink;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Builder;

/**
 * Espace des parents et des élèves : uniquement ce qui concerne l'enfant rattaché,
 * jamais les notes des autres. L'ensemble est petit : il est renvoyé en entier et
 * gardé sur le téléphone pour être relu hors ligne.
 */
class FamilyService
{
    public function snapshot(Account $account): array
    {
        return $account->links()->with('student.school')->orderBy('id')->get()
            ->filter(fn (StudentLink $l) => ! $l->student->deleted && ! $l->student->school->blocked)
            ->map(fn (StudentLink $l) => $this->child($l))->values()->all();
    }

    private function child(StudentLink $link): array
    {
        $s = $link->student;
        $of = fn (string $model) => $model::query()->where('school_id', $s->school_id)->where('deleted', false);

        $courses = $of(Course::class)->where('class_uid', $s->class_uid)->get();
        $subjects = $of(Subject::class)->get()->keyBy('uid');
        $staff = $of(Staff::class)->pluck('name', 'uid');
        $grades = $of(Grade::class)->where('student_uid', $s->uid)->get()->keyBy('eval_uid');

        return [
            'id' => $s->id, 'relation' => $link->relation, 'name' => $s->fullName(), 'first_name' => $s->first_name ?: $s->last_name,
            'matricule' => $s->matricule, 'sex' => $s->sex, 'birth_date' => $s->birth_date, 'birth_place' => $s->birth_place, 'photo_hash' => $s->photo_hash,
            'class' => $of(SchoolClass::class)->where('uid', $s->class_uid)->value('name'),
            'school' => ['name' => $s->school->name, 'city' => $s->school->city, 'phone' => $s->school->phone, 'head' => $s->school->head, 'year' => $s->school->year, 'terms' => $s->school->terms],
            'history' => $s->class_history ?? [],
            'courses' => $courses->sortBy(fn ($c) => [$subjects[$c->subject_uid]?->position ?? 0, $subjects[$c->subject_uid]?->name ?? ''])
                ->map(fn ($c) => ['uid' => $c->uid, 'subject' => $subjects[$c->subject_uid]?->name ?? '—', 'teacher' => $staff[$c->staff_uid] ?? null, 'coef' => $c->coef])->values()->all(),
            'evaluations' => $of(Evaluation::class)->where('year', $s->school->year)->whereIn('course_uid', $courses->pluck('uid'))->orderByDesc('held_on')->get()
                ->filter(fn ($e) => $grades->has($e->uid))
                ->map(fn ($e) => [
                    'uid' => $e->uid, 'course_uid' => $e->course_uid, 'term' => $e->term, 'title' => $e->title, 'held_on' => $e->held_on, 'max' => $e->max, 'weight' => $e->weight,
                    'value' => $grades[$e->uid]->value, 'absent' => $grades[$e->uid]->absent,
                ])->values()->all(),
            'absences' => $of(Absence::class)->where('student_uid', $s->uid)->where('day', '>=', $s->school->yearStart())->orderByDesc('day')->orderByDesc('slot')->get()
                ->map(fn ($a) => ['id' => $a->id, 'day' => $a->day, 'slot' => $a->slot, 'kind' => $a->kind, 'justified' => $a->justified, 'reason' => $a->reason, 'parent_reason' => $a->parent_reason])->all(),
            'notices' => $this->notices($s)->orderByDesc('sent_at')->limit(60)->get()
                ->map(fn ($n) => ['uid' => $n->uid, 'kind' => $n->kind, 'title' => $n->title, 'body' => $n->body, 'due_on' => $n->due_on, 'author' => $n->author_name, 'sent_at' => $n->sent_at, 'images' => $n->images ?? []])->all(),
            'reports' => $of(Report::class)->where('student_uid', $s->uid)->orderBy('year')->orderBy('term')->get()->pluck('data')->all(),
            'lessons' => $of(Lesson::class)->whereIn('course_uid', $courses->pluck('uid'))->orderBy('weekday')->orderBy('starts_at')->get()
                ->map(fn ($l) => ['uid' => $l->uid, 'course_uid' => $l->course_uid, 'weekday' => $l->weekday, 'starts_at' => $l->starts_at, 'ends_at' => $l->ends_at, 'room' => $l->room])->all(),
            'programs' => $of(Program::class)->where('year', $s->school->year)->whereIn('course_uid', $courses->pluck('uid'))->get()
                ->map(fn ($p) => ['course_uid' => $p->course_uid, 'chapters' => $p->chapters])->all(),
            // L'argent ne regarde que les parents, pas le compte de l'élève.
            'fees' => $link->relation !== 'parent' ? null : [
                'lines' => $of(Fee::class)->where('year', $s->school->year)
                    ->where(fn ($q) => $q->where('student_uid', $s->uid)->when($s->class_uid !== null, fn ($w) => $w->orWhere(fn ($c) => $c->whereNull('student_uid')->where(fn ($k) => $k->whereNull('class_uid')->orWhere('class_uid', $s->class_uid)))))
                    ->orderBy('due_on')->orderBy('name')->get()->map(fn ($f) => ['uid' => $f->uid, 'name' => $f->name, 'amount' => $f->amount, 'due_on' => $f->due_on])->all(),
                'payments' => $of(Payment::class)->where('student_uid', $s->uid)->where('year', $s->school->year)->where('cancelled', false)->orderByDesc('paid_on')->orderByDesc('id')->get()
                    ->map(fn ($p) => ['uid' => $p->uid, 'number' => $p->number, 'amount' => $p->amount, 'paid_on' => $p->paid_on, 'method' => $p->method, 'author_name' => $p->author_name, 'year' => $p->year])->all(),
            ],
        ];
    }

    /** Messages adressés à la famille de cet élève. */
    public function notices(Student $student): Builder
    {
        return Notice::query()->where('school_id', $student->school_id)->where('deleted', false)
            ->where(fn ($q) => $q->whereIn('audience', ['all', 'families'])
                ->orWhere(fn ($w) => $w->where('audience', 'class')->where('class_uid', $student->class_uid)));
    }

    public function linked(Account $account, int $studentId): ?StudentLink
    {
        return $account->links()->with('student.school')->where('student_id', $studentId)->get()
            ->first(fn (StudentLink $l) => ! $l->student->deleted && ! $l->student->school->blocked);
    }
}
