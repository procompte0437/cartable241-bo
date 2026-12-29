{{-- Classes du référentiel que cette école n'a pas encore. --}}
<dialog id="proposees"><form method="post" action="{{ route('gestion.ecole.classes-proposees', $school) }}">@csrf
  <h2>Classes proposées</h2><p class="mut sm">Cochez celles qui existent dans l'école.</p>
  @foreach ($missing as $level)
    <fieldset class="level"><label class="check"><input type="checkbox" data-all> <b>{{ $level->name }}</b></label>
      <div class="chips">@foreach ($level->classes as $c)<label><input type="checkbox" name="classes[]" value="{{ $c->id }}" @checked($classes->isEmpty() && $c->automatic && $school->kind() !== 'autre')> {{ $c->name }}</label>@endforeach</div></fieldset>
  @endforeach
  <div class="row end sticky"><button class="btn out" type="button" data-close>Annuler</button><button class="btn gold">Ajouter ces classes</button></div>
</form></dialog>
<style>
#proposees{width:min(640px,calc(100vw - 32px))}
#proposees .chips{display:flex;flex-wrap:wrap;gap:8px;padding:8px 0 2px}#proposees .chips label{display:flex;align-items:center;gap:8px;border:1px solid var(--line);border-radius:12px;padding:7px 12px;cursor:pointer}
#proposees .chips input{width:18px;height:18px;flex:none;padding:0}
#proposees .sticky{position:sticky;bottom:-24px;background:#fff;padding:14px 0;margin-bottom:-14px}
</style>
<script>
document.querySelectorAll('#proposees .level').forEach((box) => {
  const all = box.querySelector('[data-all]'), list = [...box.querySelectorAll('[name]')]
  const show = () => { const n = list.filter((x) => x.checked).length; all.checked = n === list.length; all.indeterminate = n > 0 && n < list.length }
  all.addEventListener('change', () => list.forEach((x) => { x.checked = all.checked }))
  list.forEach((x) => x.addEventListener('change', show)); show()
})
</script>
