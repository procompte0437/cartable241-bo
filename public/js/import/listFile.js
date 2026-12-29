// Copie de fo/src/listFile.js : modifier là-bas, puis recopier ici.
// Le fichier d'une liste d'élèves : le modèle à remplir, et la lecture d'un fichier Excel ou CSV.
import { COLUMNS, readText } from './studentList.js'
import { readSheets, writeSheets } from './xlsx.js'

const EXAMPLE = [['Mba', 'Aïcha', '6e A', 'F', '12/03/2014', 'Libreville', '26-001', '077 12 34 56', 'Mme Mba', 'mme.mba@exemple.com'], ['Mba', 'Junior', '4e B', 'M', '05/11/2012', 'Oyem', '26-002', '077 12 34 56', 'Mme Mba', 'mme.mba@exemple.com'], ['Ondo', 'Paul', '6e A', 'M', '', '', '', '', '', '']]

/** Modèle Excel, en base64. */
export function templateFile() {
  const titles = COLUMNS.map(([, title]) => title)
  const widths = [20, 20, 10, 8, 18, 20, 14, 22, 22, 28]
  return writeSheets([{ name: 'Élèves', rows: [titles], widths }, { name: 'Exemple', rows: [titles, ...EXAMPLE], widths }])
}

/** Fichier choisi → feuilles de cellules. */
export async function readFile(file) {
  if (file.size > 15e6) throw new Error('Ce fichier est trop gros.')
  const buffer = await file.arrayBuffer()
  const [a, b] = new Uint8Array(buffer)
  if (a === 0x50 && b === 0x4b) return readSheets(buffer)
  if (a === 0xd0 && b === 0xcf) throw new Error('Ce fichier est un ancien format Excel (.xls). Dans Excel : Enregistrer sous, puis « Classeur Excel (.xlsx) ».')
  if (a === 0x25 && b === 0x50 || a === 0xff || a === 0x89) throw new Error('Choisissez un fichier Excel ou CSV, pas un PDF ni une image.')
  let text
  try { text = new TextDecoder('utf-8', { fatal: true }).decode(buffer) } catch { text = new TextDecoder('windows-1252').decode(buffer) }
  return [readText(text)]
}
