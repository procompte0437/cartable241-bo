<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Course;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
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

    /** Connexion avec le seul code remis par l'école. */
    public function enter(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20'], 'device' => ['nullable', 'string', 'max:120']]);

        return $this->attempt(function () use ($data) {
            [$account, $token] = $this->accounts->enter($data['code'], $data['device'] ?? null);

            return response()->json(['token' => $token, 'account' => $this->accounts->payload($account)]);
        });
    }

    /** « Ce code est celui de… » : montré avant d'entrer ou de se rattacher. */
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
                'role' => $invite['type'] === 'staff' ? $record->role : null,
                'phone' => $invite['type'] === 'staff' ? $this->accounts->phoneToRegister($record->phone) : null,
                'class' => $invite['type'] === 'student' ? SchoolClass::query()->where('school_id', $record->school_id)->where('uid', $record->class_uid)->value('name') : null,
                'teaches' => $invite['type'] === 'staff' ? $this->teaches($record) : [],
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

    /** @return array<int, array{subject: string, classes: array<int, string>}> matières et classes d'un enseignant */
    private function teaches(Staff $staff): array
    {
        $names = fn (string $model) => $model::query()->where('school_id', $staff->school_id)->where('deleted', false)->orderBy('position')->pluck('name', 'uid');
        [$subjects, $classes] = [$names(Subject::class), $names(SchoolClass::class)];

        return Course::query()->where('school_id', $staff->school_id)->where('deleted', false)->where('staff_uid', $staff->uid)->get()
            ->filter(fn (Course $c) => isset($subjects[$c->subject_uid], $classes[$c->class_uid]))->groupBy('subject_uid')
            ->map(fn ($list, $uid) => ['subject' => $subjects[$uid], 'classes' => $classes->only($list->pluck('class_uid'))->values()->all()])->values()->all();
    }

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['invite' => ['required', 'string', 'max:20']]);

        return $this->attempt(function () use ($request, $data) {
            $space = $this->accounts->join($this->account($request), $data['invite'], $request->bearerToken());

            return $this->done($this->account($request), ['space' => $space]);
        });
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
