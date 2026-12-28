<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Services\StudentImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Inscrire une liste d'élèves pour une école. Le fichier est lu dans le navigateur ; la page ne montre
 * que son contenu, jamais les élèves déjà inscrits.
 */
class StudentImportController extends Controller
{
    public function form(School $school): View
    {
        $this->ensureOwned($school);

        return view('gestion.eleves', ['school' => $school, 'classes' => $school->classes()->orderBy('position')->orderBy('name')->get(['uid', 'name'])]);
    }

    public function store(Request $request, School $school, StudentImportService $import): JsonResponse
    {
        $this->ensureOwned($school);
        $data = $request->validate(['rows' => ['required', 'array', 'max:'.StudentImportService::MAX_ROWS], 'fallback' => ['nullable', 'string', 'max:40'], 'save' => ['required', 'boolean']],
            ['rows.max' => 'Pas plus de '.StudentImportService::MAX_ROWS.' élèves à la fois.']);
        $save = (bool) $data['save'];
        $result = $import->import($school, $data['rows'], $data['fallback'] ?? null, $save);
        if ($save) {
            $request->session()->flash('ok', $result['added'].' élève(s) inscrit(s), '.$result['completed'].' complété(s) dans « '.$school->name.' ».');
        }

        return response()->json($result);
    }

    /** Une école du répertoire peut encore être prise par n'importe qui : on n'y met pas de données d'élèves. */
    private function ensureOwned(School $school): void
    {
        abort_if($school->owner_id === null, 404);
    }
}
