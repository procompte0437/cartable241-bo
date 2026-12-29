@extends('gestion.layout')
@section('title', $school->name)
@section('content')
<a class="back" href="{{ route('gestion.ecoles') }}">‹ Écoles</a>
<div class="head"><div><h1>{{ $school->name }}</h1><p>{{ $school->city }}{{ $school->place ? ', '.$school->place->province->name : '' }} {{ $school->phone ? '· '.$school->phone : '' }} · année {{ $school->year }}</p></div><div class="row">@if (! $school->inDirectory())<a class="btn gold" href="{{ route('gestion.ecole.codes', $school) }}">Codes d'accès</a><a class="btn out" href="{{ route('gestion.ecole.eleves', $school) }}">Importer des élèves</a>@endif @include('gestion._statut')</div></div>
@include('gestion._proviseur')
<div class="grid g4" style="margin-bottom:18px">
  <div class="card kpi dark"><small>Fin d'accès</small><b style="font-size:22px">{{ $school->inDirectory() ? '—' : $school->accessEndsAt()->translatedFormat('d M Y') }}</b><i>{{ $school->inDirectory() ? 'l\'essai démarre à la connexion du proviseur' : ($school->isExpired() ? 'terminé' : $school->daysLeft().' jour(s) restant(s)') }}</i></div>
  <div class="card kpi"><small>Élèves</small><b>{{ $school->students_count }}</b><i>{{ $school->classes_count }} classe(s)</i></div>
  <div class="card kpi"><small>Personnel</small><b>{{ $school->staff_count }}</b><i>direction et enseignants</i></div>
  <div class="card kpi"><small>Parents connectés</small><b>{{ $parents }}</b><i>comptes rattachés</i></div>
</div>
<div class="grid g3">
  <div class="stack">
    <div class="card"><h2>Personnel</h2>
      <table><tbody>
      @foreach ($staff as $s)
        <tr @class(['link' => $s->account])><td><b>{{ $s->name }}</b><div class="mut sm">{{ $s->roleName() }}</div></td>
        <td class="num">@if ($s->account)<a href="{{ route('gestion.compte', $s->account) }}">{{ $s->account->phone ?? 'connecté' }}</a>@else<span class="mut">pas encore connecté</span>@endif</td></tr>
      @endforeach
      </tbody></table>
    </div>
    <div class="card"><h2>Note interne</h2>
      <form method="post" action="{{ route('gestion.ecole.note', $school) }}">@csrf<textarea name="note" aria-label="Note interne">{{ $school->note }}</textarea><button class="btn" style="margin-top:10px">Enregistrer</button></form>
    </div>
  </div>
  <div class="stack">
    <div class="card"><h2>Abonnement</h2>
      <form method="post" action="{{ route('gestion.ecole.renouveler', $school) }}">@csrf<label class="f" for="days">Prolonger de (jours)</label><div class="row"><input id="days" type="number" name="days" value="365" min="1" max="3650" required><button class="btn gold">Renouveler</button></div></form>
      <form method="post" action="{{ route('gestion.ecole.essai', $school) }}" style="margin-top:16px">@csrf<label class="f" for="trial">Essai de cette école (vide = {{ $globalDays }} jours)</label><div class="row"><input id="trial" type="number" name="trial_days" value="{{ $school->trial_days }}" min="0" max="3650"><button class="btn out">Appliquer</button></div></form>
    </div>
    <div class="card"><h2>Province et ville</h2>
      <form method="post" action="{{ route('gestion.ecole.ville', $school) }}">@csrf @include('gestion._lieu')</form>
    </div>
    <div class="card"><h2>Accès</h2><div class="row">
      <form method="post" action="{{ route('gestion.ecole.terminer', $school) }}" onsubmit="return confirm('Terminer l\'accès de cette école ?')">@csrf<button class="btn bad">Terminer l'accès</button></form>
      <form method="post" action="{{ route('gestion.ecole.suspendre', $school) }}" onsubmit="return confirm('Confirmer ?')">@csrf<button class="btn bad">{{ $school->blocked ? 'Réactiver' : 'Suspendre' }}</button></form>
    </div></div>
  </div>
</div>
@endsection
