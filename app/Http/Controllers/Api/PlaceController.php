<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Province;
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
}
