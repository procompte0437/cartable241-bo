// Copie de fo/src/phone.js : modifier là-bas, puis recopier ici.
/** Même règle que le serveur (SiblingService::key) : « +241 77 12 34 56 » et « 077 12 34 56 » sont le même numéro. */
export function phoneKey(phone) {
  let d = String(phone || '').replace(/\D/g, '').replace(/^00/, '')
  if (d.startsWith('241') && d.length >= 11) d = d.slice(3)
  d = d.replace(/^0+/, '')
  return d.length >= 7 ? d.slice(0, 20) : null
}
