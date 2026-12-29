@extends('gestion.layout')
@section('title', 'Réglages')
@section('content')
<div class="head"><div><h1>Réglages</h1></div></div>
<div class="card" style="max-width:520px"><h2>Essai gratuit</h2>
  <form method="post" action="{{ route('gestion.reglages.store') }}">@csrf<label class="f" for="d">Durée pour toutes les écoles (jours)</label><div class="row"><input id="d" type="number" name="trial_days" value="{{ $globalDays }}" min="0" max="3650" required><button class="btn">Enregistrer</button></div></form>
  <p class="mut sm">Une école qui a sa propre durée n'est pas concernée. Les familles ne paient jamais.</p>
</div>
<div class="card" id="envoi" style="max-width:520px;margin-top:18px"><h2>Envoi des codes</h2>
  <p class="mut">Les SMS et les e-mails partent avec un compte <a href="https://www.brevo.com/fr/" target="_blank" rel="noopener">Brevo</a>. Les SMS se paient sur ce compte.</p>
  <form method="post" action="{{ route('gestion.reglages.envoi') }}">@csrf
    <label class="f" for="key">Clé Brevo {{ $brevo->ready() ? '(déjà enregistrée, laissez vide pour la garder)' : '(clé API)' }}</label><input id="key" type="password" name="key" maxlength="255" autocomplete="off" style="width:100%" @required(! $brevo->ready())>
    <label class="f" for="sender" style="margin-top:14px">Nom affiché sur les SMS (11 lettres au plus)</label><input id="sender" name="sender" maxlength="11" required style="width:100%" value="{{ old('sender', $brevo->sender()) }}">
    <label class="f" for="mail_from" style="margin-top:14px">Adresse qui envoie les e-mails (à valider dans Brevo)</label><input id="mail_from" type="email" name="mail_from" maxlength="120" required style="width:100%" value="{{ old('mail_from', $brevo->mailFrom()) }}">
    <button class="btn" style="margin-top:14px">Enregistrer</button>
  </form>
  @if ($brevo->ready())
  <form method="post" action="{{ route('gestion.reglages.essai') }}" style="margin-top:20px">@csrf<label class="f" for="to">Faire un essai : votre numéro ou votre e-mail</label><div class="row"><input id="to" name="to" maxlength="120" required value="{{ old('to') }}"><button class="btn out">Envoyer l'essai</button></div></form>
  @endif
</div>
@endsection
