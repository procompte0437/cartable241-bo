{{-- Recherche pendant la frappe : la page est relue en arrière-plan et seuls les résultats changent. Sans JavaScript, le bouton suffit. --}}
<style>#resultats{transition:opacity .15s}#resultats[aria-busy=true]{opacity:.5}</style>
<script>
(() => {
  const form = document.querySelector('form[data-live]')
  let timer, pending
  const load = async () => {
    clearTimeout(timer)
    pending?.abort()
    const mine = pending = new AbortController()
    const params = new URLSearchParams([...new FormData(form)].filter(([, v]) => v.trim() !== ''))
    const url = location.pathname + (params.size ? '?' + params : '')
    const results = document.getElementById('resultats')
    results.setAttribute('aria-busy', 'true')
    try {
      const res = await fetch(url, { signal: mine.signal, credentials: 'same-origin' })
      const page = new DOMParser().parseFromString(await res.text(), 'text/html')
      if (!res.ok || !page.getElementById('resultats')) return location.assign(url) // session expirée : on passe par la connexion
      for (const id of ['resultats', 'nombre', 'ville']) {
        const next = page.getElementById(id)
        if (next) document.getElementById(id)?.replaceWith(next)
      }
      history.replaceState(null, '', url)
    } catch (e) {
      if (e.name !== 'AbortError') location.assign(url)
    }
  }
  form.addEventListener('input', (e) => { if (e.target.name === 'q') { clearTimeout(timer); timer = setTimeout(load, 250) } })
  form.addEventListener('change', (e) => {
    if (e.target.name === 'q') return
    if (e.target.name === 'province') form.elements.ville.value = ''
    load()
  })
  form.addEventListener('submit', (e) => { e.preventDefault(); load() })
})()
</script>
