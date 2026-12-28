// Copie de fo/src/xlsx.js : modifier là-bas, puis recopier ici.
// Lecture et écriture simples d'un fichier Excel (.xlsx) : un zip de fichiers XML. Tout se passe sur l'appareil.

const text = (b) => new TextDecoder().decode(b)
const xml = (s) => new DOMParser().parseFromString(s, 'application/xml')
const all = (node, tag) => [...node.getElementsByTagNameNS('*', tag)]
const MAX_PART = 60e6 // un fichier piégé ne doit pas bloquer le téléphone

/** Fichiers d'un zip, décompressés à la demande. */
function unzip(buffer) {
  const bytes = new Uint8Array(buffer)
  const v = new DataView(buffer)
  let end = bytes.length - 22
  while (end >= 0 && v.getUint32(end, true) !== 0x06054b50) end--
  if (end < 0) throw new Error('Ce fichier n\'est pas un fichier Excel lisible.')
  const entries = new Map()
  let p = v.getUint32(end + 16, true)
  for (let i = v.getUint16(end + 10, true); i > 0; i--) {
    const [method, size, full, n, extra, comment, at] = [v.getUint16(p + 10, true), v.getUint32(p + 20, true), v.getUint32(p + 24, true), v.getUint16(p + 28, true), v.getUint16(p + 30, true), v.getUint16(p + 32, true), v.getUint32(p + 42, true)]
    entries.set(text(bytes.subarray(p + 46, p + 46 + n)), { method, size, full, at })
    p += 46 + n + extra + comment
  }
  return async (name) => {
    const e = entries.get(name)
    if (!e) return null
    if (e.full > MAX_PART) throw new Error('Ce fichier est trop gros.')
    const from = e.at + 30 + v.getUint16(e.at + 26, true) + v.getUint16(e.at + 28, true)
    const raw = bytes.subarray(from, from + e.size)
    if (e.method === 0) return text(raw)
    if (typeof DecompressionStream === 'undefined') throw new Error('Cet appareil est trop ancien pour lire un fichier Excel. Copiez la liste et collez-la.')
    return new Response(new Blob([raw]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).text()
  }
}

const column = (ref) => [...ref.replace(/\d/g, '')].reduce((n, c) => n * 26 + c.charCodeAt(0) - 64, 0) - 1
/** Texte d'une cellule, sans la transcription phonétique. */
const runs = (node) => all(node, 't').filter((t) => t.parentNode.localName !== 'rPh').map((t) => t.textContent).join('')

/** Les feuilles d'un fichier Excel : [[ligne, ligne…], …], chaque ligne étant un tableau de textes. */
export async function readSheets(buffer) {
  const read = unzip(buffer)
  const [book, rels, strings] = await Promise.all(['xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/sharedStrings.xml'].map(read))
  if (!book || !rels) throw new Error('Ce fichier n\'est pas un fichier Excel lisible.')
  const shared = strings ? all(xml(strings), 'si').map(runs) : []
  const paths = new Map(all(xml(rels), 'Relationship').map((r) => [r.getAttribute('Id'), r.getAttribute('Target')]))
  const sheets = []
  for (const s of all(xml(book), 'sheet')) {
    const target = paths.get(s.getAttribute('r:id') || s.getAttributeNS('http://purl.oclc.org/ooxml/officeDocument/relationships', 'id')) || ''
    const part = await read(target.startsWith('/') ? target.slice(1) : 'xl/' + target)
    if (!part) continue
    const lines = []
    for (const row of all(xml(part), 'row')) {
      const out = []
      for (const c of all(row, 'c')) {
        const at = c.getAttribute('r') ? column(c.getAttribute('r')) : out.length
        const type = c.getAttribute('t')
        const raw = all(c, 'v')[0]?.textContent ?? ''
        if (at < 200) out[at] = (type === 's' ? shared[Number(raw)] ?? '' : type === 'inlineStr' ? runs(c) : type === 'e' ? '' : type ? raw : raw && String(Number(raw))).trim()
      }
      // Excel n'écrit pas les lignes vides : on garde leur place, pour annoncer le bon numéro de ligne.
      const y = Number(row.getAttribute('r')) - 1
      while (lines.length < y && y < 1048576) lines.push([])
      lines.push(Array.from(out, (x) => x ?? ''))
    }
    sheets.push(lines)
  }
  return sheets
}

const esc = (t) => String(t).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]))
const crcTable = Array.from({ length: 256 }, (_, n) => { for (let k = 0; k < 8; k++) n = n & 1 ? 0xedb88320 ^ (n >>> 1) : n >>> 1; return n >>> 0 })
const crc = (b) => { let c = 0xffffffff; for (const x of b) c = crcTable[(c ^ x) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0 }

function zip(files) {
  const parts = []
  const index = []
  let at = 0
  const record = (sig, size, fill) => { const v = new DataView(new ArrayBuffer(size)); v.setUint32(0, sig, true); fill(v); return new Uint8Array(v.buffer) }
  for (const [name, content] of files) {
    const n = new TextEncoder().encode(name)
    const b = new TextEncoder().encode(content)
    // Champs communs : version, codage UTF-8, date du 1er janvier 2026, empreinte, tailles, longueur du nom.
    const common = (v, o) => { v.setUint16(o, 20, true); v.setUint16(o + 2, 0x800, true); v.setUint16(o + 8, 0x5c21, true); v.setUint32(o + 10, crc(b), true); v.setUint32(o + 14, b.length, true); v.setUint32(o + 18, b.length, true); v.setUint16(o + 22, n.length, true) }
    const start = at
    parts.push(record(0x04034b50, 30, (v) => common(v, 4)), n, b)
    index.push(record(0x02014b50, 46, (v) => { v.setUint16(4, 20, true); common(v, 6); v.setUint32(42, start, true) }), n)
    at += 30 + n.length + b.length
  }
  const size = index.reduce((t, x) => t + x.length, 0)
  const end = record(0x06054b50, 22, (v) => { v.setUint16(8, files.length, true); v.setUint16(10, files.length, true); v.setUint32(12, size, true); v.setUint32(16, at, true) })
  return [...parts, ...index, end]
}

/** Fichier Excel en base64. Colonnes au format texte : Excel garde le zéro des téléphones et ne change pas les dates. */
export function writeSheets(sheets) {
  const ns = 'http://schemas.openxmlformats.org/'
  const head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
  const sheet = ({ rows, widths }) => head + `<worksheet xmlns="${ns}spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>${widths.map((w, i) => `<col min="${i + 1}" max="${i + 1}" width="${w}" style="1" customWidth="1"/>`).join('')}</cols><sheetData>${rows.map((r, y) => `<row r="${y + 1}">${r.map((t, x) => `<c r="${String.fromCharCode(65 + x)}${y + 1}" s="${y ? 1 : 2}" t="inlineStr"><is><t>${esc(t)}</t></is></c>`).join('')}</row>`).join('')}</sheetData></worksheet>`
  const files = [
    ['[Content_Types].xml', head + `<Types xmlns="${ns}package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>${sheets.map((_, i) => `<Override PartName="/xl/worksheets/sheet${i + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>`).join('')}</Types>`],
    ['_rels/.rels', head + `<Relationships xmlns="${ns}package/2006/relationships"><Relationship Id="rId1" Type="${ns}officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>`],
    ['xl/workbook.xml', head + `<workbook xmlns="${ns}spreadsheetml/2006/main" xmlns:r="${ns}officeDocument/2006/relationships"><sheets>${sheets.map((s, i) => `<sheet name="${esc(s.name)}" sheetId="${i + 1}" r:id="rId${i + 1}"/>`).join('')}</sheets></workbook>`],
    ['xl/_rels/workbook.xml.rels', head + `<Relationships xmlns="${ns}package/2006/relationships">${sheets.map((_, i) => `<Relationship Id="rId${i + 1}" Type="${ns}officeDocument/2006/relationships/worksheet" Target="worksheets/sheet${i + 1}.xml"/>`).join('')}<Relationship Id="rId${sheets.length + 1}" Type="${ns}officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>`],
    ['xl/styles.xml', head + `<styleSheet xmlns="${ns}spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF14305A"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="49" fontId="1" fillId="2" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1"/></cellXfs></styleSheet>`],
    ...sheets.map((s, i) => [`xl/worksheets/sheet${i + 1}.xml`, sheet(s)]),
  ]
  let bin = ''
  for (const part of zip(files)) for (const b of part) bin += String.fromCharCode(b)
  return btoa(bin)
}
