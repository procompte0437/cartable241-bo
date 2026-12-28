<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\AccountService;
use App\Services\SiblingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Compte de l'application : inscription, connexion, codes de l'école. */
class AccountController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'code' => ['required', 'string', 'confirmed'],
            'name' => ['required', 'string', 'max:60'],
            'device' => ['nullable', 'string', 'max:120'],
            'invite' => ['nullable', 'string', 'max:20'],
            'invites' => ['nullable', 'array', 'max:10'],
            'invites.*' => ['string', 'max:20'],
            'school' => ['nullable', 'array'],
            'school.id' => ['nullable', 'integer'],
            'school.name' => ['nullable', 'string', 'max:80'],
            'school.city' => ['nullable', 'string', 'max:60'],
            'school.city_id' => ['nullable', 'integer', 'exists:villes,id'],
        ], ['code.confirmed' => 'Les deux codes ne sont pas identiques.', 'name.required' => 'Entrez votre nom.']);

        return $this->attempt(function () use ($data) {
            [$account, $token] = $this->accounts->register($data);

            return response()->json(['token' => $token, 'account' => $this->accounts->payload($account)], 201);
        });
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'code' => ['required', 'string', 'max:10'],
            'device' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->attempt(function () use ($data) {
            [$account, $token] = $this->accounts->login($data['phone'], $data['code'], $data['device'] ?? null);

            return response()->json(['token' => $token, 'account' => $this->accounts->payload($account)]);
        });
    }

    /** « Ce code est celui de… » : montré avant de créer le compte ou de se rattacher. */
    public function checkInvite(Request $request): JsonResponse
    {
        $data = $request->validate(['invite' => ['required', 'string', 'max:20']]);

        return $this->attempt(function () use ($data) {
            $invite = $this->accounts->findInvite($data['invite']);
            $record = $invite['record'];

            return response()->json([
                'type' => $invite['type'],
                'school' => $record->school->name,
                'name' => $invite['type'] === 'staff' ? $record->name : $record->fullName(),
                'children' => $invite['type'] === 'parent' ? $this->children($record) : [],
                'parent' => $invite['type'] === 'parent' ? $this->accounts->parentToRegister($record) : null,
            ]);
        });
    }

    public function me(Request $request): JsonResponse
    {
        return $this->done($this->account($request));
    }

    /** @return array<int, array{name: string, class: ?string}> les enfants que ce code parent ouvre */
    private function children(Student $student): array
    {
        $classes = SchoolClass::query()->where('school_id', $student->school_id)->where('deleted', false)->pluck('name', 'uid');

        return app(SiblingService::class)->family($student)
            ->map(fn (Student $s) => ['name' => $s->fullName(), 'class' => $classes[$s->class_uid] ?? null])->values()->all();
    }

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['invite' => ['required', 'string', 'max:20']]);

        return $this->attempt(function () use ($request, $data) {
            $space = $this->accounts->join($this->account($request), $data['invite']);

            return $this->done($this->account($request), ['space' => $space]);
        });
    }

    public function createSchool(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['nullable', 'integer'], 'name' => ['nullable', 'required_without:id', 'string', 'max:80'], 'city' => ['nullable', 'string', 'max:60'], 'city_id' => ['nullable', 'integer', 'exists:villes,id']]);
        $account = $this->account($request);

        return $this->attempt(fn () => $this->done($account, ['space' => 's'.$this->accounts->createSchool($account, $data)->id]));
    }

    public function profile(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $account = $this->account($request);
        $account->update(['name' => trim($data['name'])]);

        return $this->done($account);
    }

    public function changeCode(Request $request): JsonResponse
    {
        $data = $request->validate(['current' => ['required', 'string'], 'code' => ['required', 'string', 'confirmed']],
            ['code.confirmed' => 'Les deux codes ne sont pas identiques.']);

        return $this->attempt(function () use ($request, $data) {
            $account = $this->account($request);
            $this->accounts->assertOwnCode($account, $data['current']);
            $this->accounts->setCode($account, $data['code'], $request->bearerToken());

            return $this->done($account);
        });
    }

    public function logout(Request $request): JsonResponse
    {
        $this->accounts->forgetToken((string) $request->bearerToken());

        return response()->json(['message' => 'Déconnecté.']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string'], 'with_schools' => ['nullable', 'boolean']]);

        return $this->attempt(function () use ($request, $data) {
            $account = $this->account($request);
            $this->accounts->assertOwnCode($account, $data['code']);
            $this->accounts->destroy($account, (bool) ($data['with_schools'] ?? false));

            return response()->json(['message' => 'Compte supprimé.']);
        });
    }

    private function done(Account $account, array $extra = []): JsonResponse
    {
        return response()->json(['account' => $this->accounts->payload($account)] + $extra);
    }

    private function account(Request $request): Account
    {
        return $request->attributes->get('account');
    }

    private function attempt(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (RuntimeException $e) {
            if ($e::class !== RuntimeException::class) {
                throw $e; // vraie panne (base de données…), pas un message pour l'utilisateur
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
