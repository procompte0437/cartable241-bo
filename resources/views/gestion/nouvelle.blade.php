@extends('gestion.layout')
@section('title', 'Nouvelle école')
@section('content')
<a class="back" href="{{ route('gestion.ecoles') }}">‹ Écoles</a>
<div class="head"><div><h1>Nouvelle école</h1><p>Sans proviseur, elle est ajoutée à la liste et vous l'ouvrez plus tard.</p></div></div>
<div class="card" style="max-width:620px">
  <form method="post" action="{{ route('gestion.ecole.creer') }}">@csrf
    <label class="f" for="name">Nom de l'école</label><input style="width:100%" id="name" name="name" value="{{ old('name') }}" maxlength="80" required>
    <label class="f" style="margin-top:14px">Province et ville</label>@include('gestion._lieu', ['bare' => true])
    <div style="margin-top:14px">@include('gestion._type', ['id' => 'type'])</div>
    <label class="f" for="head" style="margin-top:14px">Nom du proviseur ou directeur (facultatif)</label><input style="width:100%" id="head" name="head" value="{{ old('head') }}" maxlength="60">
    <label class="f" for="phone" style="margin-top:14px">Son numéro de téléphone</label><input style="width:100%" id="phone" type="tel" name="phone" value="{{ old('phone') }}" maxlength="30">
    <div style="margin-top:18px"><button class="btn gold">Ajouter l'école</button></div>
  </form>
</div>
@endsection
