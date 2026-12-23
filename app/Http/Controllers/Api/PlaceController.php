<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Province;
use App\Models\School;
use Illuminate\Http\JsonResponse;

/** Provinces et villes des listes déroulantes. Public : il en faut pour créer une école. */
class PlaceController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['provinces' => Province::tree()->map(fn (Province $p) => [
            'id' => $p->id, 'name' => $p->name,
            'cities' => $p->cities->map(fn (City $c) => ['id' => $c->id, 'name' => $c->name]),
        ])]);
    }

    /** Tous les établissements, avec leur ville. « taken » : une direction l'a déjà ouvert, on ne peut plus le choisir. */
    public function schools(): JsonResponse
    {
        return response()->json(['schools' => School::query()->whereNotNull('city_id')->where('blocked', false)->orderBy('name')->get(['id', 'name', 'city_id', 'owner_id'])
            ->map(fn (School $s) => ['id' => $s->id, 'name' => $s->name, 'cityId' => $s->city_id, 'taken' => $s->owner_id !== null])]);
    }
}
