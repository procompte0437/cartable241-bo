<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\SchoolClass;
use App\Services\StatisticsService;
use App\Support\Xlsx;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Statistiques et rapports : par établissement, par classe et par période, à l'écran, en Excel ou à imprimer (PDF). */
class StatisticsController extends Controller
{
    public const EXPORTS = [
        'statistiques' => ['Statistiques', 'Le tableau de cette page.'],
        'absences' => ['Absences et retards', 'Le total de chaque élève et le détail par date.'],
        'notes' => ['Relevés de notes', 'Les moyennes par matière. Avec une classe choisie, toutes les notes.'],
        'bulletins' => ['Bulletins', 'PDF : un bulletin par page. Excel : moyennes, rangs et mentions.'],
        'eleves' => ['Listes des élèves', 'Classe, matricule, sexe et naissance.'],
    ];

    public function __construct(private StatisticsService $statistics) {}

    public function index(Request $request): View
    {
        [$school, $class, $term, $schools] = $this->choice($request);
        $result = match (true) {
            $school === null => ['sheet' => $this->statistics->schools($schools, $term)],
            $class === null => $this->statistics->classes($school, $term),
            default => $this->statistics->students($school, $class, $term),
        };

        return view('gestion.statistiques', [
            'schools' => $schools, 'school' => $school, 'class' => $class, 'term' => $term, 'sheet' => $result['sheet'], 'summary' => $result['summary'] ?? null,
            'classes' => $school ? $school->classes()->orderBy('position')->orderBy('name')->get(['uid', 'name']) : collect(),
            'targets' => $school === null ? $schools->pluck('id')->all() : ($result['uids'] ?? []),
            'query' => array_filter(['ecole' => $school?->id, 'classe' => $class?->uid, 'periode' => $term]),
            'exports' => $school ? self::EXPORTS : array_slice(self::EXPORTS, 0, 1),
        ]);
    }

    public function export(Request $request, string $type, string $format): Response|View
    {
        [$school, $class, $term, $schools] = $this->choice($request);
        abort_if($school === null && $type !== 'statistiques', 404);
        $cards = $type === 'bulletins' && $format === 'pdf' ? $this->statistics->reportCards($school, $class, $term) : null;
        $sheets = $cards !== null ? [] : match ($type) {
            'statistiques' => [$school === null ? $this->statistics->schools($schools, $term) : ($class ? $this->statistics->students($school, $class, $term) : $this->statistics->classes($school, $term))['sheet']],
            'absences' => $this->statistics->absenceSheets($school, $class, $term),
            'notes' => $this->statistics->gradeSheets($school, $class, $term),
            'bulletins' => $this->statistics->reportSheets($school, $class, $term),
            'eleves' => $this->statistics->studentSheets($school, $class),
        };
        $name = Str::slug(implode(' ', array_filter([self::EXPORTS[$type][0], $school->name ?? 'tous les etablissements', $class?->name, $term ? 'periode '.$term : ($school->year ?? '')])));
        if ($format === 'pdf') {
            return view('gestion.rapport', ['name' => $name, 'sheets' => $sheets, 'cards' => $cards, 'school' => $school, 'back' => route('gestion.statistiques', $request->only(['ecole', 'classe', 'periode']))]);
        }
        $sheets = $sheets ?: [['name' => 'Vide', 'title' => 'Aucune donnée pour ce choix.', 'head' => [], 'rows' => []]];

        return response(Xlsx::build($sheets), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="'.$name.'.xlsx"', 'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array{?School, ?SchoolClass, ?int, Collection<int, School>} */
    private function choice(Request $request): array
    {
        $schools = School::query()->orderBy('name')->get()->reject(fn (School $s) => $s->inDirectory())->values();
        $school = $request->filled('ecole') ? $schools->firstWhere('id', (int) $request->query('ecole')) : null;
        abort_if($request->filled('ecole') && $school === null, 404);
        $class = $school?->classes()->where('uid', (string) $request->query('classe'))->first();
        $term = $request->integer('periode');

        return [$school, $class, $term >= 1 && $term <= ($school->terms ?? 3) ? $term : null, $schools];
    }
}
