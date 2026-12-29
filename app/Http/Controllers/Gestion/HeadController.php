<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\Province;
use App\Models\School;
use App\Services\AccountService;
use App\Services\SchoolAdminService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/** Compte du proviseur ou directeur : créé ici, il n'a plus qu'à entrer son code dans l'application. */
class HeadController extends Controller
{
    private const MESSAGES = ['head.required' => 'Écrivez le nom du proviseur ou directeur.', 'head.required_with' => 'Écrivez le nom du proviseur ou directeur.', 'phone.required' => 'Écrivez son numéro de téléphone.', 'phone.required_with' => 'Écrivez son numéro de téléphone.'];

    public function __construct(private AccountService $accounts) {}

    /** École absente du répertoire. */
    public function create(): View
    {
        return view('gestion.nouvelle', ['school' => new School, 'places' => Province::tree()]);
    }

    /** Sans proviseur, l'école est seulement ajoutée à la liste ; on l'ouvre plus tard. */
    public function store(Request $request, SchoolAdminService $schools): RedirectResponse
    {
        $data = $request->validate([
            'head' => ['nullable', 'required_with:phone', 'string', 'max:60'],
            'phone' => ['nullable', 'required_with:head', 'string', 'max:30'],
        ] + SchoolAdminService::RULES, self::MESSAGES + SchoolAdminService::MESSAGES);
        if (empty($data['head'])) {
            $school = $schools->save(new School, ['name' => $data['name'], 'city_id' => $data['city_id'], 'type' => $data['type'] ?? null]);

            return redirect()->route('gestion.ecole', $school)->with('ok', $school->name.' est ajoutée. Elle n\'est pas encore ouverte.');
        }

        return $this->open(['name' => $data['name'], 'city_id' => $data['city_id'], 'type' => $data['type'] ?? null], $data);
    }

    /** École du répertoire, ou correction tant que le proviseur n'est pas connecté. */
    public function update(Request $request, School $school): RedirectResponse
    {
        return $this->open(['id' => $school->id], $request->validate(['head' => ['required', 'string', 'max:60'], 'phone' => ['required', 'string', 'max:30']], self::MESSAGES));
    }

    /**
     * @param  array{id?: int, name?: string, city_id?: int, type?: ?string}  $place
     * @param  array{head: string, phone: string}  $head
     */
    private function open(array $place, array $head): RedirectResponse
    {
        try {
            $staff = $this->accounts->inviteHead($place, $head['head'], $head['phone']);
        } catch (RuntimeException $e) {
            if ($e::class !== RuntimeException::class) {
                throw $e;
            }

            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('gestion.ecole', $staff->school_id)->with('ok', 'Code de '.$staff->name.' : '.$staff->invite_code);
    }
}
