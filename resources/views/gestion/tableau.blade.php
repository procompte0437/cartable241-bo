@extends('gestion.layout')
@section('title', 'Tableau de bord')
@section('content')
@php($h = (int) now()->format('G'))
<div class="head">
  <div>
    <div class="eyebrow">{{ ucfirst(now()->translatedFormat('l d F Y')) }}</div>
    <h1>{{ $h < 12 ? 'Bonjour' : ($h < 18 ? 'Bon après-midi' : 'Bonsoir') }}</h1>
    <p>Essai gratuit des écoles : <b>{{ $globalDays }} jours</b> · <a href="{{ route('gestion.reglages') }}">modifier</a></p>
  </div>
  <a class="btn gold" href="{{ route('gestion.ecoles') }}">Toutes les écoles</a>
</div>
<div class="grid g4">
  <div class="card kpi dark"><small>Écoles inscrites</small><b>{{ $total }}</b><i>+{{ $newWeek }} cette semaine · <a style="color:inherit" href="{{ route('gestion.ecoles', ['statut' => 'repertoire']) }}">{{ $directory }} au répertoire</a></i></div>
  <a class="card kpi" style="text-decoration:none" href="{{ route('gestion.ecoles', ['statut' => 'essai']) }}"><small>En essai</small><b>{{ $counts['essai'] }}</b><i>{{ $counts['abonne'] }} abonnée(s)</i></a>
  <a class="card kpi" style="text-decoration:none" href="{{ route('gestion.ecoles', ['statut' => 'expire']) }}"><small>À renouveler</small><b style="color:var(--bad)">{{ $counts['expire'] }}</b><i>{{ $counts['bloque'] }} suspendue(s)</i></a>
  <div class="card kpi"><small>Élèves suivis</small><b>{{ number_format($students, 0, ',', ' ') }}</b><i>{{ $accounts }} compte(s)</i></div>
</div>
<div class="grid g2" style="margin-top:18px">
  @foreach ([['Fin d\'accès dans les 7 jours', $soon, 'Aucune école n\'arrive à échéance cette semaine.'], ['Dernières inscrites', $recent, 'Aucune école pour le moment.']] as [$title, $list, $none])
  <div class="card">
    <h2>{{ $title }}</h2>
    @if ($list->isEmpty())<div class="empty">{{ $none }}</div>@else
    <table><tbody>
      @foreach ($list as $school)
      <tr class="link"><td>@include('gestion._ecole')</td><td>@include('gestion._statut')</td><td class="num hide-sm">@include('gestion._fin')</td></tr>
      @endforeach
    </tbody></table>
    @endif
  </div>
  @endforeach
</div>
@endsection
