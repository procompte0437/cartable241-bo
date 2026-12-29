@extends('gestion.layout')
@section('title', $account->name)
@section('content')
<a class="back" href="{{ route('gestion.comptes') }}">‹ Comptes</a>
@if (session('newCode'))<div class="flash code"><span>Nouveau code, affiché une seule fois :</span><b>{{ session('newCode') }}</b></div>@endif
<div class="head"><div><h1>{{ $account->name }}</h1><p>{{ $account->phone ?? 'Connexion par code' }} · inscrit le {{ $account->created_at->translatedFormat('d F Y') }}{{ $account->blocked ? ' · suspendu' : '' }}</p></div></div>
<div class="grid g2">
  <div class="card"><h2>Rattachements</h2>
    <table><tbody>
    @foreach ($staff as $s)<tr class="link"><td><a href="{{ route('gestion.ecole', $s->school) }}">{{ $s->school->name }}</a></td><td class="num mut">{{ $s->roleName() }}</td></tr>@endforeach
    <tr><td>Élèves suivis (famille)</td><td class="num">{{ $account->links_count }}</td></tr>
    </tbody></table>
  </div>
  <div class="card"><h2>Appareils</h2>
    @if ($tokens->isEmpty())<p class="mut">Aucun appareil connecté.</p>@endif
    <table><tbody>@foreach ($tokens as $t)<tr><td>{{ $t->device ?: 'Appareil' }}</td><td class="num mut sm">{{ $t->last_used_at?->diffForHumans() }}</td></tr>@endforeach</tbody></table>
  </div>
</div>
<div class="card" style="margin-top:18px"><h2>Dépannage</h2><p class="mut sm">{{ $account->phone ? 'Un nouveau code déconnecte tous les appareils. Vérifiez l\'identité de la personne avant de le lui donner.' : 'Le code de cette personne se change dans les codes de son école.' }}</p><div class="row">
  @if ($account->phone)<form method="post" action="{{ route('gestion.compte.code', $account) }}" onsubmit="return confirm('Remplacer le code de ce compte ?')">@csrf<button class="btn">Nouveau code</button></form>@endif
  <form method="post" action="{{ route('gestion.compte.appareils', $account) }}">@csrf<button class="btn out">Déconnecter les appareils</button></form>
  <form method="post" action="{{ route('gestion.compte.suspendre', $account) }}" onsubmit="return confirm('Confirmer ?')">@csrf<button class="btn bad">{{ $account->blocked ? 'Réactiver' : 'Suspendre' }}</button></form>
</div></div>
@endsection
