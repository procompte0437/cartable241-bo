@extends('gestion.layout')
@section('title', 'Écoles')
@section('content')
@if (request()->routeIs('gestion.referentiels.*'))
@include('gestion._onglets', ['slot' => new \Illuminate\Support\HtmlString('<a class="btn gold" href="'.e(route('gestion.ecole.nouvelle')).'" data-open="nouvelle">+ Nouvelle école</a>')])
@else
<div class="head"><div><div class="eyebrow">Suivi</div><h1>Écoles</h1><p id="nombre" aria-live="polite">{{ $schools->total() }} école(s)</p></div><a class="btn gold" href="{{ route('gestion.ecole.nouvelle') }}" data-open="nouvelle">+ Nouvelle école</a></div>
@endif
<form class="filters" method="get" data-live>
  <div class="search"><svg class="i" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input type="search" name="q" value="{{ $q }}" aria-label="Rechercher" placeholder="Nom, ville, proviseur ou numéro…" autocomplete="off"></div>
  <select name="statut" aria-label="Statut">
    <option value="">Tous les statuts</option>
    @foreach (\App\Http\Controllers\Gestion\ConsoleController::STATUSES as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach
  </select>
  <select name="province" aria-label="Province">
    <option value="">Toutes les provinces</option>
    @foreach ($places as $p)<option value="{{ $p->id }}" @selected($p->is($province))>{{ $p->name }}</option>@endforeach
  </select>
  <select name="ville" id="ville" aria-label="Ville" @disabled(! $province)>
    <option value="">Toutes les villes</option>
    @foreach ($province?->cities ?? [] as $c)<option value="{{ $c->id }}" @selected($c->is($city))>{{ $c->name }}</option>@endforeach
  </select>
  <select name="eleves" aria-label="Élèves">
    <option value="">Avec ou sans élèves</option><option value="avec" @selected($students === 'avec')>Avec élèves</option><option value="sans" @selected($students === 'sans')>Sans élève</option>
  </select>
  <select name="tri" aria-label="Trier par">
    @foreach (\App\Http\Controllers\Gestion\ConsoleController::SORTS as $key => $label)<option value="{{ $key }}" @selected($sort === $key)>Tri : {{ $label }}</option>@endforeach
  </select>
  <button class="btn" type="submit">Rechercher</button>
  <a class="btn out" href="{{ url()->current() }}">Effacer</a>
</form>
<div id="resultats">
<div class="card" style="padding:4px 8px">
  @if ($schools->isEmpty())<div class="empty">Aucune école ne correspond.</div>@else
  <table>
    <thead><tr><th>École</th><th>Statut</th><th class="hide-sm">Fin d'accès</th><th class="hide-md">Dernière synchro</th><th><span class="sr">Actions</span></th></tr></thead>
    <tbody>
    @foreach ($schools as $school)
      <tr class="link"><td>@include('gestion._ecole')</td><td>@include('gestion._statut')</td><td class="hide-sm">@include('gestion._fin')</td><td class="hide-md mut sm">{{ $school->last_sync_at?->diffForHumans() ?? 'jamais' }}</td>
        <td class="acts"><div>@unless ($school->inDirectory())<a class="btn out" href="{{ route('gestion.ecole.donnees', [$school, 'classes']) }}" aria-label="Gérer {{ $school->name }}" title="Classes, élèves, personnel et matières">Gérer</a>@endunless
          @include('gestion._ouverture')
          @include('gestion._actions', ['dialog' => 'ecole', 'label' => $school->name, 'update' => route('gestion.ecole.modifier', $school),
            'fill' => ['name' => $school->name, 'province' => $school->place?->province_id, 'city_id' => $school->city_id, 'phone' => $school->phone, 'type' => $school->type],
            'delete' => route('gestion.ecole.supprimer', $school), 'ask' => $school->students_count ? null : 'Supprimer définitivement '.$school->name.' ? On ne pourra pas revenir en arrière.'])
        </div></td></tr>
    @endforeach
    </tbody>
  </table>
  @endif
</div>
@include('gestion._pages', ['pages' => $schools])
</div>
@include('gestion._recherche')
<dialog id="ecole"><form method="post">@csrf @method('put')
  <h2>Modifier l'école</h2>
  <label class="f" for="e-name">Nom</label><input id="e-name" name="name" maxlength="80" required>
  <label class="f">Province et ville</label>@include('gestion._lieu', ['bare' => true, 'school' => new \App\Models\School])
  @include('gestion._type', ['id' => 'e-type'])
  <label class="f" for="e-phone">Téléphone de l'école</label><input id="e-phone" type="tel" name="phone" maxlength="30">
  <div class="row end"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Enregistrer</button></div>
</form></dialog>
<dialog id="nouvelle"><form method="post" action="{{ route('gestion.ecole.creer') }}">@csrf<input type="hidden" name="dialogue" value="nouvelle">
  <h2>Nouvelle école</h2><p class="mut sm">Sans proviseur, elle est ajoutée à la liste et vous l'ouvrez plus tard.</p>
  <label class="f" for="n-name">Nom</label><input id="n-name" name="name" value="{{ old('name') }}" maxlength="80" required>
  <label class="f">Province et ville</label>@include('gestion._lieu', ['bare' => true, 'school' => new \App\Models\School])
  @include('gestion._type', ['id' => 'n-type'])
  <label class="f" for="n-head">Nom du proviseur ou directeur (facultatif)</label><input id="n-head" name="head" value="{{ old('head') }}" maxlength="60">
  <label class="f" for="n-phone">Son numéro de téléphone</label><input id="n-phone" type="tel" name="phone" value="{{ old('phone') }}" maxlength="30">
  <div class="row end"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Ajouter l'école</button></div>
</form></dialog>
@if (old('dialogue') === 'nouvelle')<script>document.getElementById('nouvelle').showModal()</script>@endif
<dialog id="ouvrir"><form method="post">@csrf
  <h2>Ouvrir l'école</h2><p class="mut sm">Son proviseur ou directeur reçoit un code pour entrer dans l'application. Un collège ou un lycée reçoit aussi ses classes.</p>
  <label class="f" for="o-head">Nom du proviseur ou directeur</label><input id="o-head" name="head" maxlength="60" required>
  <label class="f" for="o-phone">Son numéro de téléphone</label><input id="o-phone" type="tel" name="phone" maxlength="30" required>
  <div class="row end"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Ouvrir et créer son code</button></div>
</form></dialog>
@endsection
