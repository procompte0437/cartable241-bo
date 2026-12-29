<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\SchoolClass;
use App\Services\SignupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Inscription d'un élève par lui-même. Public. */
class SignupController extends Controller
{
    public function __construct(private SignupService $signups) {}

    public function classes(School $school): JsonResponse
    {
        return response()->json(['classes' => $this->signups->classes($school)->map(fn (SchoolClass $c) => ['uid' => $c->uid, 'name' => $c->name, 'level' => $c->level])]);
    }

    public function store(Request $request, School $school): JsonResponse
    {
        $data = $request->validate([
            'uid' => ['required', 'string', 'regex:/^e[a-z0-9]{8,38}$/'],
            'class' => ['required', 'string', 'max:40'],
            'last_name' => ['required', 'string', 'max:60', 'regex:/\pL/u'],
            'first_name' => ['required', 'string', 'max:60', 'regex:/\pL/u'],
            'photo' => ['required', 'file', 'image', 'max:8192'],
        ]);
        $code = $this->signups->register($school, $data, $request->file('photo')->getPathname());

        return response()->json(['message' => 'Inscription reçue.', 'code' => $code], 201);
    }
}
