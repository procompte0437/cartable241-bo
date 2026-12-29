@extends('gestion.layout')
@section('title', 'Comptes')
@section('content')
<div class="head"><div><div class="eyebrow">Dépannage</div><h1>Comptes</h1><p>{{ $accounts->total() }} compte(s)</p></div></div>
<form class="filters" method="get"><div class="search"><svg class="i" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input type="search" name="q" value="{{ $q }}" aria-label="Rechercher" placeholder="Numéro ou nom…"></div><button class="btn">Rechercher</button></form>
<div class="card" style="padding:4px 8px">
  @if ($accounts->isEmpty())<div class="empty">Aucun compte ne correspond.</div>@else
  <table><thead><tr><th>Compte</th><th>Rattachements</th><th class="hide-sm">Dernière synchro</th></tr></thead><tbody>
  @foreach ($accounts as $account)
    <tr class="link"><td><a href="{{ route('gestion.compte', $account) }}" style="text-decoration:none"><b>{{ $account->name }}</b></a><div class="mut sm">{{ $account->phone ?? 'Connexion par code' }}{{ $account->blocked ? ' · suspendu' : '' }}</div></td>
    <td class="sm">{{ $account->staff_count }} école(s) · {{ $account->links_count }} élève(s)</td><td class="hide-sm mut sm">{{ $account->last_sync_at?->diffForHumans() ?? 'jamais' }}</td></tr>
  @endforeach
  </tbody></table>@endif
</div>
@include('gestion._pages', ['pages' => $accounts])
@endsection
