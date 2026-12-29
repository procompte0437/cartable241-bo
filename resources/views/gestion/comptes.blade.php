@extends('gestion.layout')
@section('title', 'Comptes')
@section('content')
@if (request()->routeIs('gestion.referentiels.*'))
@include('gestion._onglets', ['slot' => new \Illuminate\Support\HtmlString('<button class="btn gold" type="button" data-open="nouveau">+ Nouveau compte</button>')])
@else
<div class="head"><div><div class="eyebrow">Dépannage</div><h1>Comptes</h1><p id="nombre" aria-live="polite">{{ $accounts->total() }} compte(s)</p></div><button class="btn gold" type="button" data-open="nouveau">+ Nouveau compte</button></div>
@endif
<form class="filters" method="get" data-live><div class="search"><svg class="i" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input type="search" name="q" value="{{ $q }}" aria-label="Rechercher" placeholder="Numéro ou nom…" autocomplete="off"></div>
  <select name="role" aria-label="Rôle"><option value="">Tous les rôles</option>@foreach (\App\Http\Controllers\Gestion\ConsoleController::ROLES as $key => $label)<option value="{{ $key }}" @selected($role === $key)>{{ $label }}</option>@endforeach</select>
  <select name="etat" aria-label="État"><option value="">Tous les états</option><option value="actif" @selected($state === 'actif')>Actifs</option><option value="suspendu" @selected($state === 'suspendu')>Suspendus</option><option value="jamais" @selected($state === 'jamais')>Jamais synchronisés</option></select>
  <button class="btn">Rechercher</button>
  <a class="btn out" href="{{ url()->current() }}">Effacer</a>
</form>
<div id="resultats">
<div class="card" style="padding:4px 8px">
  @if ($accounts->isEmpty())<div class="empty">Aucun compte ne correspond.</div>@else
  <table><thead><tr><th>Compte</th><th class="hide-sm">Rattachements</th><th class="hide-md">Dernière synchro</th><th><span class="sr">Actions</span></th></tr></thead><tbody>
  @foreach ($accounts as $account)
    <tr class="link"><td><a href="{{ route('gestion.compte', $account) }}" style="text-decoration:none"><b>{{ $account->name }}</b></a><div class="mut sm">{{ $account->phone ?? 'Connexion par code' }}{{ $account->blocked ? ' · suspendu' : '' }}</div></td>
    <td class="hide-sm sm">{{ $account->staff_count }} école(s) · {{ $account->links_count }} élève(s)</td><td class="hide-md mut sm">{{ $account->last_sync_at?->diffForHumans() ?? 'jamais' }}</td>
    <td class="acts"><div>
      <form method="post" action="{{ route('gestion.compte.suspendre', $account) }}" @unless ($account->blocked) data-ask="Suspendre {{ $account->name }} ? Cette personne ne pourra plus entrer." @endunless>@csrf<button class="btn {{ $account->blocked ? 'gold' : 'out' }}" aria-label="{{ $account->blocked ? 'Réactiver' : 'Suspendre' }} {{ $account->name }}">{{ $account->blocked ? 'Réactiver' : 'Suspendre' }}</button></form>
      @include('gestion._actions', ['dialog' => $account->phone ? 'compte' : 'compte-code', 'label' => $account->name, 'update' => route('gestion.compte.modifier', $account),
        'fill' => ['name' => $account->name, 'phone' => $account->phone],
        'delete' => route('gestion.compte.supprimer', $account), 'ask' => 'Supprimer définitivement le compte de '.$account->name.' ? Pour revenir, il lui faudra un code de son école.'])
    </div></td></tr>
  @endforeach
  </tbody></table>@endif
</div>
@include('gestion._pages', ['pages' => $accounts])
</div>
@include('gestion._recherche')
@foreach (['compte' => true, 'compte-code' => false] as $id => $withPhone)
<dialog id="{{ $id }}"><form method="post">@csrf @method('put')
  <h2>Modifier le compte</h2>
  <label class="f" for="{{ $id }}-name">Nom</label><input id="{{ $id }}-name" name="name" maxlength="60" required>
  @if ($withPhone)<label class="f" for="{{ $id }}-phone">Téléphone (sert à se connecter)</label><input id="{{ $id }}-phone" type="tel" name="phone" maxlength="30" required>@endif
  <div class="row end"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Enregistrer</button></div>
</form></dialog>
@endforeach
<dialog id="nouveau"><form method="get" action="{{ route('gestion.compte.nouveau') }}">
  <h2>Nouveau compte</h2><p class="mut sm">Choisissez l'école : vous y créez le proviseur ou l'enseignant, avec son code.</p>
  <label class="f" for="n-ecole">École</label><select id="n-ecole" name="ecole" required><option value="">Choisir…</option>@foreach ($schools as $s)<option value="{{ $s->id }}">{{ $s->name }}{{ $s->city ? ' · '.$s->city : '' }}</option>@endforeach</select>
  <div class="row end"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Continuer</button></div>
</form></dialog>
@endsection
