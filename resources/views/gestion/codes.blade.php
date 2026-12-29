@extends('gestion.layout')
@section('title', 'Codes · '.$school->name)
@section('content')
@php
  $className = $classes->pluck('name', 'uid');
  $subjectName = $subjects->pluck('name', 'uid');
  $staffName = $staff->pluck('name', 'uid');
  $mine = $edited ? $courses->where('staff_uid', $edited->uid) : collect();
  $picked = old('subjects', $edited ? collect($edited->subject_uids)->merge($mine->pluck('subject_uid'))->unique()->all() : []);
@endphp
<style>
.pickline{display:flex;align-items:center;gap:10px;padding:9px 0;font-weight:600;cursor:pointer}.pickline input,.chips input{width:18px;height:18px;flex:none;padding:0}
.chips{display:flex;flex-wrap:wrap;gap:8px;padding:2px 0 12px 28px}.chips label{display:flex;align-items:center;gap:8px;border:1px solid var(--line);border-radius:12px;padding:8px 12px;cursor:pointer}
.code{font-weight:800;letter-spacing:.08em;font-variant-numeric:tabular-nums;white-space:nowrap}
.scroll{overflow-x:auto}
@media print{.side,.topbar,.back,.head,.noprint,.flash{display:none!important}.shell{display:block}main{padding:0}body{background:#fff}.card{box-shadow:none;border:0;padding:0}tr{break-inside:avoid}.class{break-before:page}}
.class h3{margin:18px 0 6px}
</style>
<a class="back" href="{{ route('gestion.ecoles') }}">‹ Écoles</a>
<div class="head"><div><h1>{{ $school->name }}</h1><p>Codes d'accès · année {{ $school->year }}</p></div></div>
<div class="noprint">@include('gestion._ecole_onglets')</div>

<div class="stack">
<div class="card noprint"><h2>Codes de tout l'établissement</h2>
  <p class="mut">Un clic prépare le code de chaque enseignant, élève et parent. Les codes déjà remis ne changent pas.{{ $missing ? ' Il manque '.$missing.' code(s).' : '' }}</p>
  <div class="row"><form method="post" action="{{ route('gestion.ecole.codes.generer', $school) }}">@csrf<button class="btn gold">Générer tous les codes</button></form>
  <button class="btn out" type="button" onclick="print()">Imprimer</button></div>
</div>

@include('gestion._envoi')

@foreach (['Administration' => $staff->reject->isTeacher(), 'Enseignants' => $staff->filter->isTeacher()] as $group => $list)
<div class="card" @if ($loop->first) id="personnel" @endif><h2>{{ $group }} <span class="mut sm">{{ $list->count() }}</span></h2>
  @if ($list->isEmpty())<div class="empty">Personne pour le moment.</div>@else
  <div class="scroll"><table><thead><tr><th>Nom</th><th>Matières et classes</th><th>Code</th><th class="noprint">Envoi</th><th class="noprint"></th></tr></thead><tbody>
  @foreach ($list as $t)
    @php($taught = $courses->where('staff_uid', $t->uid)->groupBy('subject_uid'))
    <tr><td><b>{{ $t->name }}</b><div class="mut sm">{{ $t->roleName() }}{{ $t->phone ? ' · '.$t->phone : '' }}{{ $t->email ? ' · '.$t->email : '' }}</div></td>
      <td>@forelse ($taught as $subject => $list)<div>{{ $subjectName[$subject] ?? 'Matière' }} : {{ $list->map(fn ($c) => $className[$c->class_uid] ?? null)->filter()->join(', ') }}</div>@empty<span class="mut">{{ $t->role === 'teacher' ? 'Aucune classe' : 'Tout l\'établissement' }}</span>@endforelse</td>
      <td><span class="code">{{ $t->invite_code ?? 'À générer' }}</span>@if ($t->account_id)<div class="mut sm noprint">Déjà connecté</div>@endif</td>
      <td class="noprint">@if ($t->disabled)<span class="pill p-expire">Désactivé</span>@else @include('gestion._etat_envoi', ['state' => $people[\App\Services\CodeDeliveryService::staffKey($t)]['state']]) @endif</td>
      <td class="num noprint"><div class="row" style="justify-content:flex-end">@if ($t->role === 'teacher' && $t->uid !== 'owner')<a class="btn out" href="{{ route('gestion.ecole.codes', [$school, 'enseignant' => $t->uid]) }}#enseignant">Modifier</a>@endif
        @include('gestion._acces', ['person' => $t])
        <form method="post" action="{{ route('gestion.ecole.codes.renouveler', [$school, $t->uid]) }}" onsubmit="return confirm(@js($t->account_id ? 'Son téléphone ne verra plus l\'école tant que le nouveau code n\'est pas entré. Continuer ?' : 'L\'ancien code ne marchera plus. Continuer ?'))">@csrf<button class="btn out">Nouveau code</button></form></div></td></tr>
  @endforeach
  </tbody></table></div>@endif
</div>
@endforeach

<div class="card" id="familles"><h2>Élèves et parents</h2>
  <form class="row noprint" method="get" action="{{ route('gestion.ecole.codes', $school) }}#familles" style="margin-bottom:14px">
    <select name="classe" aria-label="Classe" onchange="this.form.submit()"><option value="">Choisir une classe</option><option value="toutes" @selected($chosen === 'toutes')>Toutes les classes</option>@foreach ($classes as $c)<option value="{{ $c->uid }}" @selected($chosen === $c->uid)>{{ $c->name }}</option>@endforeach</select>
    <noscript><button class="btn out">Afficher</button></noscript>
  </form>
  @foreach ($shown as $c)
    @php($list = $students->get($c->uid) ?? collect())
    <section class="class"><h3>{{ $c->name }} <span class="mut sm">{{ $list->count() }} élève(s)</span></h3>
    @if ($list->isEmpty())<p class="mut sm">Aucun élève dans cette classe.</p>@else
    <div class="scroll"><table><thead><tr><th>Élève</th><th>Code élève</th><th>Parent</th><th>Code parent</th><th class="noprint">Envoi</th></tr></thead><tbody>
    @foreach ($list as $x)
      <tr><td><a href="{{ route('gestion.ecole.eleve', [$school, $x->uid, 'depuis' => 'codes']) }}"><b>{{ $x->fullName() }}</b></a></td><td><span class="code">{{ $x->student_code ?? 'À générer' }}</span></td>
        <td>{{ $x->parent_name ?? '—' }}<div class="mut sm">{{ collect([$x->parent_phone, $x->parent_email])->filter()->join(' · ') }}</div></td><td><span class="code">{{ $x->family_code ?? 'À générer' }}</span></td>
        <td class="noprint">@include('gestion._etat_envoi', ['state' => $people[\App\Services\CodeDeliveryService::familyKey($x)]['state']])</td></tr>
    @endforeach
    </tbody></table></div>@endif
    </section>
  @endforeach
</div>

<div class="card noprint" id="enseignant"><h2>{{ $edited ? 'Modifier '.$edited->name : 'Ajouter un enseignant' }} @if ($edited)<a href="{{ route('gestion.ecole.codes', $school) }}">Annuler</a>@endif</h2>
  @if ($subjects->isEmpty() || $classes->isEmpty())
    <p class="mut">{{ $classes->isEmpty() ? 'Cette école n\'a pas encore de classe.' : 'Cette école n\'a pas encore de matière.' }} <a href="{{ route('gestion.ecole.donnees', [$school, $classes->isEmpty() ? 'classes' : 'matieres']) }}">Ajouter</a></p>
  @else
  <form method="post" action="{{ route('gestion.ecole.codes.store', $school) }}">@csrf
    <input type="hidden" name="uid" value="{{ $edited?->uid }}">
    <div class="grid g2">
      <div><label class="f" for="name">Nom</label><input id="name" name="name" maxlength="60" required style="width:100%" value="{{ old('name', $edited?->name) }}"></div>
      <div><label class="f" for="phone">Téléphone (facultatif)</label><input id="phone" name="phone" type="tel" maxlength="30" style="width:100%" value="{{ old('phone', $edited?->phone) }}"></div>
      <div><label class="f" for="email">E-mail (facultatif)</label><input id="email" name="email" type="email" maxlength="120" style="width:100%" value="{{ old('email', $edited?->email) }}"></div>
    </div>
    <p style="margin:18px 0 4px"><b>Ses matières, puis ses classes</b> <span class="mut sm">Une classe déjà prise passera à cet enseignant, les notes restent.</span></p>
    @foreach ($subjects as $m)
      <div class="subject">
        <label class="pickline"><input type="checkbox" name="subjects[]" value="{{ $m->uid }}" @checked(in_array($m->uid, $picked))> {{ $m->name }}</label>
        <div class="chips" role="group" aria-label="Classes en {{ $m->name }}" @if (! in_array($m->uid, $picked)) hidden @endif>
          @foreach ($classes as $c)
            @php($course = $courses->first(fn ($x) => $x->class_uid === $c->uid && $x->subject_uid === $m->uid))
            <label><input type="checkbox" name="classes[{{ $m->uid }}][]" value="{{ $c->uid }}" @checked(in_array($c->uid, old('classes.'.$m->uid, $mine->where('subject_uid', $m->uid)->pluck('class_uid')->all())))> {{ $c->name }}
              @if ($course && $course->staff_uid !== $edited?->uid && isset($staffName[$course->staff_uid]))<span class="mut sm">déjà à {{ $staffName[$course->staff_uid] }}</span>@endif</label>
          @endforeach
        </div>
      </div>
    @endforeach
    <button class="btn gold" style="margin-top:12px">{{ $edited ? 'Enregistrer' : 'Générer le code' }}</button>
  </form>
  <script>document.querySelectorAll('.subject').forEach((s) => s.querySelector('.pickline input').addEventListener('change', (e) => { s.querySelector('.chips').hidden = !e.target.checked }))</script>
  @endif
</div>
</div>
@endsection
