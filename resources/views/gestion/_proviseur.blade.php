{{-- Compte du proviseur : à créer, en attente de connexion, ou connecté. --}}
@php($head = $staff->firstWhere('uid', 'owner'))
@if (! $head?->account)
<div class="card" style="margin-bottom:18px"><h2>Compte du proviseur ou directeur</h2>
  @if ($head)
    <p>Code à lui remettre : <b style="font-size:20px;letter-spacing:.06em">{{ $head->invite_code }}</b></p>
    <p class="mut sm">Dans Cartable241, il touche « Se connecter » et entre ce code.</p>
  @else
    <p class="mut sm">Vous créez son compte ici. Il n'aura que son code à entrer dans l'application.</p>
  @endif
  <form method="post" action="{{ route('gestion.ecole.proviseur', $school) }}">@csrf
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr));align-items:end">
      <div><label class="f" for="head">Nom</label><input id="head" style="width:100%" name="head" value="{{ old('head', $head?->name) }}" maxlength="60" required></div>
      <div><label class="f" for="head-phone">Téléphone</label><input id="head-phone" style="width:100%" type="tel" name="phone" value="{{ old('phone', $head?->phone) }}" maxlength="30" required></div>
      <div><button class="btn {{ $head ? 'out' : 'gold' }}">{{ $head ? 'Corriger' : 'Générer son code' }}</button></div>
    </div>
  </form>
</div>
@endif
