@extends('gestion.layout')
@section('title', $student->fullName())
@section('content')
@php
  $day = \App\Services\StatisticsService::day(...);
  $class = $classes[$student->class_uid] ?? null;
  $show = fn ($v) => $v === null || $v === '' ? '—' : (is_float($v) ? number_format($v, fmod($v, 1) == 0 ? 0 : 2, ',', ' ') : $v);
  $photo = $student->photo_hash ? route('gestion.ecole.eleve.photo', [$school, $student->uid, 'v' => $student->photo_hash]) : null;
  $export = fn (string $format, array $more = []) => route('gestion.ecole.eleve.export', [$school, $student->uid, $tab, $format] + $more);
@endphp
<style>
.id{display:flex;gap:18px;align-items:center}.id img,.id .avatar{width:84px;height:84px;border-radius:20px;object-fit:cover}
.tablehead{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:12px}.tablehead h2{margin:0}.wide{overflow-x:auto;position:relative}
@media(max-width:700px){.grid.g4{grid-template-columns:1fr 1fr}.wide td{white-space:nowrap}}
.pvs{display:grid;gap:12px;max-width:420px;margin:12px auto}.pvc{container-type:inline-size;width:100%;aspect-ratio:85.6/54}
.pvc>div{--u:calc(100cqw / 85.6);position:relative;height:100%;background:#fff;color:#0E2A4D;border:calc(.3*var(--u)) solid #0E2A4D;border-radius:calc(3*var(--u));overflow:hidden;line-height:1.2;font-size:calc(3*var(--u));print-color-adjust:exact;-webkit-print-color-adjust:exact}
.pvc>div>*{position:absolute;margin:0}.pvc :is(header b,header span,strong,li,footer){display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pvc header{inset:0 0 auto;height:calc(14*var(--u));padding:calc(3.6*var(--u)) calc(4*var(--u)) 0;background:#0E2A4D;color:#fff;font-size:calc(2.5*var(--u))}.pvc header b{color:#FFD23F;font-size:calc(3.6*var(--u))}
.pvc .ph{left:calc(4*var(--u));top:calc(17*var(--u));width:calc(23*var(--u));height:calc(23*var(--u));object-fit:cover;background:#EAF1FA;color:#4A5D78;display:flex;align-items:center;justify-content:center}
.pvc strong{left:calc(30*var(--u));right:calc(4*var(--u));top:calc(17*var(--u));font-size:calc(3.9*var(--u))}
.pvc ul{list-style:none;padding:0;left:calc(30*var(--u));width:calc(32*var(--u));top:calc(24*var(--u))}.pvc li{margin-bottom:calc(1.4*var(--u))}
.pvc .qr{right:calc(4*var(--u));top:calc(25*var(--u));width:calc(19*var(--u));height:calc(19*var(--u))}
.pvc footer{left:calc(4*var(--u));right:calc(26*var(--u));bottom:calc(3*var(--u));font-size:calc(2.5*var(--u));color:#4A5D78}
@media print{@page{size:A4;margin:12mm}body{background:#fff}.side,.topbar,.back,.head,.tabs,.flash,.noprint{display:none!important}.shell{display:block}main{padding:0}.card{box-shadow:none;border:0;padding:0}.pvs{margin:0}.pvc{width:85.6mm;height:54mm}}
</style>
<a class="back" href="{{ $back }}">‹ Retour</a>
<div class="head"><div class="id">@if ($photo)<img src="{{ $photo }}" alt="Photo de {{ $student->fullName() }}">@else<span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($student->last_name, 0, 1)) }}</span>@endif
  <div><h1>{{ $student->fullName() }}</h1><p>{{ $class ?? 'Sans classe' }} · {{ $school->name }}</p></div></div>
  <a class="btn out" href="{{ route('gestion.ecole.donnees', [$school, 'eleves', 'q' => $student->fullName()]) }}">Modifier</a></div>
<nav class="tabs" aria-label="{{ $student->fullName() }}">@foreach (\App\Http\Controllers\Gestion\StudentRecordController::TABS as $key => $label)<a href="{{ route('gestion.ecole.eleve', [$school, $student->uid, 'onglet' => $key] + $from) }}" @if ($tab === $key) class="on" aria-current="page" @endif>{{ $label }}</a>@endforeach</nav>
<script>{ const on = document.querySelector('.tabs .on'); on.parentNode.scrollLeft = on.offsetLeft - on.parentNode.offsetLeft - 40 }</script>

@if ($tab === 'fiche')
<div class="grid g2">
  <div class="card"><h2>Élève</h2><dl class="dl">
    @foreach (['Nom' => $student->last_name, 'Prénom' => $student->first_name, 'Classe' => $class, 'Matricule' => $student->matricule, 'Sexe' => ['F' => 'Féminin', 'M' => 'Masculin'][$student->sex] ?? null, 'Date de naissance' => $day($student->birth_date), 'Lieu de naissance' => $student->birth_place, 'Code élève' => $student->student_code] as $k => $v)<dt>{{ $k }}</dt><dd>{{ $v ?: '—' }}</dd>@endforeach
  </dl></div>
  <div class="stack">
    <div class="card"><h2>Parent</h2><dl class="dl">
      @foreach (['Nom' => $student->parent_name, 'Téléphone' => $student->parent_phone, 'E-mail' => $student->parent_email, 'Code parent' => $family->first()?->parent_code] as $k => $v)<dt>{{ $k }}</dt><dd>{{ $v ?: '—' }}</dd>@endforeach
    </dl></div>
    @if ($family->count() > 1)<div class="card"><h2>Frères et sœurs</h2><div class="reflist">@foreach ($family->where('uid', '!=', $student->uid) as $x)<a href="{{ route('gestion.ecole.eleve', [$school, $x->uid]) }}">{{ $x->fullName() }}<small>{{ $classes[$x->class_uid] ?? 'Sans classe' }}</small></a>@endforeach</div></div>@endif
    @if ($student->class_history)<div class="card"><h2>Parcours</h2><dl class="dl">@foreach (array_reverse($student->class_history) as $h)<dt>{{ $h['year'] }}</dt><dd>{{ $h['class'] ?? 'Sans classe' }}</dd>@endforeach</dl></div>@endif
  </div>
</div>
@elseif ($tab === 'carte')
<div class="card">
  <div class="pvs"><div class="pvc"><div>
    <header><b>{{ $school->name }}</b><span>CARTE SCOLAIRE {{ $school->year }}</span></header>
    @if ($photo)<img class="ph" src="{{ $photo }}" alt="">@else<span class="ph">Photo</span>@endif
    <strong>{{ $student->fullName() }}</strong>
    <ul><li>Classe : {{ $class ?? '-' }}</li><li>Matricule : {{ $student->matricule ?: '-' }}</li><li>Né(e) le {{ $day($student->birth_date) ?? '-' }}</li></ul>
    <img class="qr" id="qr" alt="QR code">
    <footer>{{ implode(' - ', array_filter([$school->city, $school->phone])) }}</footer>
  </div></div></div>
  <div class="noprint" style="text-align:center;margin-top:18px"><button class="btn gold" type="button" onclick="print()">Imprimer ou enregistrer en PDF</button></div>
</div>
<script type="module">
import QRCode from '{{ asset('js/qrcode.js') }}'
document.getElementById('qr').src = await QRCode.toDataURL(@js(implode('|', ['CARTABLE241', $school->name, $school->year, $student->matricule ?: '-', $student->fullName()])), { margin: 0, width: 300 })
</script>
@elseif ($tab === 'bulletins')
<div class="card"><div class="tablehead"><h2>Bulletins</h2>@if ($cards)<div class="row"><a class="btn gold" href="{{ $export('excel') }}">Excel</a><a class="btn out" target="_blank" href="{{ $export('pdf') }}">Tout imprimer</a></div>@endif</div>
  @if ($cards === [])<div class="empty">Pas encore de note, donc pas de bulletin.</div>@else
  <div class="wide"><table><thead><tr><th>Période</th><th>Classe</th><th class="num">Moyenne</th><th class="num">Rang</th><th>Mention</th><th>État</th><th><span class="sr">Actions</span></th></tr></thead><tbody>
  @foreach ($cards as $c)<tr><td><b>{{ \App\Services\StatisticsService::term($school, $c['term']) }}</b> <span class="mut sm">{{ $c['year'] }}</span></td><td>{{ $c['class'] }}</td><td class="num"><b>{{ number_format((float) $c['avg'], 2, ',', ' ') }}</b></td><td class="num">{{ $c['rank'] }} / {{ $c['ranked'] }}</td><td>{{ $c['mention'] }}</td>
    <td>@if (isset($c['publishedAt']))<span class="pill p-abonne">Publié</span>@else<span class="pill p-essai">Non publié</span>@endif</td><td class="num"><a class="btn out" target="_blank" href="{{ $export('pdf', ['annee' => $c['year'], 'periode' => $c['term']]) }}">Voir le bulletin</a></td></tr>@endforeach
  </tbody></table></div>@endif
</div>
@else
@php($sheet = $tab === 'notes' ? $grades : $absences['sheet'])
@if ($absences)<div class="grid g4" style="margin-bottom:18px">@foreach (['Absences' => 'total', 'Justifiées' => 'justified', 'Non justifiées' => 'unjustified', 'Retards' => 'late'] as $k => $v)<div class="card kpi"><small>{{ $k }}</small><b>{{ $absences['sum'][$v] }}</b></div>@endforeach</div>@endif
<div class="card"><div class="tablehead"><h2>{{ $tab === 'notes' ? 'Notes' : 'Absences et retards' }} <span class="mut sm">{{ $school->year }}</span></h2>@if ($sheet['rows'])<div class="row"><a class="btn gold" href="{{ $export('excel') }}">Excel</a><a class="btn out" target="_blank" href="{{ $export('pdf') }}">PDF / Imprimer</a></div>@endif</div>
  @if ($sheet['rows'] === [])<div class="empty">{{ $tab === 'notes' ? 'Aucune note cette année.' : 'Aucune absence cette année.' }}</div>@else
  <div class="wide"><table><thead><tr>@foreach ($sheet['head'] as $h)<th>{{ $h }}</th>@endforeach</tr></thead><tbody>@foreach ($sheet['rows'] as $row)<tr>@foreach ($row as $v)<td>{{ $show($v) }}</td>@endforeach</tr>@endforeach</tbody></table></div>@endif
</div>
@endif
@endsection
