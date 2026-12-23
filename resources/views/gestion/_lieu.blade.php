{{-- Province puis ville : la seconde liste ne montre que les villes de la province choisie. --}}
<div class="row" data-lieu>
  <select data-province aria-label="Province"><option value="">Province…</option>@foreach ($places as $p)<option value="{{ $p->id }}" @selected($school->place?->province_id === $p->id)>{{ $p->name }}</option>@endforeach</select>
  <select name="city_id" aria-label="Ville" required><option value="">Ville…</option>@foreach ($places as $p)@foreach ($p->cities as $c)<option value="{{ $c->id }}" data-p="{{ $p->id }}" @selected($school->city_id === $c->id)>{{ $c->name }}</option>@endforeach @endforeach</select>
  <button class="btn out">Enregistrer</button>
</div>
<script>
(() => {
  const box = document.currentScript.previousElementSibling, province = box.querySelector('[data-province]'), city = box.querySelector('[name=city_id]')
  const all = [...city.options]
  const show = () => { const keep = city.value; city.replaceChildren(...all.filter((o) => !o.value || o.dataset.p === province.value)); city.value = [...city.options].some((o) => o.value === keep) ? keep : '' }
  province.addEventListener('change', show); show()
})()
</script>
