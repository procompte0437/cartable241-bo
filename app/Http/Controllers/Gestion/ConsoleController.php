<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\City;
use App\Models\Province;
use App\Models\School;
use App\Models\Setting;
use App\Models\Student;
use App\Services\AccountService;
use App\Services\BrevoService;
use App\Services\SchoolAdminService;
use App\Support\Search;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

/**
 * Back-office Cartable241 : abonnements des écoles et dépannage des comptes.
 * On n'y montre que des nombres, jamais les notes ni les noms des élèves.
 */
class ConsoleController extends Controller
{
    public const STATUSES = ['essai' => 'En essai', 'abonne' => 'Abonnée', 'expire' => 'Expirée', 'bloque' => 'Fermée', 'repertoire' => 'Pas encore ouverte'];

    public const SORTS = ['' => 'Plus récentes', 'nom' => 'Nom (A à Z)', 'fin' => 'Fin d\'accès proche', 'synchro' => 'Dernière synchro', 'eleves' => 'Plus d\'élèves'];

    public const ROLES = ['direction' => 'Direction', 'censeur' => 'Censeurs', 'teacher' => 'Enseignants', 'famille' => 'Parents et élèves', 'aucun' => 'Sans rattachement'];

    public function __construct(private AccountService $accounts) {}

    public function loginForm(): View|RedirectResponse
    {
        return Auth::check() ? redirect()->route('gestion.home') : view('gestion.connexion');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->with('error', 'E-mail ou mot de passe incorrect.')->onlyInput('email');
        }
        $request->session()->regenerate();

        return redirect()->intended(route('gestion.home'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('gestion.login');
    }

    public function home(): View
    {
        [$directory, $all] = School::query()->with('owner', 'place.province')->withCount('students')->get()->partition(fn (School $s) => $s->inDirectory());
        $counts = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($all as $school) {
            $counts[$school->status()]++;
        }

        return view('gestion.tableau', [
            'total' => $all->count(),
            'directory' => $directory->count(),
            'counts' => $counts,
            'newWeek' => $all->filter(fn (School $s) => $s->created_at->gt(now()->subDays(7)))->count(),
            'students' => Student::query()->where('deleted', false)->count(),
            'accounts' => Account::query()->count(),
            'soon' => $all->filter(fn (School $s) => ! $s->blocked && ! $s->isExpired() && $s->daysLeft() <= 7)->sortBy(fn (School $s) => $s->accessEndsAt()->getTimestamp())->take(8),
            'recent' => $all->sortByDesc('created_at')->take(8),
            'globalDays' => School::globalTrialDays(),
        ]);
    }

    public function schools(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('statut', '');
        $students = (string) $request->query('eleves', '');
        $sort = (string) $request->query('tri', '');
        $places = Province::tree();
        $province = $places->firstWhere('id', (int) $request->query('province'));
        $city = $province?->cities->firstWhere('id', (int) $request->query('ville'));
        // Le statut dépend de la durée d'essai globale : on le calcule en PHP.
        $rows = School::query()->with(['owner', 'place.province'])->withCount('students')
            ->orderByRaw('case when owner_id is null and rev = 0 then 1 else 0 end')->orderByDesc('created_at')->orderBy('name')
            ->when($province, fn ($w) => $w->whereHas('place', fn ($x) => $x->where('province_id', $province->id)))
            ->when($city, fn ($w) => $w->where('city_id', $city->id))
            ->when($students === 'avec', fn ($w) => $w->whereHas('students'))
            ->when($students === 'sans', fn ($w) => $w->whereDoesntHave('students'))
            ->get()
            ->filter(fn (School $s) => Search::matches($q, [$s->name, $s->city, $s->place?->province->name, $s->owner?->name], [$s->phone, $s->owner?->phone]))->values();
        if (isset(self::STATUSES[$status])) {
            $rows = $rows->filter(fn (School $s) => $s->status() === $status)->values();
        }
        $rows = match ($sort) {
            'nom' => $rows->sortBy(fn (School $s) => Str::slug($s->name))->values(),
            // Les écoles non inscrites n'ont pas de fin d'accès : elles restent à la fin.
            'fin' => $rows->sortBy(fn (School $s) => $s->inDirectory() ? PHP_INT_MAX : $s->accessEndsAt()->getTimestamp())->values(),
            'synchro' => $rows->sortByDesc(fn (School $s) => $s->last_sync_at?->getTimestamp() ?? 0)->values(),
            'eleves' => $rows->sortByDesc('students_count')->values(),
            // Le nom de l'école passe avant sa ville, sa province ou son proviseur.
            default => $q === '' ? $rows : $rows->sortBy(fn (School $s) => Search::matches($q, [$s->name]) ? 0 : 1)->values(),
        };
        $page = max(1, (int) $request->query('page', 1));

        return view('gestion.ecoles', [
            'schools' => new LengthAwarePaginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page, ['path' => $request->url(), 'query' => $request->query()]),
            'q' => $q, 'status' => $status, 'places' => $places, 'province' => $province, 'city' => $city, 'students' => $students, 'sort' => $sort,
        ]);
    }

    public function school(School $school): View
    {
        return view('gestion.ecole', [
            'school' => $school->load('owner', 'place.province')->loadCount(['students', 'classes', 'staff']),
            'places' => Province::tree(),
            'parents' => (int) $school->students()->sum('parents'),
            'staff' => $school->staff()->with('account')->orderBy('role')->orderBy('name')->get(),
            'globalDays' => School::globalTrialDays(),
        ]);
    }

    public function trial(Request $request, School $school): RedirectResponse
    {
        $data = $request->validate(['trial_days' => ['nullable', 'integer', 'min:0', 'max:3650']]);
        $school->update(['trial_days' => $data['trial_days'] ?? null]);

        return back()->with('ok', $school->trial_days === null ? 'Cette école suit la durée globale.' : 'Durée d\'essai : '.$school->trial_days.' jours.');
    }

    public function renew(Request $request, School $school): RedirectResponse
    {
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:3650']]);
        $from = $school->isExpired() ? now() : $school->accessEndsAt();
        $school->update(['paid_until' => $from->copy()->addDays((int) $data['days'])]);

        return back()->with('ok', 'Abonnement prolongé jusqu\'au '.$school->paid_until->translatedFormat('d F Y').'.');
    }

    public function stop(School $school): RedirectResponse
    {
        $school->update(['paid_until' => null, 'trial_days' => 0]);

        return back()->with('ok', 'Accès terminé : l\'école doit renouveler. Les familles gardent la lecture.');
    }

    /** Fermée, plus personne n'y entre et les élèves ne s'y inscrivent plus ; rien n'est effacé. */
    public function openSchool(Request $request, School $school): RedirectResponse
    {
        $school->update(['blocked' => ! $request->validate(['open' => ['required', 'boolean']])['open']]);

        return back()->with('ok', $school->name.($school->blocked ? ' est fermée.' : ' est ouverte.'));
    }

    public function updateSchool(Request $request, School $school, SchoolAdminService $schools): RedirectResponse
    {
        $schools->save($school, $request->validate(SchoolAdminService::RULES + ['phone' => ['nullable', 'string', 'max:30']], SchoolAdminService::MESSAGES));

        return back()->with('ok', $school->name.' est modifiée.');
    }

    public function destroySchool(School $school, SchoolAdminService $schools): RedirectResponse
    {
        return $this->attempt(fn () => $schools->destroy($school), $school->name.' est supprimée.');
    }

    public function place(Request $request, School $school): RedirectResponse
    {
        $school->update(City::fields($request->validate(['city_id' => ['required', 'integer', 'exists:villes,id']], ['city_id.required' => 'Choisissez une ville.'])));

        return back()->with('ok', 'Ville enregistrée : '.$school->city.'.');
    }

    public function note(Request $request, School $school): RedirectResponse
    {
        $school->update($request->validate(['note' => ['nullable', 'string', 'max:2000']]));

        return back()->with('ok', 'Note enregistrée.');
    }

    public function accounts(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $role = (string) $request->query('role', '');
        $state = (string) $request->query('etat', '');
        // La recherche ignore les accents : on compare en PHP, puis on ne charge que la page demandée.
        $ids = $q === '' ? null : Account::query()->toBase()->get(['id', 'name', 'phone'])
            ->filter(fn ($a) => Search::matches($q, [$a->name], [$a->phone]))->pluck('id');

        return view('gestion.comptes', [
            'q' => $q, 'role' => $role, 'state' => $state,
            'schools' => School::query()->orderBy('name')->get(['id', 'name', 'city']),
            'accounts' => Account::query()->withCount(['staff', 'links'])->orderByDesc('created_at')
                ->when($ids !== null, fn ($w) => $w->whereIntegerInRaw('id', $ids))
                ->when(in_array($role, ['direction', 'censeur', 'teacher'], true), fn ($w) => $w->whereHas('staff', fn ($x) => $x->where('role', $role)))
                ->when($role === 'famille', fn ($w) => $w->whereHas('links'))
                ->when($role === 'aucun', fn ($w) => $w->whereDoesntHave('staff')->whereDoesntHave('links'))
                ->when($state === 'suspendu', fn ($w) => $w->where('blocked', true))
                ->when($state === 'actif', fn ($w) => $w->where('blocked', false))
                ->when($state === 'jamais', fn ($w) => $w->whereNull('last_sync_at'))
                ->paginate(25)->withQueryString(),
        ]);
    }

    /** Un compte naît d'un code : on va là où l'école choisie le crée. */
    public function newAccount(Request $request): RedirectResponse
    {
        $school = School::query()->findOrFail((int) $request->validate(['ecole' => ['required', 'integer']])['ecole']);

        return redirect()->route($school->inDirectory() ? 'gestion.ecole' : 'gestion.ecole.codes', $school);
    }

    public function updateAccount(Request $request, Account $account, SchoolAdminService $schools): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'phone' => ['nullable', 'string', 'max:30']], ['name.required' => 'Écrivez le nom.']);

        return $this->attempt(fn () => $schools->saveAccount($account, $data['name'], $data['phone'] ?? null), 'Compte modifié.');
    }

    public function destroyAccount(Account $account, SchoolAdminService $schools): RedirectResponse
    {
        return $this->attempt(fn () => $schools->destroyAccount($account), 'Le compte de '.$account->name.' est supprimé.');
    }

    private function attempt(callable $work, string $done): RedirectResponse
    {
        try {
            $work();
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('ok', $done);
    }

    public function account(Account $account): View
    {
        return view('gestion.compte', [
            'account' => $account->loadCount('links'),
            'staff' => $account->staff()->with('school')->get(),
            'tokens' => $account->tokens()->orderByDesc('last_used_at')->get(),
        ]);
    }

    public function resetCode(Request $request, Account $account): RedirectResponse
    {
        do {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            try {
                $this->accounts->setCode($account, $code);
                $ok = true;
            } catch (RuntimeException) {
                $ok = false; // code trop simple : on en tire un autre
            }
        } while (! $ok);

        return back()->with('newCode', $code); // affiché une seule fois
    }

    public function devices(Account $account): RedirectResponse
    {
        $account->tokens()->delete();

        return back()->with('ok', 'Tous les appareils sont déconnectés.');
    }

    public function blockAccount(Account $account): RedirectResponse
    {
        $account->update(['blocked' => ! $account->blocked]);

        return back()->with('ok', $account->blocked ? 'Compte suspendu.' : 'Compte réactivé.');
    }

    public function settings(): View
    {
        return view('gestion.reglages', ['globalDays' => School::globalTrialDays(), 'brevo' => app(BrevoService::class)]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate(['trial_days' => ['required', 'integer', 'min:0', 'max:3650']]);
        Setting::putValue('trial_days_default', (string) $data['trial_days']);

        return back()->with('ok', 'Durée d\'essai globale : '.$data['trial_days'].' jours.');
    }
}
