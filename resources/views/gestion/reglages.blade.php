@extends('gestion.layout')
@section('title', 'Réglages')
@section('content')
<div class="head"><div><h1>Réglages</h1></div></div>
<div class="card" style="max-width:520px"><h2>Essai gratuit</h2>
  <form method="post" action="{{ route('gestion.reglages.store') }}">@csrf<label class="f" for="d">Durée pour toutes les écoles (jours)</label><div class="row"><input id="d" type="number" name="trial_days" value="{{ $globalDays }}" min="0" max="3650" required><button class="btn">Enregistrer</button></div></form>
  <p class="mut sm">Une école qui a sa propre durée n'est pas concernée. Les familles ne paient jamais.</p>
</div>
@endsection
