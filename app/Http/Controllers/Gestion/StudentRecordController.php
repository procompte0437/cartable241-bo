<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Api\SchoolController;
use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\Student;
use App\Services\StatisticsService;
use App\Support\Xlsx;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Fiche d'un élève : informations, carte scolaire, bulletins, notes et absences. */
class StudentRecordController extends Controller
{
    public const TABS = ['fiche' => 'Informations', 'carte' => 'Carte scolaire', 'bulletins' => 'Bulletins', 'notes' => 'Notes', 'absences' => 'Absences'];

    public function __construct(private StatisticsService $statistics) {}

    public function show(Request $request, School $school, string $uid): View
    {
        $student = $this->student($school, $uid);
        $tab = array_key_exists((string) $request->query('onglet'), self::TABS) ? $request->query('onglet') : 'fiche';
        $family = $student->parent_key === null ? collect([$student]) : $school->students()->where('parent_key', $student->parent_key)->orderBy('last_name')->orderBy('first_name')->get();
        $from = $request->only(['depuis', 'periode']);

        return view('gestion.eleve', [
            'school' => $school, 'student' => $student, 'tab' => $tab, 'from' => $from, 'classes' => $school->classes()->pluck('name', 'uid'), 'family' => $family,
            'back' => match ($from['depuis'] ?? null) {
                'statistiques' => route('gestion.statistiques', array_filter(['ecole' => $school->id, 'classe' => $student->class_uid, 'periode' => $from['periode'] ?? null])),
                'codes' => route('gestion.ecole.codes', [$school, 'classe' => $student->class_uid]).'#familles',
                default => route('gestion.ecole.donnees', array_filter([$school, 'eleves', 'classe' => $student->class_uid])),
            },
            'cards' => $tab === 'bulletins' ? $this->statistics->studentCards($school, $student) : [],
            'grades' => $tab === 'notes' ? $this->statistics->studentGrades($school, $student) : null,
            'absences' => $tab === 'absences' ? $this->statistics->studentAbsences($school, $student) : null,
        ]);
    }

    public function photo(School $school, string $uid): Response
    {
        return SchoolController::photoResponse($this->student($school, $uid));
    }

    /** Un bulletin précis avec « annee » et « periode », sinon tous. */
    public function export(Request $request, School $school, string $uid, string $type, string $format): Response|View
    {
        $student = $this->student($school, $uid);
        $cards = $type !== 'bulletins' ? null : array_values(array_filter($this->statistics->studentCards($school, $student),
            fn (array $c) => (! $request->filled('annee') || $c['year'] === $request->query('annee')) && (! $request->filled('periode') || $c['term'] === $request->integer('periode'))));
        $name = Str::slug($type.' '.$student->fullName());
        if ($format === 'pdf') {
            $sheets = match ($type) {
                'bulletins' => [], 'notes' => [$this->statistics->studentGrades($school, $student)], 'absences' => [$this->statistics->studentAbsences($school, $student)['sheet']]
            };

            return view('gestion.rapport', ['name' => $name, 'sheets' => $sheets, 'cards' => $cards, 'school' => $school, 'back' => route('gestion.ecole.eleve', [$school, $uid, 'onglet' => $type])]);
        }
        $sheet = match ($type) {
            'bulletins' => ['name' => 'Bulletins', 'title' => $school->name.' · Bulletins de '.$student->fullName(), 'head' => ['Année', 'Période', 'Classe', 'Moyenne', 'Rang', 'Classés', 'Mention', 'Bulletin'],
                'rows' => array_map(fn (array $c) => [$c['year'], StatisticsService::term($school, $c['term']), $c['class'], (float) $c['avg'], $c['rank'], $c['ranked'], $c['mention'], isset($c['publishedAt']) ? 'Publié' : 'Non publié'], $cards)],
            'notes' => $this->statistics->studentGrades($school, $student),
            'absences' => $this->statistics->studentAbsences($school, $student)['sheet'],
        };

        return response(Xlsx::build([$sheet]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="'.$name.'.xlsx"', 'Cache-Control' => 'no-store',
        ]);
    }

    private function student(School $school, string $uid): Student
    {
        return $school->students()->where('uid', $uid)->firstOrFail();
    }
}
