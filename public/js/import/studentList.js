// Copie de fo/src/studentList.js : modifier là-bas, puis recopier ici.
// Une liste d'élèves (Excel, CSV ou collée) → les élèves à inscrire, ceux à compléter et ce qui n'a pas pu être lu.
import { phoneKey } from './phone.js'

export const COLUMNS = [
  ['last_name', 'Nom'], ['first_name', 'Prénom'], ['class', 'Classe'], ['sex', 'Sexe'], ['birth_date', 'Date de naissance'], ['birth_place', 'Lieu de naissance'],
  ['matricule', 'Matricule'], ['parent_phone', 'Téléphone du parent'], ['parent_name', 'Nom du parent'], ['parent_email', 'E-mail du parent'],
]
const MAX = { last_name: 60, first_name: 60, class: 40, birth_place: 60, matricule: 30, parent_phone: 30, parent_name: 60, parent_email: 120 }
const FILL = ['first_name', 'sex', 'birth_date', 'birth_place', 'matricule', 'parent_phone', 'parent_name', 'parent_email']

const plain = (t) => String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim()

/** À quelle information correspond un titre de colonne. */
function fieldOf(title) {
  const t = plain(title)
  const has = (r) => r.test(t)
  if (!t) return null
  if (has(/\b(e ?mail|mail|courriel)\b/)) return has(/\beleves?\b/) ? null : 'parent_email'
  if (has(/\b(tel|telephone|phone|contact|gsm|portable|whatsapp)\b/)) return 'parent_phone'
  if (has(/\b(parents?|pere|mere|tuteur|tutrice|responsable)\b/)) return has(/\b(numero|num)\b/) ? 'parent_phone' : has(/\b(profession|adresse|code)\b/) ? null : 'parent_name'
  if (has(/\bmatricule\b/)) return 'matricule'
  if (has(/\bnaissance\b|\bnee?\b/)) return has(/\blieu\b/) && !has(/\bdate\b/) ? 'birth_place' : 'birth_date'
  if (has(/\bsexe\b|\bgenre\b/)) return 'sex'
  if (has(/\bclasses?\b/)) return 'class'
  if (has(/\bnoms?\b/) && has(/\bprenoms?\b/) || has(/\bnom complet\b/) || t === 'eleve' || t === 'eleves') return 'full'
  if (has(/^prenoms?\b/)) return 'first_name'
  if (has(/^noms?\b/)) return 'last_name'
  return null
}

const pad = (n) => String(n).padStart(2, '0')
const MONTHS = ['janv', 'fev', 'mars', 'avr', 'mai', 'juin', 'juil', 'aout', 'sept', 'oct', 'nov', 'dec']
function realDate(y, m, d) {
  const x = new Date(Date.UTC(y, m - 1, d))
  return y >= 1950 && x <= new Date() && x.getUTCMonth() === m - 1 && x.getUTCDate() === d ? `${y}-${pad(m)}-${pad(d)}` : null
}
/** « 12/03/2014 », « 12 mars 2014 », « 2014-03-12 » ou un numéro de jour d'Excel, avec parfois le lieu à la suite. */
export function readDate(text) {
  const t = String(text).trim()
  if (/^\d{4,5}(\.\d+)?$/.test(t)) { const d = new Date(Date.UTC(1899, 11, 30) + Math.floor(Number(t)) * 864e5); return { date: realDate(d.getUTCFullYear(), d.getUTCMonth() + 1, d.getUTCDate()) } }
  const place = (s) => s.replace(/^[\s,;-]*(?:à\s+|a\s+)?/i, '').trim() || null
  let m = /^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T ][\d:.]+)?/.exec(t)
  if (m) return { date: realDate(+m[1], +m[2], +m[3]), place: place(t.slice(m[0].length)) }
  m = /^(?:le\s+)?(\d{1,2})\s*[/.\- ]\s*(\d{1,2})\s*[/.\- ]\s*(\d{4}|\d{2})(?!\d)/i.exec(t)
  if (m) return { date: realDate(m[3].length === 2 ? 2000 + +m[3] : +m[3], +m[2], +m[1]), place: place(t.slice(m[0].length)) }
  m = /^(?:le\s+)?(\d{1,2})(?:er)?\s+([a-zéûè]+)\.?\s+(\d{4})/i.exec(t)
  if (m) { const month = MONTHS.findIndex((x) => plain(m[2]).startsWith(x)) + 1; return { date: month ? realDate(+m[3], month, +m[1]) : null, place: place(t.slice(m[0].length)) } }
  return { date: null }
}

/** « 6e A », « 6ème A », « 6 A » et « 6A » sont la même classe ; « 6E » seul est la classe E. */
export const classKey = (name) => plain(String(name || '')
  .replace(/(\d)\s*(?:[èe]me|[èe]re|nde|nd|re|e)(?![a-zà-ÿ])/g, '$1 ')
  .replace(/(\d)\s*(?:[ÈE]ME|[ÈE]RE|NDE|ND|RE|E)(?=\s*[A-Z0-9])/g, '$1 ')
  .replace(/^\s*(?:terminale|term|tle|t)(?![a-zà-ÿ])/i, 'tle ')).replace(/ /g, '')

const nameKey = (x) => plain([x.last_name, x.first_name].filter(Boolean).join(' ')).split(' ').sort().join(' ')

/** « MBA NGUEMA Aïcha Carine » : les mots en majuscules sont le nom ; sinon le premier mot. */
function splitName(full) {
  const words = full.split(/\s+/)
  let n = words.findIndex((w) => w !== w.toUpperCase())
  if (n <= 0) n = 1
  return [words.slice(0, n).join(' '), words.slice(n).join(' ')]
}

/** Texte collé ou fichier CSV → lignes de cellules. */
export function readText(text) {
  const t = String(text).replace(/^\uFEFF/, '')
  const first = t.split(/\r?\n/).find((l) => l.trim()) || ''
  const sep = first.includes('\t') ? '\t' : first.includes(';') ? ';' : ','
  const rows = [[]]
  let cell = ''
  let quoted = false
  const push = () => { rows.at(-1).push(cell.trim()); cell = '' }
  for (let i = 0; i < t.length; i++) {
    const c = t[i]
    if (quoted) { if (c !== '"') cell += c; else if (t[i + 1] === '"') { cell += c; i++ } else quoted = false }
    else if (c === '"' && !cell.trim()) { quoted = true; cell = '' }
    else if (c === sep) push()
    else if (c === '\n') { push(); rows.push([]) }
    else if (c !== '\r') cell += c
  }
  push()
  return rows
}

function headerOf(rows) {
  for (let i = 0; i < Math.min(rows.length, 20); i++) {
    const fields = rows[i].map(fieldOf)
    if ((fields.includes('last_name') || fields.includes('full')) && new Set(fields.filter(Boolean)).size > 1) return { at: i, fields, titles: rows[i] }
  }
  return null
}

/**
 * Feuilles → { rows, ignored, warnings }. Sans titres de colonnes, l'ordre du modèle est attendu.
 * `line` est le numéro de ligne dans la feuille, pour retrouver une erreur.
 */
export function readList(sheets) {
  const sheet = sheets.find(headerOf) || sheets.find((x) => x.some((r) => r.some(Boolean)))
  if (!sheet) throw new Error('Ce fichier est vide.')
  const head = headerOf(sheet) || { at: -1, fields: COLUMNS.map(([k]) => k), titles: [] }
  const rows = []
  const warnings = []
  sheet.slice(head.at + 1).forEach((cells, i) => {
    if (!cells.some(Boolean)) return
    const line = head.at + i + 2
    const x = { line }
    head.fields.forEach((k, c) => { if (k && cells[c] && !x[k]) x[k] = cells[c].replace(/\s+/g, ' ') })
    if (x.full && !x.last_name) [x.last_name, x.first_name] = splitName(x.full)
    if (!/\p{L}/u.test(x.last_name || '')) { if (x.first_name || x.class || x.matricule) warnings.push('Ligne ' + line + ' : pas de nom, elle ne sera pas inscrite.'); return }
    const who = 'Ligne ' + line + ' (' + [x.last_name, x.first_name].filter(Boolean).join(' ') + ') : '
    if (x.sex) {
      const t = plain(x.sex)
      const sex = /^(f|fille|feminin|femme)$/.test(t) ? 'F' : /^(m|g|h|garcon|masculin|homme)$/.test(t) ? 'M' : null
      if (!sex) warnings.push(who + 'sexe « ' + x.sex + ' » non compris, laissé vide.')
      x.sex = sex
    }
    if (x.birth_date) {
      const { date, place } = readDate(x.birth_date)
      if (!date) warnings.push(who + 'date de naissance « ' + x.birth_date + ' » non comprise, laissée vide.')
      x.birth_date = date
      if (place && !x.birth_place) x.birth_place = place
    }
    if (x.parent_phone) {
      // Deux numéros dans la case : le premier est gardé. Excel retire le 0 du début : on le remet.
      const phone = x.parent_phone.split(/\s*(?:[/;,|]|\bet\b|\bou\b)\s*/).find(phoneKey)
      if (!phone) warnings.push(who + 'téléphone « ' + x.parent_phone + ' » incorrect, laissé vide.')
      x.parent_phone = phone ? (/^[1-9]\d{7}$/.test(phone) ? '0' + phone : phone) : null
    }
    if (x.parent_email) {
      const email = x.parent_email.split(/[\s;,]+/).find((m) => /^[^@\s]+@[^@\s]+\.[^@\s.]+$/.test(m))
      if (!email) warnings.push(who + 'e-mail « ' + x.parent_email + ' » incorrect, laissé vide.')
      x.parent_email = email ? email.toLowerCase() : null
    }
    const row = { line }
    for (const [k] of COLUMNS) row[k] = (x[k] && MAX[k] ? x[k].slice(0, MAX[k]).trim() : x[k]) || null
    rows.push(row)
  })
  if (!rows.length) throw new Error('Aucun élève trouvé. Vérifiez que la première ligne contient les titres : Nom, Prénom, Classe…')
  return { rows, warnings, ignored: head.titles.filter((t, i) => t && !head.fields[i] && !/^(n|no|num|numero|ordre|n ordre|numero d ordre)$/.test(plain(t))) }
}

/**
 * Compare la liste à l'école. Rien de déjà saisi n'est remplacé : un élève connu (même matricule, ou même nom
 * dans la même classe) reçoit seulement les informations qui lui manquent.
 */
export function planImport(rows, { classes, students }, fallback, newUid) {
  const byClass = new Map(classes.map((c) => [classKey(c.name), c.uid]))
  const created = []
  const noClass = []
  const byMatricule = new Map(students.filter((x) => x.matricule).map((x) => [plain(x.matricule), x]))
  const byName = new Map(students.map((x) => [x.class_uid + '|' + nameKey(x), x]))
  const parents = new Map()
  for (const x of [...students, ...rows]) { const k = phoneKey(x.parent_phone); if (k && x.parent_name && !parents.has(k)) parents.set(k, x.parent_name) }
  const added = new Map()
  const completed = new Map()
  const same = new Set()
  for (const { line, class: name, ...r } of rows) {
    const known = r.matricule && byMatricule.get(plain(r.matricule))
    let uid = name ? byClass.get(classKey(name)) : fallback
    if (!uid && !known) {
      if (!name) { noClass.push(line); continue }
      uid = newUid('k')
      byClass.set(classKey(name), uid)
      created.push({ uid, name })
    }
    const x = { ...r, parent_name: parents.get(phoneKey(r.parent_phone)) || r.parent_name }
    const old = known || byName.get(uid + '|' + nameKey(r))
    if (!old) {
      const row = { ...x, uid: newUid('e'), class_uid: uid }
      added.set(row.uid, row)
      byName.set(uid + '|' + nameKey(r), row)
      if (r.matricule) byMatricule.set(plain(r.matricule), row)
      continue
    }
    // Le nom et l'e-mail du parent ne complètent que le même numéro : jamais le nom de l'un avec le téléphone de l'autre.
    const conflict = old.parent_phone && x.parent_phone && phoneKey(old.parent_phone) !== phoneKey(x.parent_phone)
    const missing = FILL.filter((k) => !old[k] && x[k] && !((k === 'parent_name' || k === 'parent_email') && conflict))
    if (added.has(old.uid)) { for (const k of missing) old[k] = x[k]; same.add(line); continue }
    if (!missing.length) { same.add(line); continue }
    completed.set(old.uid, { ...(completed.get(old.uid) || old), ...Object.fromEntries(missing.map((k) => [k, x[k]])) })
  }
  return { created, added: [...added.values()], completed: [...completed.values()], same: same.size, noClass }
}
