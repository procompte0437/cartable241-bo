<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Province;
use App\Models\School;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Référentiels : les listes proposées dans l'application. */
class ReferentielController extends Controller
{
    public function index(Request $request): View
    {
        $provinces = Province::tree();
        $current = $provinces->firstWhere('id', (int) $request->query('province')) ?? $provinces->first();
        $current?->cities->loadCount('schools');

        return view('gestion.referentiels', ['provinces' => $provinces, 'current' => $current]);
    }

    public function storeProvince(Request $request): RedirectResponse
    {
        $province = Province::query()->create(['name' => $this->name($request, Province::query())]);

        return $this->to($province->id, 'Province ajoutée.');
    }

    public function updateProvince(Request $request, Province $province): RedirectResponse
    {
        $province->update(['name' => $this->name($request, Province::query()->whereKeyNot($province->id))]);

        return $this->to($province->id, 'Province modifiée.');
    }

    public function destroyProvince(Province $province): RedirectResponse
    {
        if ($province->cities()->exists()) {
            return back()->with('error', 'Cette province contient des villes. Déplacez-les ou supprimez-les d\'abord.');
        }
        $province->delete();

        return $this->to(null, 'Province supprimée.');
    }

    public function storeCity(Request $request, Province $province): RedirectResponse
    {
        $province->cities()->create(['name' => $this->name($request, $province->cities()->getQuery())]);

        return $this->to($province->id, 'Ville ajoutée.');
    }

    public function updateCity(Request $request, City $city): RedirectResponse
    {
        $data = $request->validate(['province_id' => ['required', 'integer', 'exists:provinces,id']]);
        $name = $this->name($request, City::query()->where('province_id', $data['province_id'])->whereKeyNot($city->id));
        DB::transaction(function () use ($city, $data, $name) {
            $city->update(['name' => $name, 'province_id' => $data['province_id']]);
            School::query()->where('city_id', $city->id)->update(['city' => $name]);
        });

        return $this->to($city->province_id, 'Ville modifiée.');
    }

    public function destroyCity(City $city): RedirectResponse
    {
        $schools = $city->schools()->count();
        if ($schools > 0) {
            return back()->with('error', "$schools école(s) sont rattachées à {$city->name}. Changez leur ville d'abord.");
        }
        $city->delete();

        return $this->to($city->province_id, 'Ville supprimée.');
    }

    /** Nom nettoyé, refusé s'il existe déjà à un accent ou une majuscule près. */
    private function name(Request $request, Builder $others): string
    {
        $name = Str::squish($request->validate(['name' => ['required', 'string', 'max:60']], ['name.required' => 'Entrez un nom.'])['name']);
        if ($others->pluck('name')->contains(fn (string $n) => Str::slug($n) === Str::slug($name))) {
            throw ValidationException::withMessages(['name' => "« $name » existe déjà."]);
        }

        return $name;
    }

    private function to(?int $province, string $message): RedirectResponse
    {
        return redirect()->route('gestion.referentiels', array_filter(['province' => $province]))->with('ok', $message);
    }
}
