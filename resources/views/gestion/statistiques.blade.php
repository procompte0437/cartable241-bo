@extends('gestion.layout')
@section('title', 'Statistiques et rapports')
@section('content')
@php
  $show = fn ($v) => $v === null || $v === '' ? '—' : (is_float($v) ? number_format($v, 2, ',', ' ') : $v);
  $link = fn (int $i) => match (true) { $school === null => route('gestion.statistiques', ['ecole' => $targets[$i]] + $query), $class === null => route('gestion.statistiques', ['classe' => $targets[$i]] + $query), default => route('gestion.ecole.eleve', [$school, $targets[$i], 'depuis' => 'statistiques'] + array_diff_key($query, ['ecole' => 1, 'classe' => 1])) };
@endphp
<style>
.exports{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:14px;margin-bottom:18px}
.stats .scroll{overflow-x:auto}.stats th{white-space:nowrap}.stats td:first-child{white-space:nowrap}
.exports .card{display:flex;flex-direction:column}.exports .card p{flex:1;margin:0 0 14px}.exports h2{margin-bottom:6px}
.stats th:not(:first-child),.stats td:not(:first-child){text-align:right;padding-left:8px;padding-right:8px}
</style>
@php
  [$to, $where] = match (true) { $class !== null => [route('gestion.statistiques', array_diff_key($query, ['classe' => 1])), $school->name], $school !== null => [route('gestion.statistiques', array_diff_key($query, ['ecole' => 1])), 'Tous les établissements'], default => [route('gestion.home'), 'Tableau de bord'] };
@endphp
<a class="back" href="{{ $to }}">‹ {{ $where }}</a>
<div class="head"><div><h1>Statistiques et rapports</h1><p>{{ $school ? implode(' · ', array_filter([$school->name, $class?->name, \App\Services\StatisticsService::period($school, $term)])) : 'Tous les établissements' }}</p></div></div>

<form class="filters" method="get" action="{{ route('gestion.statistiques') }}">
  <select name="ecole" aria-label="Établissement" onchange="if (this.form.classe) this.form.classe.value = ''; this.form.submit()"><option value="">Tous les établissements</option>@foreach ($schools as $s)<option value="{{ $s->id }}" @selected($school?->id === $s->id)>{{ $s->name }}{{ $s->city ? ' ('.$s->city.')' : '' }}</option>@endforeach</select>
  @if ($school)<select name="classe" aria-label="Classe" onchange="this.form.submit()"><option value="">Toutes les classes</option>@foreach ($classes as $c)<option value="{{ $c->uid }}" @selected($class?->uid === $c->uid)>{{ $c->name }}</option>@endforeach</select>@endif
  <select name="periode" aria-label="Période" onchange="this.form.submit()"><option value="">Toute l'année</option>@for ($t = 1; $t <= ($school->terms ?? 3); $t++)<option value="{{ $t }}" @selected($term === $t)>{{ $school ? \App\Services\StatisticsService::term($school, $t) : 'Période '.$t }}</option>@endfor</select>
  <noscript><button class="btn">Afficher</button></noscript>
</form>

@if ($summary)
<div class="grid g4" style="margin-bottom:18px">
  <div class="card kpi"><small>Élèves</small><b>{{ $summary['students'] }}</b></div>
  <div class="card kpi"><small>Absences</small><b>{{ $summary['absences']['total'] }}</b><i>{{ $summary['absences']['unjustified'] }} non justifiée(s) · {{ $summary['absences']['late'] }} retard(s)</i></div>
  <div class="card kpi"><small>Moyenne</small><b>{{ $show($summary['average']) }}</b><i>sur 20</i></div>
  <div class="card kpi"><small>Réussite</small><b>{{ $summary['success'] === null ? '—' : str_replace('.', ',', (string) $summary['success']).' %' }}</b><i>élèves à 10 ou plus</i></div>
</div>
@endif

<div class="exports">
  @foreach ($exports as $type => [$name, $text])
  <div class="card"><h2>{{ $name }}</h2><p class="mut sm">{{ $text }}</p>
    <div class="row"><a class="btn gold" href="{{ route('gestion.statistiques.export', [$type, 'excel'] + $query) }}" aria-label="{{ $name }} en Excel">Excel</a><a class="btn out" target="_blank" href="{{ route('gestion.statistiques.export', [$type, 'pdf'] + $query) }}" aria-label="{{ $name }} en PDF">PDF / Imprimer</a></div></div>
  @endforeach
</div>

<div class="card stats">
  @if ($sheet['rows'] === [])<div class="empty">Rien à afficher pour ce choix.</div>@else
  <div class="scroll"><table><thead><tr>@foreach ($sheet['head'] as $h)<th>{{ $h }}</th>@endforeach</tr></thead><tbody>
    @foreach ($sheet['rows'] as $row)
    @php($url = $link($loop->index))
    <tr @class(['link' => $url])>@foreach ($row as $value)<td>@if ($loop->first && $url)<a href="{{ $url }}"><b>{{ $show($value) }}</b></a>@else{{ $show($value) }}@endif</td>@endforeach</tr>
    @endforeach
  </tbody></table></div>@endif
</div>

@unless ($school)<p class="mut" style="margin-top:14px">Choisissez un établissement pour ses absences, relevés de notes, bulletins et listes d'élèves.</p>@endunless
@endsection
