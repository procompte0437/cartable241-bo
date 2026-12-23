<?php

namespace App\Http\Middleware;

use App\Models\School;
use App\Models\Staff;
use App\Services\AccountService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le compte doit travailler dans l'école de l'adresse, et l'école avoir un accès
 * valide. « school.staff:direction » réserve la route à la direction.
 */
class EnsureSchoolStaff
{
    public function __construct(private AccountService $accounts) {}

    public function handle(Request $request, Closure $next, ?string $role = null): Response
    {
        $account = $request->attributes->get('account');
        $staff = Staff::query()->where('school_id', (int) $request->route('school'))
            ->where('account_id', $account->id)->where('deleted', false)->first();

        $refuse = fn (string $message) => response()->json(['message' => $message, 'account' => $this->accounts->payload($account)], 403);
        if (! $staff) {
            return $refuse('Vous ne faites plus partie de cette école.');
        }
        $school = School::query()->findOrFail($staff->school_id);
        if ($school->blocked) {
            return $refuse('L\'accès de cette école est suspendu.');
        }
        if ($school->isExpired()) {
            return $refuse('L\'abonnement de cette école est terminé.');
        }
        if ($role === 'direction' && ! $staff->isDirection()) {
            return $refuse('Réservé à la direction.');
        }

        $request->attributes->set('staff', $staff);
        $request->attributes->set('school', $school);

        return $next($request);
    }
}
