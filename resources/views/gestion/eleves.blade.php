@extends('gestion.layout')
@section('title', 'Importer des élèves')
@section('content')
<a class="back" href="{{ route('gestion.ecole', $school) }}">‹ {{ $school->name }}</a>
<div class="head"><div><h1>Importer des élèves</h1><p>{{ $school->name }} · année {{ $school->year }}</p></div></div>
<div class="flash err" id="err" role="alert" hidden></div>

<div class="grid g2" id="choose">
  <div class="card"><h2>1. Remplir le modèle</h2>
    <p class="mut">Une ligne par élève : nom, prénom, classe, sexe, date et lieu de naissance, matricule, téléphone, nom et e-mail du parent. Seul le nom est obligatoire. Un autre fichier Excel marche aussi, avec un titre en haut de chaque colonne.</p>
    <button class="btn out" type="button" id="template">Télécharger le modèle Excel</button>
  </div>
  <div class="card"><h2>2. Envoyer la liste</h2>
    <p class="mut">Rien n'est enregistré avant votre accord.</p>
    <label class="f" for="file">Fichier Excel (.xlsx) ou CSV</label><input id="file" type="file" accept=".xlsx,.csv,.txt" style="width:100%">
    <details style="margin-top:14px"><summary style="cursor:pointer;font-weight:600">Coller la liste</summary>
      <label class="f" for="paste" style="margin-top:10px">Lignes copiées depuis Excel, avec les titres</label><textarea id="paste"></textarea><button class="btn out" type="button" id="read" style="margin-top:10px">Lire la liste</button></details>
  </div>
</div>

<div class="stack" id="check" hidden>
  <div class="card"><h2 id="summary"></h2>
    <p id="created"></p>
    <div id="noclass" hidden><label class="f" for="fallback">Classe des élèves sans classe dans la liste</label><select id="fallback"><option value="">Ne pas les inscrire</option>@foreach ($classes as $c)<option value="{{ $c->uid }}">{{ $c->name }}</option>@endforeach</select></div>
    <p class="mut" id="notes"></p>
    <details id="warnings" hidden style="margin-bottom:14px"><summary style="cursor:pointer;font-weight:600"></summary><ul></ul></details>
    <div class="row"><button class="btn gold" type="button" id="save">Enregistrer</button><button class="btn out" type="button" id="again">Choisir une autre liste</button></div>
  </div>
  <div class="card" style="overflow:auto"><h2 id="listed"></h2><table><thead><tr></tr></thead><tbody></tbody></table></div>
</div>

<script type="module">
import { readFile, templateFile } from '{{ asset('js/import/listFile.js') }}'
import { COLUMNS, readList, readText } from '{{ asset('js/import/studentList.js') }}'

const $ = (id) => document.getElementById(id)
const SHOWN = 200
let list = null
let turn = 0

const fail = (e) => { $('err').textContent = e?.message || ''; $('err').hidden = !e }
const make = (tag, text) => { const n = document.createElement(tag); n.textContent = text; return n }

async function send(save) {
  const res = await fetch(@js(route('gestion.ecole.eleves.store', $school)), {
    method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) },
    body: JSON.stringify({ rows: list.rows, fallback: $('fallback').value || null, save }),
  }).catch(() => { throw new Error('Pas de connexion au serveur. Réessayez.') })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error(res.status === 419 || res.status === 401 ? 'Votre session est terminée. Rechargez la page.' : res.status === 422 ? data.message : 'Le serveur n\'a pas pu traiter cette liste. Réessayez.')
  return data
}

async function verify() {
  const mine = ++turn
  $('save').disabled = true
  const r = await send(false)
  if (mine !== turn) return
  const total = r.added + r.completed
  $('summary').textContent = r.added + ' élève(s) à inscrire' + (r.completed ? ', ' + r.completed + ' à compléter' : '')
  $('created').textContent = r.classes.length ? 'Classes à créer : ' + r.classes.join(', ') + '.' : ''
  $('noclass').hidden = !r.no_class && !$('fallback').value
  $('notes').textContent = [r.no_class && r.no_class + ' élève(s) sans classe.', r.same && r.same + ' ligne(s) déjà connue(s), laissée(s) telle(s) quelle(s).', list.ignored.length && 'Colonnes non utilisées : ' + list.ignored.join(', ') + '.'].filter(Boolean).join(' ')
  $('save').disabled = !total
  $('save').textContent = total ? 'Enregistrer ' + total + ' élève(s)' : 'Rien à enregistrer'
}

async function show(sheets) {
  list = readList(sheets)
  $('fallback').value = ''
  await verify()
  $('warnings').hidden = !list.warnings.length
  $('warnings').querySelector('summary').textContent = list.warnings.length + ' information(s) à vérifier'
  $('warnings').querySelector('ul').replaceChildren(...list.warnings.slice(0, 200).map((w) => make('li', w)))
  $('listed').textContent = 'Contenu de la liste' + (list.rows.length > SHOWN ? ' (' + SHOWN + ' premières lignes sur ' + list.rows.length + ')' : '')
  $('check').querySelector('thead tr').replaceChildren(...COLUMNS.map(([, title]) => make('th', title)))
  $('check').querySelector('tbody').replaceChildren(...list.rows.slice(0, SHOWN).map((x) => { const tr = document.createElement('tr'); tr.append(...COLUMNS.map(([k]) => make('td', (k === 'birth_date' ? x[k]?.split('-').reverse().join('/') : x[k]) || '—'))); return tr }))
  $('choose').hidden = true
  $('check').hidden = false
}
const run = async (fn) => { fail(null); try { await fn() } catch (e) { fail(e) } }

$('template').onclick = () => run(() => {
  const a = document.createElement('a')
  a.href = 'data:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet;base64,' + templateFile()
  a.download = 'Modele_liste_des_eleves.xlsx'
  a.click()
})
$('file').onchange = (e) => { const file = e.target.files[0]; if (file) run(async () => show(await readFile(file))); e.target.value = '' }
$('read').onclick = () => run(() => show([readText($('paste').value)]))
$('fallback').onchange = () => run(verify)
$('again').onclick = () => { fail(null); $('check').hidden = true; $('choose').hidden = false }
$('save').onclick = () => run(async () => {
  $('save').disabled = true
  $('save').textContent = 'Enregistrement…'
  try { await send(true) } catch (e) { $('save').disabled = false; $('save').textContent = 'Réessayer'; throw e }
  location.href = @js(route('gestion.ecole', $school))
})
</script>
@endsection
