@extends('gestion.layout')
@section('title', 'Classes proposées')
@section('content')
@include('gestion._onglets')
<div class="grid refs">
  <div class="card"><h2>Niveaux <span class="mut sm">{{ $levels->count() }}</span></h2>
    <nav class="reflist" aria-label="Niveaux">
      @foreach ($levels->groupBy('cycle') as $cycle => $list)
        <div class="eyebrow" style="margin:12px 12px 4px">{{ \App\Models\Level::CYCLES[$cycle] ?? $cycle }}</div>
        @foreach ($list as $l)
          <a class="{{ $l->is($current) ? 'on' : '' }}" href="{{ route('gestion.referentiels.classes', ['niveau' => $l->id]) }}" @if ($l->is($current)) aria-current="true" @endif><span>{{ $l->name }}</span><small>{{ $l->classes->count() }} classe(s)</small></a>
        @endforeach
      @endforeach
    </nav>
    <form method="post" action="{{ route('gestion.niveaux.store') }}" style="margin-top:16px">@csrf
      <label class="f" for="nn">Nouveau niveau</label><div class="row"><input id="nn" name="name" maxlength="30" required>
        <select name="cycle" aria-label="Collège ou lycée">@foreach (\App\Models\Level::CYCLES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select><button class="btn">Ajouter</button></div>
    </form>
  </div>
  @if ($current)
  <div class="card"><h2>Classes de {{ $current->name }}
      <span class="row">@include('gestion._actions', ['dialog' => 'niveau', 'label' => $current->name, 'update' => route('gestion.niveaux.update', $current),
        'fill' => $current->only(['name', 'cycle', 'position']), 'delete' => route('gestion.niveaux.destroy', $current), 'ask' => 'Supprimer le niveau '.$current->name.' et ses classes proposées ? Les écoles gardent leurs classes.'])</span></h2>
    <form method="post" action="{{ route('gestion.niveaux.classes.store', $current) }}">@csrf<input type="hidden" name="automatic" value="1">
      <label class="f" for="nc">Nouvelle classe</label><div class="row"><input id="nc" name="name" maxlength="40" placeholder="Ex : {{ $current->name }} E" required><button class="btn gold">Ajouter</button></div>
    </form>
    @if ($current->classes->isEmpty())<div class="empty">Aucune classe à ce niveau.</div>@else
    <table style="margin-top:12px">
      <thead><tr><th>Classe</th><th>À l'ouverture d'une école</th><th><span class="sr">Actions</span></th></tr></thead>
      <tbody>
      @foreach ($current->classes as $c)
        <tr><td><b>{{ $c->name }}</b></td><td>@if ($c->automatic)<span class="pill p-abonne">Créée d'office</span>@else<span class="pill p-repertoire">Proposée</span>@endif</td>
          <td class="acts"><div>@include('gestion._actions', ['dialog' => 'classe', 'label' => $c->name, 'update' => route('gestion.classes-proposees.update', $c), 'fill' => $c->only(['name', 'automatic']),
            'delete' => route('gestion.classes-proposees.destroy', $c), 'ask' => 'Supprimer '.$c->name.' de la liste ? Les écoles gardent leurs classes.'])</div></td></tr>
      @endforeach
      </tbody>
    </table>@endif
  </div>
  @else
  <div class="card"><div class="empty">Ajoutez un premier niveau.</div></div>
  @endif
</div>
<dialog id="niveau"><form method="post">@csrf @method('put')
  <h2>Modifier le niveau</h2>
  <label class="f" for="l-name">Nom</label><input id="l-name" name="name" maxlength="30" required>
  <label class="f" for="l-cycle">Collège ou lycée</label><select id="l-cycle" name="cycle">@foreach (\App\Models\Level::CYCLES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
  <label class="f" for="l-pos">Rang dans la liste</label><input id="l-pos" type="number" name="position" min="1" max="999" required>
  <div class="row end"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Enregistrer</button></div>
</form></dialog>
<dialog id="classe"><form method="post">@csrf @method('put')
  <h2>Modifier la classe</h2>
  <label class="f" for="c-name">Nom</label><input id="c-name" name="name" maxlength="40" required>
  <label class="check"><input type="checkbox" name="automatic" value="1"> Créer cette classe dès l'ouverture d'une école</label>
  <div class="row end"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Enregistrer</button></div>
</form></dialog>
@endsection
