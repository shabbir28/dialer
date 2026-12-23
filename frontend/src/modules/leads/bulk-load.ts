// Reading phone numbers and spreadsheet rows for the bulk lead loader. Nothing here touches the network.
import { readSheet } from 'read-excel-file/browser'

export type Cell = string | number | boolean | Date | null | undefined
export interface ParsedSheet { header: string[]; rows: string[][] }
export type Target = 'ignore' | 'phone_number' | 'alt_phone' | 'first_name' | 'last_name' | 'email' | 'city' | 'state' | 'zip' | 'address' | 'custom'
  | 'phone_code' | 'title' | 'middle_initial' | 'address2' | 'address3' | 'province' | 'country_code' | 'date_of_birth' | 'vendor_lead_code' | 'source_id' | 'comments' | 'rank' | 'owner'

export const TARGETS: { value: Target; label: string }[] = [
  { value: 'phone_number', label: 'Phone number' }, { value: 'first_name', label: 'First name' }, { value: 'last_name', label: 'Last name' },
  { value: 'email', label: 'Email' }, { value: 'alt_phone', label: 'Alternate phone' }, { value: 'city', label: 'City' }, { value: 'state', label: 'State' },
  { value: 'zip', label: 'Zip' }, { value: 'address', label: 'Address' },
  { value: 'phone_code', label: 'Phone code' }, { value: 'title', label: 'Title' }, { value: 'middle_initial', label: 'Middle initial' }, { value: 'address2', label: 'Address 2' },
  { value: 'address3', label: 'Address 3' }, { value: 'province', label: 'Province' }, { value: 'country_code', label: 'Country' }, { value: 'date_of_birth', label: 'Date of birth' },
  { value: 'vendor_lead_code', label: 'Vendor lead code' }, { value: 'source_id', label: 'Source ID' }, { value: 'comments', label: 'Comments' }, { value: 'rank', label: 'Rank' }, { value: 'owner', label: 'Owner' },
  { value: 'custom', label: 'Other field (keep column name)' }, { value: 'ignore', label: 'Do not import' },
]
export const CHUNK = 2000
export const MAX_FILE_BYTES = 100 * 1024 * 1024

/** Same rule as the server: digits only, ten digits are North American, 11 to 15 digits are accepted. */
export function normalisePhone(raw: string): string | null {
  let digits = raw.replace(/\D+/g, '')
  if (digits.length === 10) digits = '1' + digits
  return digits.length >= 11 && digits.length <= 15 ? digits : null
}

/** One number per line, or separated by commas, semicolons or spaces. A line that is not one number is split on spaces. */
export function parsePasted(text: string): { total: number; unique: string[]; all: string[]; invalid: number } {
  const seen = new Set<string>()
  const all: string[] = []
  let total = 0, invalid = 0
  const count = (piece: string) => {
    total++
    const phone = normalisePhone(piece)
    if (phone === null) invalid++
    else { seen.add(phone); all.push(phone) }
  }
  for (const line of text.split(/[\n\r,;]+/)) {
    const piece = line.trim()
    if (!piece) continue
    if (normalisePhone(piece) !== null) count(piece)
    else for (const token of piece.split(/\s+/)) count(token)
  }
  return { total, unique: [...seen], all, invalid }
}

/** A small CSV reader: quoted fields, doubled quotes and line breaks inside quotes. */
export function parseCsv(text: string): string[][] {
  const rows: string[][] = []
  let row: string[] = [], field = '', quoted = false
  const input = text.replace(/^\uFEFF/, '')
  for (let i = 0; i < input.length; i++) {
    const c = input[i]
    if (quoted) {
      if (c === '"') { if (input[i + 1] === '"') { field += '"'; i++ } else quoted = false } else field += c
    } else if (c === '"') quoted = true
    else if (c === ',') { row.push(field); field = '' }
    else if (c === '\n' || c === '\r') {
      if (c === '\r' && input[i + 1] === '\n') i++
      row.push(field); field = ''
      if (row.some(cell => cell.trim() !== '')) rows.push(row)
      row = []
    } else field += c
  }
  row.push(field)
  if (row.some(cell => cell.trim() !== '')) rows.push(row)
  return rows
}

const text = (cell: Cell): string => cell === null || cell === undefined ? '' : cell instanceof Date ? cell.toISOString().slice(0, 10) : String(cell).trim()

/** Reads a .csv, .xlsx or .xls file. The first row is the header. */
export async function readSheetFile(file: File): Promise<ParsedSheet> {
  if (file.size > MAX_FILE_BYTES) throw new Error('Choose a file under 100 MB.')
  const name = file.name.toLowerCase()
  let grid: Cell[][]
  if (name.endsWith('.xlsx')) {
    grid = (await readSheet(file)) as Cell[][]
  } else if (name.endsWith('.csv') || name.endsWith('.txt') || file.type === 'text/csv') {
    grid = parseCsv(await file.text())
  } else throw new Error('Use a .csv or .xlsx file. For an older .xls, save it as .xlsx first.')
  if (grid.length < 2) throw new Error('The file needs a header row and at least one data row.')
  const width = Math.max(...grid.slice(0, 50).map(row => row.length))
  const header = Array.from({ length: width }, (_, i) => text(grid[0]?.[i]) || 'Column ' + (i + 1))
  return { header, rows: grid.slice(1).map(row => Array.from({ length: width }, (_, i) => text(row[i]))).filter(row => row.some(cell => cell !== '')) }
}

export function guessTarget(header: string): Target {
  const h = header.toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim()
  if (/\b(alt|alternate|secondary|home)\b.*(phone|number|tel)/.test(h)) return 'alt_phone'
  if (/(phone|mobile|cell|tel|number|contact no)/.test(h)) return 'phone_number'
  if (/^(first|fname|given)|first name/.test(h) || h === 'name') return 'first_name'
  if (/^(last|lname|surname|family)|last name/.test(h)) return 'last_name'
  if (/e ?mail/.test(h)) return 'email'
  if (/^(city|town)$/.test(h)) return 'city'
  if (/^(state|province)$/.test(h)) return 'state'
  if (/(zip|postal)/.test(h)) return 'zip'
  if (/address/.test(h)) return 'address'
  return 'ignore'
}

export function customKey(header: string): string {
  const key = header.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '')
  const safe = /^[a-z]/.test(key) ? key : 'f_' + key
  return safe.slice(0, 31) || 'field'
}

/** Turns the sheet rows into the objects the server takes, following the chosen column targets. */
export function mapRows(sheet: ParsedSheet, targets: Target[]): Record<string, string>[] {
  return sheet.rows.map(row => {
    const out: Record<string, string> = {}
    targets.forEach((target, i) => {
      if (target === 'ignore') return
      const key = target === 'custom' ? customKey(sheet.header[i] ?? "") : target
      const value = row[i] ?? ""
      if (value !== "" && out[key] === undefined) out[key] = value
    })
    if (out.phone_number === undefined) out.phone_number = ''
    return out
  })
}

/** The web server refuses request bodies over 1 MB, so a part stays well under it as well as under CHUNK rows. */
const PART_BYTES = 600 * 1024
/** Parts sent at the same time: fast, while leaving the server's other workers free for the rest of the app. */
export const PARALLEL = 3

/** Splits the rows into parts of at most CHUNK rows and about PART_BYTES of JSON each. */
export function partsOf<T>(rows: T[]): T[][] {
  const parts: T[][] = []
  let part: T[] = []
  let bytes = 0
  for (const row of rows) {
    const size = JSON.stringify(row).length + 1
    if (part.length > 0 && (part.length >= CHUNK || bytes + size > PART_BYTES)) { parts.push(part); part = []; bytes = 0 }
    part.push(row); bytes += size
  }
  if (part.length) parts.push(part)
  return parts
}

/** One row per phone number (the first one wins), for when repeats are skipped anyway: less to send, and parts sent side by side never race on the same number. */
export function uniqueByPhone(rows: Record<string, string>[]): Record<string, string>[] {
  const seen = new Set<string>()
  return rows.filter(row => {
    const key = (row.phone_number ?? '').replace(/\D+/g, '').replace(/^1(?=\d{10}$)/, '')
    if (!key) return true
    if (seen.has(key)) return false
    seen.add(key)
    return true
  })
}

/**
 * Sends the parts PARALLEL at a time. onPart reports each finished part's rows; after a failure no new part starts,
 * the parts already running finish, and the first error is thrown.
 */
export async function sendParts<T, R>(parts: T[][], send: (part: T[]) => Promise<R>, onPart: (rows: number, result: R) => void): Promise<void> {
  let next = 0
  let failure: unknown = null
  const worker = async () => {
    while (failure === null && next < parts.length) {
      const part = parts[next++]!
      try { onPart(part.length, await send(part)) } catch (cause) { failure ??= cause }
    }
  }
  await Promise.all(Array.from({ length: Math.min(PARALLEL, parts.length) }, worker))
  if (failure !== null) throw failure
}
