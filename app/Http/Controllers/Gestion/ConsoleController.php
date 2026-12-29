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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use RuntimeException;

/**
 * Back-office Cartable241 : abonnements des écoles et dépannage des comptes.
 * On n'y montre que des nombres, jamais les notes ni les noms des élèves.
 */
class ConsoleController extends Controller
{
    public const STATUSES = ['essai' => 'En essai', 'abonne' => 'Abonnée', 'expire' => 'Expirée', 'bloque' => 'Suspendue', 'repertoire' => 'Non inscrite'];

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
        $places = Province::tree();
        $province = $places->firstWhere('id', (int) $request->query('province'));
        $city = $province?->cities->firstWhere('id', (int) $request->query('ville'));
        // Le statut dépend de la durée d'essai globale : on le calcule en PHP.
        $rows = School::query()->with(['owner', 'place.province'])->withCount('students')
            ->orderByRaw('case when owner_id is null and rev = 0 then 1 else 0 end')->orderByDesc('created_at')->orderBy('name')
            ->when($province, fn ($w) => $w->whereHas('place', fn ($x) => $x->where('province_id', $province->id)))
            ->when($city, fn ($w) => $w->where('city_id', $city->id))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereLike('name', "%$q%")->orWhereLike('city', "%$q%")->orWhereLike('phone', "%$q%")))
            ->get();
        if (isset(self::STATUSES[$status])) {
            $rows = $rows->filter(fn (School $s) => $s->status() === $status)->values();
        }
        $page = max(1, (int) $request->query('page', 1));

        return view('gestion.ecoles', [
            'schools' => new LengthAwarePaginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page, ['path' => $request->url(), 'query' => $request->query()]),
            'q' => $q, 'status' => $status, 'places' => $places, 'province' => $province, 'city' => $city,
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

    public function blockSchool(School $school): RedirectResponse
    {
        $school->update(['blocked' => ! $school->blocked]);

        return back()->with('ok', $school->blocked ? 'École suspendue.' : 'École réactivée.');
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
        $digits = preg_replace('/\D+/', '', $q);

        return view('gestion.comptes', [
            'q' => $q,
            'accounts' => Account::query()->withCount(['staff', 'links'])->orderByDesc('created_at')
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereLike('name', "%$q%")->when($digits !== '', fn ($y) => $y->orWhereLike('phone', "%$digits%"))))
                ->paginate(25)->withQueryString(),
        ]);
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
