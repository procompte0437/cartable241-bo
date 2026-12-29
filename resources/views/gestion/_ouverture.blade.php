{{-- Ouvrir ou fermer une école. Jamais ouverte, elle a d'abord besoin de son proviseur. --}}
@if ($school->inDirectory() && ! $school->blocked)
<button class="btn gold" type="button" aria-label="Ouvrir {{ $school->name }}" data-open="ouvrir" data-action="{{ route('gestion.ecole.proviseur', $school) }}" data-title="Ouvrir {{ $school->name }}">Ouvrir</button>
@else
<form method="post" action="{{ route('gestion.ecole.ouverture', $school) }}" @unless ($school->blocked) data-ask="Fermer {{ $school->name }} ? Plus personne ne pourra y entrer. Rien n'est effacé." @endunless>@csrf<input type="hidden" name="open" value="{{ $school->blocked ? 1 : 0 }}"><button class="btn {{ $school->blocked ? 'gold' : 'out' }}" aria-label="{{ $school->blocked ? 'Ouvrir' : 'Fermer' }} {{ $school->name }}">{{ $school->blocked ? 'Ouvrir' : 'Fermer' }}</button></form>
@endif
