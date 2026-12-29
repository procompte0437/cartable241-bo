@extends('gestion.layout')
@section('title', 'Écoles')
@section('content')
<div class="head"><div><div class="eyebrow">Suivi</div><h1>Écoles</h1><p>{{ $schools->total() }} école(s). Ouvrez une école pour créer le compte de son proviseur.</p></div><a class="btn gold" href="{{ route('gestion.ecole.nouvelle') }}">+ Nouvelle école</a></div>
<form class="filters" method="get">
  <div class="search"><svg class="i" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input type="search" name="q" value="{{ $q }}" aria-label="Rechercher" placeholder="Nom, ville ou numéro…"></div>
  <select name="statut" aria-label="Statut" onchange="this.form.submit()">
    <option value="">Tous les statuts</option>
    @foreach (\App\Http\Controllers\Gestion\ConsoleController::STATUSES as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach
  </select>
  <select name="province" aria-label="Province" onchange="this.form.ville && (this.form.ville.value = ''); this.form.submit()">
    <option value="">Toutes les provinces</option>
    @foreach ($places as $p)<option value="{{ $p->id }}" @selected($p->is($province))>{{ $p->name }}</option>@endforeach
  </select>
  @if ($province)
  <select name="ville" aria-label="Ville" onchange="this.form.submit()">
    <option value="">Toutes les villes</option>
    @foreach ($province->cities as $c)<option value="{{ $c->id }}" @selected($c->is($city))>{{ $c->name }}</option>@endforeach
  </select>
  @endif
  <button class="btn" type="submit">Rechercher</button>
</form>
<div class="card" style="padding:4px 8px">
  @if ($schools->isEmpty())<div class="empty">Aucune école ne correspond.</div>@else
  <table>
    <thead><tr><th>École</th><th>Statut</th><th>Fin d'accès</th><th class="hide-sm">Dernière synchro</th></tr></thead>
    <tbody>
    @foreach ($schools as $school)
      <tr class="link"><td>@include('gestion._ecole')</td><td>@include('gestion._statut')</td><td>@include('gestion._fin')</td><td class="hide-sm mut sm">{{ $school->last_sync_at?->diffForHumans() ?? 'jamais' }}</td></tr>
    @endforeach
    </tbody>
  </table>
  @endif
</div>
@include('gestion._pages', ['pages' => $schools])
@endsection
