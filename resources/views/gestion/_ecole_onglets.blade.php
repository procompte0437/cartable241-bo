@unless ($school->inDirectory())
<nav class="tabs" aria-label="{{ $school->name }}">
  @foreach (['' => 'Résumé', 'classes' => 'Classes', 'eleves' => 'Élèves', 'personnel' => 'Personnel', 'matieres' => 'Matières', 'codes' => 'Codes d\'accès'] as $key => $label)
    @php($on = $key === (request()->routeIs('gestion.ecole.codes') ? 'codes' : (($table ?? '') === 'cours' ? 'classes' : $table ?? '')))
    <a href="{{ match ($key) { '' => route('gestion.ecole', $school), 'codes' => route('gestion.ecole.codes', $school), default => route('gestion.ecole.donnees', [$school, $key]) } }}" @if ($on) class="on" aria-current="page" @endif>{{ $label }}</a>
  @endforeach
</nav>
@endunless
