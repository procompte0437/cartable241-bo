<div class="head"><div><div class="eyebrow">Configuration</div><h1>Référentiels</h1></div>{{ $slot ?? '' }}</div>
<nav class="tabs" aria-label="Référentiels">
  @foreach (['referentiels' => 'Provinces', 'referentiels.classes' => 'Classes', 'referentiels.comptes' => 'Comptes', 'referentiels.ecoles' => 'Écoles'] as $name => $label)
    <a href="{{ route('gestion.'.$name) }}" @if (request()->routeIs('gestion.'.$name)) class="on" aria-current="page" @endif>{{ $label }}</a>
  @endforeach
</nav>
