@extends('gestion.layout')
@section('title', $school->name)
@section('content')
@php
  $add = route('gestion.ecole.donnees.ajouter', [$school, $table]);
  $button = ['classes' => 'Nouvelle classe', 'eleves' => 'Nouvel élève', 'personnel' => ['enseignants' => 'Nouvel enseignant', 'administration' => 'Nouveau membre de l\'administration'][$group] ?? 'Nouvelle personne', 'matieres' => 'Nouvelle matière', 'cours' => 'Matière dans une classe'][$table];
  $blank = ['classes' => ['name' => ''], 'matieres' => ['name' => ''], 'cours' => ['class_uid' => $chosen?->uid, 'subject_uid' => '', 'staff_uid' => '', 'coef' => '1'],
    'personnel' => ['name' => '', 'role' => $group === 'administration' ? 'censeur' : 'teacher', 'phone' => '', 'email' => ''],
    'eleves' => array_fill_keys(['last_name', 'first_name', 'sex', 'birth_date', 'birth_place', 'matricule', 'parent_name', 'parent_phone', 'parent_email'], '') + ['class_uid' => $chosen?->uid, 'famille' => false]][$table];
  $blocked = match (true) { $table === 'eleves' && $classes->isEmpty() => 'classes', $table === 'cours' && $classes->isEmpty() => 'classes', $table === 'cours' && $subjects->isEmpty() => 'matieres', default => null };
  $decimal = fn ($n) => str_replace('.', ',', (string) (float) $n);
@endphp
@if ($chosen && in_array($table, ['eleves', 'cours']))<a class="back" href="{{ route('gestion.ecole.donnees', [$school, 'classes']) }}">‹ Classes</a>@else<a class="back" href="{{ route('gestion.ecoles') }}">‹ Écoles</a>@endif
<div class="head"><div><h1>{{ $school->name }}</h1><p id="nombre" aria-live="polite">{{ $rows->total() }} {{ Str::plural(\App\Http\Controllers\Gestion\SchoolDataController::TABLES[$table], $rows->total() < 2 ? 1 : 2) }}{{ $table === 'cours' && $chosen ? ' en '.$chosen->name : '' }}</p></div>
  <div class="row">@if ($table === 'eleves')<a class="btn out" href="{{ route('gestion.ecole.eleves', $school) }}">Importer une liste</a>@endif
  @if ($missing->isNotEmpty())<button class="btn out" type="button" data-open="proposees">Classes proposées</button>@endif
  @unless ($blocked)<button class="btn gold" type="button" data-open="ligne" data-action="{{ $add }}" data-title="{{ $button }}" data-show="new role" data-fill="{{ json_encode(['_method' => 'post', 'ligne' => '', 'groupes' => 'new role'] + $blank) }}">+ {{ $button }}</button>@endunless</div></div>
@include('gestion._ecole_onglets')
@if ($blocked)<div class="card"><div class="empty">Ajoutez d'abord une {{ $blocked === 'classes' ? 'classe' : 'matière' }}. <a href="{{ route('gestion.ecole.donnees', [$school, $blocked]) }}">Ajouter</a></div></div>@endif
<form class="filters" method="get" data-live>
  @if ($table !== 'cours')<div class="search"><svg class="i" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input type="search" name="q" value="{{ $q }}" aria-label="Rechercher" placeholder="{{ $table === 'eleves' ? 'Élève, matricule ou parent…' : 'Rechercher…' }}" autocomplete="off"></div>@endif
  @if (in_array($table, ['eleves', 'cours']))<select name="classe" aria-label="Classe"><option value="">Toutes les classes</option>@foreach ($classes as $c)<option value="{{ $c->uid }}" @selected($c->is($chosen))>{{ $c->name }}</option>@endforeach</select>@endif
  @if ($table === 'personnel')<select name="groupe" aria-label="Personnel"><option value="">Tout le personnel</option>@foreach (\App\Http\Controllers\Gestion\SchoolDataController::GROUPS as $key => $name)<option value="{{ $key }}" @selected($group === $key)>{{ $name }} ({{ $groupSizes[$key] ?? 0 }})</option>@endforeach</select>@endif
  <noscript><button class="btn">Rechercher</button></noscript>
</form>
<div id="resultats">
<div class="card" style="padding:4px 8px">
@if ($rows->isEmpty())<div class="empty">Rien à afficher.</div>@else
<table>
  <thead><tr>@foreach (['classes' => ['Classe', 'Élèves', 'Matières'], 'eleves' => ['Élève', 'Classe', 'Parent'], 'personnel' => ['Nom', 'Fonction', 'Classes'], 'matieres' => ['Matière', 'Classes'], 'cours' => ['Matière', 'Classe', 'Enseignant', 'Coefficient']][$table] as $i => $title)<th @class(['hide-md' => $table === 'personnel' && $i === 2])>{{ $title }}</th>@endforeach<th><span class="sr">Actions</span></th></tr></thead>
  <tbody>
  @foreach ($rows as $x)
    @php
      $url = fn (string $action) => route('gestion.ecole.donnees.'.$action, [$school, $table, $x->uid]);
      $label = $table === 'eleves' ? $x->fullName() : ($table === 'cours' ? ($subjectNames[$x->subject_uid] ?? 'Matière').' en '.($classNames[$x->class_uid] ?? '—') : $x->name);
      $groups = $table === 'eleves' && $x->parent_key ? 'family' : ($table === 'personnel' && $x->uid !== 'owner' ? 'role' : '');
      $taught = $table === 'personnel' ? $courses->where('staff_uid', $x->uid)->pluck('class_uid')->unique()->map(fn ($c) => $classNames[$c] ?? null)->filter() : null;
    @endphp
    @if ($table === 'personnel' && ($loop->first || $rows[$loop->index - 1]->isTeacher() !== $x->isTeacher()))<tr class="group"><th colspan="4" scope="rowgroup">{{ $x->isTeacher() ? 'Enseignants' : 'Administration' }}</th></tr>@endif
    <tr @class(['link' => in_array($table, ['classes', 'eleves']), 'off' => $table === 'personnel' && $x->disabled])>
    @switch($table)
      @case('classes')
        <td><a href="{{ route('gestion.ecole.donnees', [$school, 'eleves', 'classe' => $x->uid]) }}" style="text-decoration:none"><b>{{ $x->name }}</b></a></td><td>{{ $students[$x->uid] ?? 0 }} <span class="mut sm">élève(s)</span></td><td class="hide-sm">{{ $courses->where('class_uid', $x->uid)->count() }}</td>
        @break
      @case('eleves')
        <td><a href="{{ route('gestion.ecole.eleve', [$school, $x->uid]) }}" style="text-decoration:none"><b>{{ $label }}</b></a>@if ($x->matricule)<div class="mut sm">{{ $x->matricule }}</div>@endif</td><td>{{ $classNames[$x->class_uid] ?? 'Sans classe' }}</td><td class="hide-sm">{{ $x->parent_name ?? '—' }}<div class="mut sm">{{ $x->parent_phone }}</div></td>
        @break
      @case('personnel')
        <td><b>{{ $x->name }}</b><div class="mut sm">{{ collect([$x->phone, $x->email])->filter()->join(' · ') }}</div></td><td>{{ $x->roleName() }}@if ($x->disabled) <span class="pill p-expire">Désactivé</span>@endif</td><td class="hide-md mut sm">{{ $taught->join(', ') ?: '—' }}</td>
        @break
      @case('matieres')
        <td><b>{{ $x->name }}</b></td><td>{{ $courses->where('subject_uid', $x->uid)->count() }} <span class="mut sm">classe(s)</span></td>
        @break
      @case('cours')
        <td><b>{{ $subjectNames[$x->subject_uid] ?? '—' }}</b></td><td>{{ $classNames[$x->class_uid] ?? '—' }}</td><td>{{ $staffNames[$x->staff_uid] ?? 'Sans enseignant' }}</td><td class="hide-sm">{{ $decimal($x->coef) }}</td>
    @endswitch
      <td class="acts"><div>
        @if ($table === 'classes')<a class="btn out" href="{{ route('gestion.ecole.donnees', [$school, 'cours', 'classe' => $x->uid]) }}" aria-label="Matières de {{ $x->name }}">Matières</a>@endif
        @if ($table === 'personnel' && $x->role === 'teacher')<a class="btn out" href="{{ route('gestion.ecole.codes', [$school, 'enseignant' => $x->uid]) }}#enseignant" aria-label="Matières et classes de {{ $x->name }}">Ses classes</a>@endif
        @includeWhen($table === 'personnel', 'gestion._acces', ['person' => $x])
        @include('gestion._actions', ['dialog' => 'ligne', 'label' => $label, 'update' => $url('modifier'), 'title' => 'Modifier '.$label,
          'show' => $groups,
          'fill' => ['_method' => 'put', 'ligne' => $x->uid, 'groupes' => $groups] + ($table === 'cours' ? ['staff_uid' => $x->staff_uid, 'coef' => $decimal($x->coef)] : ($table === 'eleves' ? ['famille' => true] : []) + $x->only(array_diff(array_keys($blank), ['famille']))),
          'delete' => $table === 'personnel' && $x->uid === 'owner' ? null : $url('supprimer'),
          'ask' => 'Supprimer '.$label.' ? '.match ($table) { 'eleves' => 'Ses notes, ses absences et ses informations seront effacées définitivement.', 'personnel' => 'Cette personne n\'aura plus accès à l\'école. Les notes restent.', default => 'On ne pourra pas revenir en arrière.' }])
      </div></td></tr>
  @endforeach
  </tbody>
</table>@endif
</div>
@include('gestion._pages', ['pages' => $rows])
</div>
@include('gestion._recherche')
@includeWhen($missing->isNotEmpty(), 'gestion._classes_proposees')

<dialog id="ligne"><form method="post">@csrf<input type="hidden" name="_method" value="post"><input type="hidden" name="ligne"><input type="hidden" name="groupes">
  <h2>{{ $button }}</h2>
  @switch($table)
    @case('classes')
      <label class="f" for="l-name">Nom de la classe</label><input id="l-name" name="name" maxlength="40" placeholder="Ex : 4e C" required>
      @break
    @case('matieres')
      <label class="f" for="l-name">Nom de la matière</label><input id="l-name" name="name" maxlength="60" required>
      @break
    @case('cours')
      <fieldset data-only="new"><label class="f" for="l-class">Classe</label><select id="l-class" name="class_uid" required><option value="">Choisir…</option>@foreach ($classes as $c)<option value="{{ $c->uid }}">{{ $c->name }}</option>@endforeach</select>
      <label class="f" for="l-subject">Matière</label><select id="l-subject" name="subject_uid" required><option value="">Choisir…</option>@foreach ($subjects as $m)<option value="{{ $m->uid }}">{{ $m->name }}</option>@endforeach</select></fieldset>
      <label class="f" for="l-staff">Enseignant</label><select id="l-staff" name="staff_uid"><option value="">Pas encore</option>@foreach ($staff as $t)<option value="{{ $t->uid }}">{{ $t->name }}{{ $t->disabled ? ' (désactivé)' : '' }}</option>@endforeach</select>
      <label class="f" for="l-coef">Coefficient</label><input id="l-coef" name="coef" inputmode="decimal" required>
      @break
    @case('personnel')
      <label class="f" for="l-name">Nom</label><input id="l-name" name="name" maxlength="60" required>
      <fieldset data-only="role"><label class="f" for="l-role">Fonction</label><select id="l-role" name="role" required>@foreach (\App\Http\Controllers\Gestion\SchoolDataController::ROLES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></fieldset>
      <label class="f" for="l-phone">Téléphone (facultatif)</label><input id="l-phone" type="tel" name="phone" maxlength="30">
      <label class="f" for="l-email">E-mail (facultatif)</label><input id="l-email" type="email" name="email" maxlength="120">
      @break
    @case('eleves')
      <div class="two">
        <div><label class="f" for="l-last">Nom</label><input id="l-last" name="last_name" maxlength="60" required></div>
        <div><label class="f" for="l-first">Prénom</label><input id="l-first" name="first_name" maxlength="60"></div>
        <div><label class="f" for="l-class">Classe</label><select id="l-class" name="class_uid" required><option value="">Choisir…</option>@foreach ($classes as $c)<option value="{{ $c->uid }}">{{ $c->name }}</option>@endforeach</select></div>
        <div><label class="f" for="l-sex">Sexe</label><select id="l-sex" name="sex"><option value="">Non précisé</option><option value="F">Fille</option><option value="M">Garçon</option></select></div>
        <div><label class="f" for="l-birth">Date de naissance</label><input id="l-birth" type="date" name="birth_date" max="{{ now()->format('Y-m-d') }}"></div>
        <div><label class="f" for="l-place">Lieu de naissance</label><input id="l-place" name="birth_place" maxlength="60"></div>
        <div><label class="f" for="l-mat">Matricule</label><input id="l-mat" name="matricule" maxlength="30"></div>
        <div><label class="f" for="l-pname">Nom du parent</label><input id="l-pname" name="parent_name" maxlength="60"></div>
        <div><label class="f" for="l-pphone">Téléphone du parent</label><input id="l-pphone" type="tel" name="parent_phone" maxlength="30"></div>
        <div><label class="f" for="l-pmail">E-mail du parent</label><input id="l-pmail" type="email" name="parent_email" maxlength="120"></div>
      </div>
      <fieldset data-only="family"><label class="check"><input type="checkbox" name="famille" value="1"> Si le numéro change, le changer aussi pour ses frères et sœurs</label></fieldset>
  @endswitch
  <div class="row end"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Enregistrer</button></div>
</form></dialog>
@if (is_string(old('groupes')))
{{-- Refusé : le formulaire se rouvre avec ce qui était écrit. --}}
<button type="button" hidden id="reprise" data-open="ligne" data-title="{{ old('ligne') ? 'Modifier' : $button }}" data-show="{{ old('groupes') }}"
  data-action="{{ old('ligne') ? route('gestion.ecole.donnees.modifier', [$school, $table, old('ligne')]) : $add }}" data-fill="{{ json_encode(collect(old())->except('_token')) }}"></button>
<script>addEventListener('DOMContentLoaded', () => { document.getElementById('reprise').click() })</script>
@endif
@endsection
