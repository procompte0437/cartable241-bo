{{-- Envoi des codes : qui a reçu, qui attend, qui n'a ni téléphone ni e-mail. --}}
@php
  $by = $people->groupBy('state');
  $n = fn (string $state) => ($by[$state] ?? collect())->count();
  $keys = fn (string $state) => ($by[$state] ?? collect())->pluck('key')->all();
  $sms = fn (string $state, string $channel) => ($by[$state] ?? collect())->filter(fn ($p) => in_array($p['channels'][$channel]['state'] ?? null, ['todo', 'failed'], true))->count();
  $ask = fn (string $state) => 'Envoyer '.$sms($state, 'sms').' SMS et '.$sms($state, 'mail').' e-mail(s) ? Les SMS sont payants : un long message peut compter pour deux.';
@endphp
<style>
.sends{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px}
#contact{margin:auto}dialog{border:0;border-radius:18px;padding:24px;width:min(420px,calc(100vw - 32px));box-shadow:0 30px 80px -20px rgba(14,35,64,.5);color:var(--ink)}dialog::backdrop{background:rgba(14,35,64,.45)}dialog h2{margin:0 0 4px}
</style>
<div class="card noprint" id="envoi"><h2>Envoyer les codes</h2>
  <p class="mut">Chacun reçoit son code par SMS, et par e-mail s'il en a un. Le parent reçoit aussi le code de chaque enfant.</p>
  <div class="sends">
    @if ($n('received'))<span class="pill p-abonne">{{ $n('received') }} reçu(s)</span>@endif
    @if ($n('waiting'))<span class="pill p-essai">{{ $n('waiting') }} en attente de confirmation</span>@endif
    @if ($n('todo'))<span class="pill p-repertoire">{{ $n('todo') }} à envoyer</span>@endif
    @if ($n('failed'))<span class="pill p-expire">{{ $n('failed') }} non reçu(s)</span>@endif
    @if ($n('missing'))<span class="pill p-expire">{{ $n('missing') }} sans téléphone ni e-mail</span>@endif
  </div>
  @if (! $canSend)
    <p><b>L'envoi n'est pas encore activé.</b> <a href="{{ route('gestion.reglages') }}#envoi">Ajouter la clé Brevo dans « Réglages »</a></p>
  @else
  <div class="row">
    @if ($n('todo'))<button class="btn gold" type="button" data-send="{{ json_encode($keys('todo')) }}" data-ask="{{ $ask('todo') }}">Envoyer les codes ({{ $n('todo') }})</button>@endif
    @if ($n('failed'))<button class="btn out" type="button" data-send="{{ json_encode($keys('failed')) }}" data-ask="{{ $ask('failed') }}">Renvoyer aux non reçus ({{ $n('failed') }})</button>@endif
    @if ($n('waiting') || $n('failed'))<button class="btn out" type="button" data-check="{{ json_encode([...$keys('waiting'), ...$keys('failed')]) }}">Actualiser</button>@endif
  </div>
  @endif
  <p id="send-info" role="status" style="font-weight:600" hidden></p>

  @foreach (['failed' => 'N\'ont pas reçu', 'missing' => 'Ni téléphone ni e-mail'] as $state => $title)
    @if ($n($state))
    <details open style="margin-top:16px"><summary style="cursor:pointer;font-weight:700">{{ $title }} ({{ $n($state) }})</summary>
      <div class="scroll" style="max-height:420px;overflow-y:auto"><table><tbody>
      @foreach ($by[$state] as $p)
        <tr><td><b>{{ $p['name'] }}</b>@if ($p['detail'] !== $p['name'])<div class="mut sm">{{ $p['detail'] }}</div>@endif</td>
          <td class="sm">@if ($p['phone'] || $p['email']){{ collect([$p['phone'], $p['email']])->filter()->join(' · ') }}@endif<div class="mut">{{ $p['reason'] ?? ($p['phone'] ? 'Numéro incorrect' : '') }}</div></td>
          <td class="num"><button class="btn out" type="button" data-contact="{{ $p['key'] }}" data-name="{{ $p['name'] }}" data-phone="{{ $p['phone'] }}" data-email="{{ $p['email'] }}">{{ $p['phone'] || $p['email'] ? 'Corriger' : 'Ajouter' }}</button></td></tr>
      @endforeach
      </tbody></table></div>
    </details>
    @endif
  @endforeach
</div>

<dialog id="contact"><form method="post" action="{{ route('gestion.ecole.envoi.contact', $school) }}">@csrf
  <h2 id="contact-name"></h2><input type="hidden" name="key">
  <label class="f" for="c-phone" style="margin-top:14px">Téléphone</label><input id="c-phone" name="phone" type="tel" maxlength="30" placeholder="077 12 34 56" style="width:100%">
  <label class="f" for="c-email" style="margin-top:14px">E-mail</label><input id="c-email" name="email" type="email" maxlength="120" style="width:100%">
  <div class="row" style="margin-top:18px;justify-content:flex-end"><button class="btn out" type="button" onclick="this.closest('dialog').close()">Annuler</button><button class="btn gold">Enregistrer</button></div>
</form></dialog>

<script>
(() => {
  const info = document.getElementById('send-info')
  const say = (text, bad) => { info.textContent = text; info.hidden = !text; info.style.color = bad ? 'var(--bad)' : '' }
  const buttons = document.querySelectorAll('[data-send],[data-check]')
  const post = async (url, keys) => {
    const res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) }, body: JSON.stringify({ keys }) })
      .catch(() => { throw new Error('Pas de connexion au serveur. Rechargez la page avant de réessayer.') })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) throw new Error(res.status === 419 || res.status === 401 ? 'Votre session est terminée. Rechargez la page.' : res.status === 422 ? data.message : 'Le serveur n\'a pas répondu correctement. Rechargez la page avant de réessayer.')
    return data.count
  }
  async function run(url, keys, label) {
    let count = 0
    for (let i = 0; i < keys.length; i += {{ \App\Services\CodeDeliveryService::BATCH }}) {
      if (label) say(label + ' ' + i + ' / ' + keys.length + '. Gardez cette page ouverte.')
      count += await post(url, keys.slice(i, i + {{ \App\Services\CodeDeliveryService::BATCH }}))
    }
    return count
  }
  const reload = () => { history.replaceState(null, '', '#envoi'); location.reload() }
  const act = async (url, keys, label) => {
    buttons.forEach((b) => { b.disabled = true })
    try { await run(url, keys, label); reload() } catch (e) { say(e.message, true); buttons.forEach((b) => { b.disabled = false }) }
  }
  document.querySelectorAll('[data-send]').forEach((b) => { b.onclick = () => { if (confirm(b.dataset.ask)) act(@js(route('gestion.ecole.envoi', $school)), JSON.parse(b.dataset.send), 'Envoi en cours…') } })
  document.querySelectorAll('[data-check]').forEach((b) => { b.onclick = () => act(@js(route('gestion.ecole.envoi.suivi', $school)), JSON.parse(b.dataset.check), 'Vérification…') })

  // Les confirmations arrivent quelques secondes après l'envoi : on regarde deux fois, sans rien demander.
  const waiting = @js($canSend ? $keys('waiting') : []);
  const dialog = document.getElementById('contact')
  if (waiting.length) [4000, 30000].forEach((ms) => setTimeout(async () => { if (!dialog.open && !buttons[0]?.disabled && await run(@js(route('gestion.ecole.envoi.suivi', $school)), waiting).catch(() => 0) && !dialog.open) reload() }, ms))

  document.querySelectorAll('[data-contact]').forEach((b) => { b.onclick = () => {
    dialog.querySelector('[name=key]').value = b.dataset.contact
    document.getElementById('contact-name').textContent = b.dataset.name
    dialog.querySelector('[name=phone]').value = b.dataset.phone
    dialog.querySelector('[name=email]').value = b.dataset.email
    dialog.showModal()
  } })
})()
</script>
