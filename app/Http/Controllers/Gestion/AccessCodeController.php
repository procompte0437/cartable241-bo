<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Services\AccountService;
use App\Services\BrevoService;
use App\Services\CodeDeliveryService;
use App\Services\TeacherService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Codes d'accès d'un établissement : personnel avec ses matières et ses classes, élèves et parents classe par classe. */
class AccessCodeController extends Controller
{
    public function index(Request $request, School $school, CodeDeliveryService $deliveries, BrevoService $brevo): View
    {
        $this->ensureOwned($school);
        $classes = $school->classes()->orderBy('position')->orderBy('name')->get(['uid', 'name']);
        $staff = $school->staff()->orderBy('name')->get();
        $chosen = $request->query('classe');
        $shown = $chosen === 'toutes' ? $classes : $classes->where('uid', $chosen)->values();

        return view('gestion.codes', [
            'school' => $school, 'classes' => $classes, 'staff' => $staff, 'chosen' => $chosen, 'shown' => $shown,
            'subjects' => $this->subjects($school),
            'courses' => Course::query()->where('school_id', $school->id)->where('deleted', false)->get(['class_uid', 'subject_uid', 'staff_uid']),
            'edited' => $staff->where('role', 'teacher')->firstWhere('uid', $request->query('enseignant')),
            'students' => $shown->isEmpty() ? collect() : $this->students($school)->groupBy('class_uid'),
            'missing' => $this->missing($school),
            'people' => $deliveries->people($school),
            'canSend' => $brevo->ready(),
        ]);
    }

    /** Tous les codes de l'établissement en une fois. Les codes déjà remis restent les mêmes. */
    public function generate(School $school, AccountService $accounts): RedirectResponse
    {
        $this->ensureOwned($school);
        $accounts->fillCodes($school);

        return redirect()->to(route('gestion.ecole.codes', [$school, 'classe' => 'toutes']).'#familles')
            ->with('ok', 'Tous les codes de l\'établissement sont prêts.');
    }

    public function store(Request $request, School $school, TeacherService $teachers): RedirectResponse
    {
        $this->ensureOwned($school);
        $data = $request->validate([
            'uid' => ['nullable', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:60'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:120'],
            'subjects' => ['required', 'array'],
            'subjects.*' => ['string', Rule::in($this->subjects($school)->pluck('uid'))],
            'classes' => ['nullable', 'array'],
            'classes.*' => ['array'],
            'classes.*.*' => ['string', Rule::in($school->classes()->pluck('uid'))],
        ], ['name.required' => 'Écrivez le nom de l\'enseignant.', 'email.email' => 'Cette adresse e-mail est incorrecte.', 'subjects.required' => 'Choisissez au moins une matière.']);

        $plan = [];
        foreach ($data['subjects'] as $subject) {
            $plan[$subject] = array_values(array_unique($data['classes'][$subject] ?? []));
            if ($plan[$subject] === []) {
                throw ValidationException::withMessages(['classes' => 'Choisissez au moins une classe pour chaque matière.']);
            }
        }
        $teacher = $teachers->save($school, $data['uid'] ?? null, ['name' => $data['name'], 'phone' => $data['phone'] ?? null, 'email' => CodeDeliveryService::email($data['email'] ?? null)], $plan);

        return redirect()->route('gestion.ecole.codes', $school)
            ->with('ok', 'Code de '.$teacher->name.' : '.$teacher->invite_code);
    }

    public function renew(School $school, string $uid, TeacherService $teachers): RedirectResponse
    {
        $this->ensureOwned($school);
        $staff = $teachers->renewCode($school, $uid);

        return redirect()->route('gestion.ecole.codes', $school)->with('ok', 'Nouveau code de '.$staff->name.' : '.$staff->invite_code);
    }

    /** @return Collection<int, Subject> */
    private function subjects(School $school): Collection
    {
        return Subject::query()->where('school_id', $school->id)->where('deleted', false)->orderBy('position')->orderBy('name')->get(['uid', 'name']);
    }

    /**
     * Élèves avec leur code et celui de leur parent. Frères et sœurs reçoivent le même code parent : il les ouvre tous.
     *
     * @return Collection<int, Student>
     */
    private function students(School $school): Collection
    {
        $students = $school->students()->orderBy('last_name')->orderBy('first_name')->get();
        $first = $students->whereNotNull('parent_key')->unique('parent_key')->keyBy('parent_key');

        return $students->each(fn (Student $s) => $s->setAttribute('family_code', ($first[$s->parent_key] ?? $s)->parent_code));
    }

    /** Personnes qui n'ont pas encore de code. */
    private function missing(School $school): int
    {
        return $school->staff()->whereNull('invite_code')->count()
            + $school->students()->where(fn ($q) => $q->whereNull('parent_code')->orWhereNull('student_code'))->count();
    }

    /** Une école du répertoire n'a encore ni enseignants ni élèves. */
    private function ensureOwned(School $school): void
    {
        abort_if($school->inDirectory(), 404);
    }
}
