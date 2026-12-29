@extends('gestion.layout')
@section('title', 'Référentiels')
@section('content')
@include('gestion._onglets')
<div class="grid refs">
  <div class="card"><h2>Provinces <span class="mut sm">{{ $provinces->count() }}</span></h2>
    <nav class="reflist" aria-label="Provinces">
      @foreach ($provinces as $p)
        <a class="{{ $p->is($current) ? 'on' : '' }}" href="{{ route('gestion.referentiels', ['province' => $p->id]) }}" @if ($p->is($current)) aria-current="true" @endif><span>{{ $p->name }}</span><small>{{ $p->cities->count() }} ville(s)</small></a>
      @endforeach
    </nav>
    <form method="post" action="{{ route('gestion.provinces.store') }}" style="margin-top:16px">@csrf
      <label class="f" for="np">Nouvelle province</label><div class="row"><input id="np" name="name" maxlength="60" required><button class="btn">Ajouter</button></div>
    </form>
  </div>
  @if ($current)
  <div class="stack">
    <div class="card"><h2>Villes de la province {{ $current->name }} <span class="mut sm">{{ $current->cities->count() }}</span></h2>
      <form method="post" action="{{ route('gestion.villes.store', $current) }}">@csrf
        <label class="f" for="nv">Nouvelle ville</label><div class="row"><input id="nv" name="name" maxlength="60" required><button class="btn gold">Ajouter</button></div>
      </form>
      @if ($current->cities->isEmpty())<div class="empty">Aucune ville dans cette province.</div>@else
      <table style="margin-top:12px">
        <thead><tr><th>Ville</th><th>Écoles</th><th><span class="sr">Actions</span></th></tr></thead>
        <tbody>
        @foreach ($current->cities as $c)
          <tr>
            <td><b>{{ $c->name }}</b></td>
            <td>@if ($c->schools_count)<a href="{{ route('gestion.referentiels.ecoles', ['province' => $current->id, 'ville' => $c->id]) }}">{{ $c->schools_count }}</a>@else<span class="mut">0</span>@endif</td>
            <td class="acts"><div>@include('gestion._actions', ['dialog' => 'ville', 'label' => $c->name, 'update' => route('gestion.villes.update', $c),
              'fill' => ['name' => $c->name, 'province_id' => $c->province_id], 'delete' => $c->schools_count ? null : route('gestion.villes.destroy', $c), 'ask' => 'Supprimer '.$c->name.' ?'])</div></td>
          </tr>
        @endforeach
        </tbody>
      </table>
      @endif
    </div>
    <div class="card"><h2>Province {{ $current->name }}</h2>
      <form method="post" action="{{ route('gestion.provinces.update', $current) }}">@csrf @method('put')
        <label class="f" for="rp">Nom</label><div class="row"><input id="rp" name="name" value="{{ $current->name }}" maxlength="60" required><button class="btn out">Renommer</button></div>
      </form>
      @if ($current->cities->isEmpty())
      <form method="post" action="{{ route('gestion.provinces.destroy', $current) }}" onsubmit="return confirm('Supprimer cette province ?')" style="margin-top:12px">@csrf @method('delete')<button class="btn bad">Supprimer la province</button></form>
      @else<p class="mut sm">Une province ne peut être supprimée que si elle ne contient plus de ville.</p>@endif
    </div>
  </div>
  @else
  <div class="card"><div class="empty">Ajoutez une première province, ou lancez « php artisan db:seed » pour charger celles du Gabon.</div></div>
  @endif
</div>
<dialog id="ville"><form method="post">@csrf @method('put')
  <h2>Modifier la ville</h2>
  <label class="f" for="v-name">Nom</label><input id="v-name" name="name" maxlength="60" required>
  <label class="f" for="v-province">Province</label><select id="v-province" name="province_id" required>@foreach ($provinces as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select>
  <div class="row end"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Enregistrer</button></div>
</form></dialog>
@endsection
