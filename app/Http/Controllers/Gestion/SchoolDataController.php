<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\School;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Services\ClassTemplateService;
use App\Services\SchoolDataService;
use App\Support\Search;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Classes, élèves, personnel et matières d'une école : ajouter, modifier, supprimer. */
class SchoolDataController extends Controller
{
    /** Onglet => nom d'une ligne. */
    public const TABLES = ['classes' => 'classe', 'eleves' => 'élève', 'personnel' => 'personne', 'matieres' => 'matière', 'cours' => 'matière'];

    public const ROLES = ['teacher' => 'Enseignant', 'censeur' => 'Censeur', 'direction' => 'Direction'];

    public const GROUPS = ['administration' => 'Administration', 'enseignants' => 'Enseignants'];

    private const PER_PAGE = 25;

    public function __construct(private SchoolDataService $data) {}

    public function index(Request $request, School $school, string $table, ClassTemplateService $templates): View
    {
        $this->ensureOwned($school);
        $q = trim((string) $request->query('q', ''));
        $classes = $school->classes()->orderBy('position')->orderBy('name')->get();
        $chosen = $classes->firstWhere('uid', $request->query('classe'));
        $subjects = Subject::query()->where('school_id', $school->id)->where('deleted', false)->orderBy('position')->orderBy('name')->get();
        $courses = Course::query()->where('school_id', $school->id)->where('deleted', false)->get();
        $staff = $school->staff()->orderBy('name')->get();
        $group = array_key_exists((string) $request->query('groupe'), self::GROUPS) ? $request->query('groupe') : null;
        $subjectNames = $subjects->pluck('name', 'uid');

        $rows = match ($table) {
            'classes' => $classes->filter(fn ($c) => Search::matches($q, [$c->name])),
            'matieres' => $subjects->filter(fn ($m) => Search::matches($q, [$m->name])),
            'personnel' => $staff->filter(fn (Staff $t) => Search::matches($q, [$t->name, $t->roleName(), $t->email], [$t->phone]))
                ->when($group, fn (Collection $l) => $l->filter(fn (Staff $t) => $t->isTeacher() === ($group === 'enseignants')))->sortBy(fn (Staff $t) => $t->isTeacher() ? 1 : 0),
            'eleves' => $school->students()->when($chosen, fn ($w) => $w->where('class_uid', $chosen->uid))->orderBy('last_name')->orderBy('first_name')->get()
                ->filter(fn (Student $x) => Search::matches($q, [$x->last_name, $x->first_name, $x->matricule, $x->parent_name], [$x->parent_phone])),
            'cours' => $courses->when($chosen, fn (Collection $c) => $c->where('class_uid', $chosen->uid))
                ->sortBy(fn (Course $c) => sprintf('%05d %s', $classes->search(fn ($x) => $x->uid === $c->class_uid), Str::slug($subjectNames[$c->subject_uid] ?? ''))),
        };
        $page = min(max(1, (int) $request->query('page', 1)), max(1, (int) ceil($rows->count() / self::PER_PAGE)));

        return view('gestion.donnees', [
            'missing' => $table === 'classes' ? $templates->missing($school) : collect(),
            'school' => $school, 'table' => $table, 'q' => $q, 'group' => $group, 'groupSizes' => $staff->countBy(fn (Staff $t) => $t->isTeacher() ? 'enseignants' : 'administration'), 'classes' => $classes, 'chosen' => $chosen, 'subjects' => $subjects, 'courses' => $courses, 'staff' => $staff,
            'classNames' => $classes->pluck('name', 'uid'), 'subjectNames' => $subjectNames, 'staffNames' => $staff->pluck('name', 'uid'),
            'students' => $table === 'classes' ? $school->students()->toBase()->selectRaw('class_uid, count(*) as n')->groupBy('class_uid')->pluck('n', 'class_uid') : collect(),
            'rows' => new LengthAwarePaginator($rows->forPage($page, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $page, ['path' => $request->url(), 'query' => $request->query()]),
        ]);
    }

    public function store(Request $request, School $school, string $table): RedirectResponse
    {
        return $this->save($request, $school, $table, null, 'Ajout enregistré.');
    }

    public function update(Request $request, School $school, string $table, string $uid): RedirectResponse
    {
        return $this->save($request, $school, $table, $uid, 'Modification enregistrée.');
    }

    public function destroy(School $school, string $table, string $uid): RedirectResponse
    {
        $this->ensureOwned($school);

        return $this->attempt(fn () => match ($table) {
            'classes' => $this->data->destroyClass($school, $uid),
            'matieres' => $this->data->destroySubject($school, $uid),
            'cours' => $this->data->destroyCourse($school, $uid),
            'eleves' => $this->data->destroyStudent($school, $uid),
            'personnel' => $this->data->destroyStaff($school, $uid),
        }, 'Suppression faite.');
    }

    public function access(Request $request, School $school, string $uid): RedirectResponse
    {
        $this->ensureOwned($school);
        $staff = $this->data->disableStaff($school, $uid, $request->boolean('disabled'));

        return back()->with('ok', $staff->name.($staff->disabled ? ' est désactivé(e) et n\'a plus accès à l\'école.' : ' a de nouveau accès à l\'école, avec le même code.'));
    }

    private function save(Request $request, School $school, string $table, ?string $uid, string $done): RedirectResponse
    {
        $this->ensureOwned($school);
        if ($table === 'cours') {
            $request->merge(['coef' => str_replace(',', '.', (string) $request->input('coef'))]);
        }
        $data = $request->validate($this->rules($school, $table, $uid), [
            'name.required' => 'Écrivez le nom.', 'last_name.required' => 'Écrivez le nom de l\'élève.', 'class_uid.required' => 'Choisissez une classe.', 'class_uid.in' => 'Choisissez une classe de cette école.',
            'subject_uid.required' => 'Choisissez une matière.', 'coef.*' => 'Le coefficient va de 0,5 à 20.', 'email.email' => 'Cette adresse e-mail est incorrecte.', 'parent_email.email' => 'L\'adresse e-mail du parent est incorrecte.',
            'birth_date.*' => 'La date de naissance est incorrecte.', 'role.required' => 'Choisissez une fonction.',
        ]);

        return $this->attempt(fn () => match ($table) {
            'classes' => $this->data->saveClass($school, $uid, $data),
            'matieres' => $this->data->saveSubject($school, $uid, $data),
            'cours' => $this->data->saveCourse($school, $uid, $data),
            'eleves' => $this->data->saveStudent($school, $uid, $data, $request->boolean('famille')),
            'personnel' => $this->data->saveStaff($school, $uid, $data),
        }, $done);
    }

    /** @return array<string, list<mixed>> */
    private function rules(School $school, string $table, ?string $uid): array
    {
        $class = ['required', 'string', Rule::in($school->classes()->pluck('uid'))];

        return match ($table) {
            'classes' => ['name' => ['required', 'string', 'max:40']],
            'matieres' => ['name' => ['required', 'string', 'max:60']],
            'cours' => [
                'staff_uid' => ['nullable', 'string', Rule::in($school->staff()->pluck('uid'))], 'coef' => ['required', 'numeric', 'min:0.5', 'max:20'],
            ] + ($uid !== null ? [] : ['class_uid' => $class, 'subject_uid' => ['required', 'string', Rule::in(Subject::query()->where('school_id', $school->id)->where('deleted', false)->pluck('uid'))]]),
            'eleves' => [
                'last_name' => ['required', 'string', 'max:60'], 'first_name' => ['nullable', 'string', 'max:60'], 'class_uid' => $class, 'sex' => ['nullable', 'in:F,M'],
                'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'birth_place' => ['nullable', 'string', 'max:60'], 'matricule' => ['nullable', 'string', 'max:30'],
                'parent_name' => ['nullable', 'string', 'max:60'], 'parent_phone' => ['nullable', 'string', 'max:30'], 'parent_email' => ['nullable', 'email', 'max:120'],
            ],
            'personnel' => [
                'name' => ['required', 'string', 'max:60'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:120'],
            ] + ($uid === 'owner' ? [] : ['role' => ['required', Rule::in(array_keys(self::ROLES))]]),
        };
    }

    private function attempt(callable $work, string $done): RedirectResponse
    {
        try {
            $work();
        } catch (DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('ok', $done);
    }

    /** Une école pas encore ouverte n'a ni classes ni élèves. */
    private function ensureOwned(School $school): void
    {
        abort_if($school->inDirectory(), 404);
    }
}
