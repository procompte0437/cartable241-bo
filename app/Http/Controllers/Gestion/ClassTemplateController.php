<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\ClassTemplate;
use App\Models\Level;
use App\Models\School;
use App\Services\ClassTemplateService;
use App\Services\StudentImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Référentiel des classes : les niveaux et, pour chacun, les classes proposées aux écoles. */
class ClassTemplateController extends Controller
{
    public function index(Request $request): View
    {
        $levels = Level::tree();

        return view('gestion.niveaux', ['levels' => $levels, 'current' => $levels->firstWhere('id', (int) $request->query('niveau')) ?? $levels->first()]);
    }

    public function storeLevel(Request $request): RedirectResponse
    {
        $data = $this->level($request, null);
        $level = Level::query()->create($data + ['position' => (int) Level::query()->where('cycle', $data['cycle'])->max('position') + 1]);

        return $this->to($level->id, 'Niveau ajouté.');
    }

    /** Ses classes suivent le nouveau nom ; celles des écoles ne changent pas. */
    public function updateLevel(Request $request, Level $level): RedirectResponse
    {
        $data = $this->level($request, $level) + $request->validate(['position' => ['required', 'integer', 'min:1', 'max:999']], ['position.*' => 'Le rang est un nombre, à partir de 1.']);
        DB::transaction(function () use ($level, $data) {
            foreach ($level->classes as $class) {
                if ($class->name === $level->name || str_starts_with($class->name, $level->name.' ')) {
                    $class->update(['name' => Str::limit($data['name'].substr($class->name, strlen($level->name)), 40, '')]);
                }
            }
            $level->update($data);
        });

        return $this->to($level->id, 'Niveau modifié.');
    }

    public function destroyLevel(Level $level): RedirectResponse
    {
        $level->delete();

        return $this->to(null, 'Niveau supprimé.');
    }

    public function store(Request $request, Level $level): RedirectResponse
    {
        $level->classes()->create($this->template($request, null));

        return $this->to($level->id, 'Classe ajoutée.');
    }

    public function update(Request $request, ClassTemplate $template): RedirectResponse
    {
        $template->update($this->template($request, $template));

        return $this->to($template->level_id, 'Classe modifiée.');
    }

    public function destroy(ClassTemplate $template): RedirectResponse
    {
        $template->delete();

        return $this->to($template->level_id, 'Classe supprimée.');
    }

    /** Ajoute à une école les classes cochées. */
    public function apply(Request $request, School $school, ClassTemplateService $templates): RedirectResponse
    {
        abort_if($school->inDirectory(), 404);
        $data = $request->validate(['classes' => ['required', 'array'], 'classes.*' => ['integer']], ['classes.required' => 'Cochez au moins une classe.']);
        $added = $templates->add($school, array_map('intval', $data['classes']));

        return redirect()->route('gestion.ecole.donnees', [$school, 'classes'])->with('ok', $added.' classe(s) ajoutée(s).');
    }

    /** @return array{name: string, cycle: string} */
    private function level(Request $request, ?Level $level): array
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:30'], 'cycle' => ['required', Rule::in(array_keys(Level::CYCLES))]], ['name.required' => 'Écrivez le nom du niveau.', 'cycle.*' => 'Choisissez collège ou lycée.']);

        return ['name' => $this->free($data['name'], Level::query()->whereKeyNot($level?->id)->pluck('name')->all()), 'cycle' => $data['cycle']];
    }

    /** @return array{name: string, automatic: bool} */
    private function template(Request $request, ?ClassTemplate $template): array
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']], ['name.required' => 'Écrivez le nom de la classe.']);

        return ['name' => $this->free($data['name'], ClassTemplate::query()->whereKeyNot($template?->id)->pluck('name')->all()), 'automatic' => $request->boolean('automatic')];
    }

    /**
     * « 6e A » et « 6ème A » sont la même classe.
     *
     * @param  list<string>  $others
     */
    private function free(string $name, array $others): string
    {
        $name = Str::squish($name);
        if (in_array(StudentImportService::classKey($name), array_map(StudentImportService::classKey(...), $others), true)) {
            throw ValidationException::withMessages(['name' => "« $name » existe déjà."]);
        }

        return $name;
    }

    private function to(?int $level, string $message): RedirectResponse
    {
        return redirect()->route('gestion.referentiels.classes', array_filter(['niveau' => $level]))->with('ok', $message);
    }
}
