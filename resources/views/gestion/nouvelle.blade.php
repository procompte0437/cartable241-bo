@extends('gestion.layout')
@section('title', 'Nouvelle école')
@section('content')
<a class="back" href="{{ route('gestion.ecoles') }}">‹ Écoles</a>
<div class="head"><div><h1>Nouvelle école</h1><p>Seulement si elle n'est pas déjà dans la liste des écoles.</p></div></div>
<div class="card" style="max-width:620px">
  <form method="post" action="{{ route('gestion.ecole.creer') }}">@csrf
    <label class="f" for="name">Nom de l'école</label><input style="width:100%" id="name" name="name" value="{{ old('name') }}" maxlength="80" required>
    <label class="f" style="margin-top:14px">Province et ville</label>@include('gestion._lieu', ['bare' => true])
    <label class="f" for="head" style="margin-top:14px">Nom du proviseur ou directeur</label><input style="width:100%" id="head" name="head" value="{{ old('head') }}" maxlength="60" required>
    <label class="f" for="phone" style="margin-top:14px">Son numéro de téléphone</label><input style="width:100%" id="phone" type="tel" name="phone" value="{{ old('phone') }}" maxlength="30" required>
    <div style="margin-top:18px"><button class="btn gold">Générer son code</button></div>
  </form>
</div>
@endsection
