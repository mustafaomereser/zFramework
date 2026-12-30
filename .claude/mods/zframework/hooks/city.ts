// The database as a city. Pure: a map in, cells or markup out.

import type { ZfMap, ZfTable } from '../types'

const LOT = 11
const BODY = 8
const FLOORS = 7
/** Sky, the floors, the name, the road. */
export const STREET = FLOORS + 4
const MAX_ROWS = 256

const NONE = 0x01000000
const NIGHT = 0x0b1026
const ROAD = 0x23252e
const WALLS = [0x3d5a80, 0x5b6c9d, 0x4a7c7e, 0x6b5b95, 0x7a6a53, 0x4f6d7a]
const LIT = 0xffd97a
const DARK = 0x1b2036

export type Lot = { table: ZfTable; column: number; street: number; floors: number; width: number; wall: number }
export type City = { lots: Lot[]; perStreet: number; streets: number; cut: number }

function hash(text: string): number {
  let value = 7
  for (const letter of text) value = (value * 31 + letter.codePointAt(0)!) >>> 0

  return value
}

/** Tables that point at one another stand together, the best connected first. */
function neighbours(map: ZfMap): ZfTable[] {
  const near = new Map<string, Set<string>>()
  for (const table of map.tables) near.set(table.name, new Set())
  for (const [from, to] of map.relations) {
    near.get(from)?.add(to)
    near.get(to)?.add(from)
  }

  const byName = new Map(map.tables.map(table => [table.name, table]))
  const degree = (name: string) => near.get(name)?.size ?? 0
  const rest = [...map.tables].sort((a, b) => degree(b.name) - degree(a.name) || b.rows - a.rows || a.name.localeCompare(b.name))
  const seen = new Set<string>()
  const order: ZfTable[] = []

  for (const start of rest) {
    const queue = [start.name]
    while (queue.length > 0) {
      const name = queue.shift()!
      const table = byName.get(name)
      if (!table || seen.has(name)) continue
      seen.add(name)
      order.push(table)
      queue.push(...[...near.get(name)!].sort((a, b) => degree(b) - degree(a)))
    }
  }

  return order
}

export function plan(map: ZfMap, columns: number): City {
  const perStreet = Math.max(1, Math.floor(columns / LOT))
  const room = perStreet * Math.floor(MAX_ROWS / STREET)

  let tables = neighbours(map)
  const cut = Math.max(0, tables.length - room)
  if (cut > 0) {
    // What is wrong stays, then the big ones.
    const weight = (table: ZfTable) => (table.errors || table.repeats || table.pending ? 1e15 : 0) + table.rows
    const kept = new Set([...tables].sort((a, b) => weight(b) - weight(a)).slice(0, room))
    tables = tables.filter(table => kept.has(table))
  }

  const lots = tables.map((table, index) => ({
    table,
    column: (index % perStreet) * LOT,
    street: Math.floor(index / perStreet),
    floors: Math.max(1, Math.min(FLOORS, 1 + Math.floor(Math.log10(table.rows + 1)))),
    width: table.bytes > 16 * 1024 * 1024 ? BODY : table.bytes > 1024 * 1024 ? BODY - 2 : BODY - 3,
    wall: WALLS[hash(table.name) % WALLS.length]!,
  }))

  return { lots, perStreet, streets: Math.ceil(lots.length / perStreet), cut }
}

export function related(map: ZfMap, name: string | null): Set<string> {
  const found = new Set<string>()
  if (name !== null) for (const [from, to] of map.relations) {
    if (from === name) found.add(to)
    if (to === name) found.add(from)
  }

  return found
}

export type Drawing = { columns: number; rows: number; cells: string }

/** One frame for the terminal's Raster. */
export function raster(city: City, map: ZfMap, selected: string | null, frame: number): Drawing {
  const columns = Math.max(1, Math.min(512, city.perStreet * LOT))
  const rows = Math.max(1, city.streets * STREET)
  const words = new Uint32Array(columns * rows * 3)
  const near = related(map, selected)

  const put = (x: number, y: number, glyph: string, ink: number, paper: number) => {
    if (x < 0 || y < 0 || x >= columns || y >= rows) return
    const at = (y * columns + x) * 3
    words[at] = glyph.codePointAt(0)!
    words[at + 1] = ink
    words[at + 2] = paper
  }

  for (let y = 0; y < rows; y++) for (let x = 0; x < columns; x++) {
    const line = y % STREET
    const spot = (x * 7919 + y * 104729) % 97
    if (line === STREET - 1) put(x, y, x % 4 < 2 ? '─' : ' ', 0x6b6f7d, ROAD)
    else if (line === STREET - 2) put(x, y, ' ', NONE, NIGHT)
    else put(x, y, spot === 0 && line < 4 ? ((frame + x) % 9 === 0 ? ' ' : '·') : ' ', 0x8d99c9, NIGHT)
  }

  const busiest = Math.max(1, ...map.tables.map(table => table.runs))

  for (const lot of city.lots) {
    const { table } = lot
    const top = lot.street * STREET
    const ground = top + STREET - 3
    const left = lot.column + Math.floor((BODY - lot.width) / 2)
    const isSelected = table.name === selected
    const wall = table.errors > 0 ? 0x7a2d22 : lot.wall

    for (let floor = 0; floor < lot.floors; floor++) for (let x = 0; x < lot.width; x++) {
      const isWindow = x > 0 && x < lot.width - 1 && x % 2 === 1
      const isLit = table.runs > 0 && hash(`${table.name}${floor}/${x}`) % 100 < 15 + (85 * table.runs) / busiest
      put(left + x, ground - floor, isWindow ? '▪' : ' ', isLit ? LIT : DARK, wall)
    }

    const roof = ground - lot.floors
    if (table.errors > 0) for (let x = 0; x < lot.width; x++) {
      const flame = (frame * 3 + x * 5) % 4
      put(left + x, roof, '▲▴△▵'[flame]!, [0xff5a1f, 0xffa31a, 0xffd23f, 0xe8371b][flame]!, NIGHT)
      if (flame === 0 && roof - 1 >= top) put(left + x, roof - 1, '░', 0x6d6d78, NIGHT)
    } else if (table.pending) {
      put(left + 1, roof, '│', 0xffb703, NIGHT)
      for (let x = 1; x < lot.width; x++) put(left + x, roof - 1, x === 1 ? '┬' : '─', 0xffb703, NIGHT)
      put(left + 2 + (Math.floor(frame / 3) % Math.max(1, lot.width - 2)), roof, '╵', 0xffb703, NIGHT)
    } else if (table.rows === 0) put(left + 1, roof, '♣', 0x4caf50, NIGHT)

    const name = table.name.length > LOT - 1 ? `${table.name.slice(0, LOT - 2)}…` : table.name
    const ink = isSelected ? 0x0b1026 : near.has(table.name) ? 0x5ce1e6 : 0xb8c0e0
    ;[...name].forEach((letter, x) => put(lot.column + x, ground + 1, /^[\x20-\x7e…]$/.test(letter) ? letter : '?', ink, isSelected ? 0xffffff : NIGHT))

    // Cars in front of the house that is asked, stuck where a query loops.
    const cars = table.repeats > 0 ? 6 : Math.ceil((3 * table.runs) / busiest)
    for (let car = 0; car < cars; car++) {
      const drive = table.repeats > 0 ? Math.floor(frame / 8) + car : frame + car * 4 + hash(table.name)
      put(lot.column + (drive % LOT), ground + 2, '■', table.repeats > 0 ? 0xff4d4d : 0xf1f1f1, ROAD)
    }
  }

  return { columns, rows, cells: (new Uint8Array(words.buffer) as Uint8Array & { toBase64(): string }).toBase64() }
}

const hex = (color: number) => `#${color.toString(16).padStart(6, '0')}`
const escape = (text: string) => text.replace(/[&<>"']/g, letter => `&#${letter.charCodeAt(0)};`)

/** The same city for a surface that draws vectors. */
export function svg(city: City, map: ZfMap, selected: string | null): string {
  const lotWidth = 96
  const street = 150
  const width = Math.max(1, city.perStreet) * lotWidth
  const height = Math.max(1, city.streets) * street
  const near = related(map, selected)
  const busiest = Math.max(1, ...map.tables.map(table => table.runs))
  const parts: string[] = []

  for (let line = 0; line < city.streets; line++) {
    const y = (line + 1) * street - 12
    parts.push(`<rect x="0" y="${y}" width="${width}" height="12" fill="${hex(ROAD)}"/><path d="M0 ${y + 6}H${width}" stroke="#6b6f7d" stroke-dasharray="8 8"/>`)
  }

  for (const lot of city.lots) {
    const { table } = lot
    const x = (lot.column / LOT) * lotWidth + 10
    const ground = (lot.street + 1) * street - 30
    const w = lot.width * 9
    const h = lot.floors * 13
    const about = `${table.name}: ${table.rows}`
    let house = `<title>${escape(about)}</title><rect x="${x}" y="${ground - h}" width="${w}" height="${h}" fill="${hex(table.errors > 0 ? 0x7a2d22 : lot.wall)}"/>`

    let lights = ''
    for (let floor = 0; floor < lot.floors; floor++) for (let pane = 0; pane < Math.floor(w / 14); pane++)
      if (table.runs > 0 && hash(`${table.name}${floor}/${pane}`) % 100 < 15 + (85 * table.runs) / busiest) lights += `M${x + 5 + pane * 14} ${ground - 10 - floor * 13}h6v6h-6z`
    if (lights) house += `<path d="${lights}" fill="${hex(LIT)}"/>`

    if (table.errors > 0) house += `<path d="M${x} ${ground - h}l${w / 6} -16l${w / 6} 10l${w / 6} -20l${w / 6} 18l${w / 6} -12l${w / 6} 20z" fill="#ff7a1f"><animate attributeName="opacity" values="1;0.55;0.9;0.6;1" dur="0.9s" repeatCount="indefinite"/></path>`
    else if (table.pending) house += `<path d="M${x + 8} ${ground - h}v-22h${w - 12}m-8 0v10" stroke="#ffb703" stroke-width="2" fill="none"/>`

    const ink = table.name === selected ? '#ffffff' : near.has(table.name) ? '#5ce1e6' : '#b8c0e0'
    const name = table.name.length > 14 ? `${table.name.slice(0, 13)}…` : table.name
    house += `<text x="${x - 6}" y="${ground + 12}" fill="${ink}" font-size="10" font-family="sans-serif"${table.name === selected ? ' font-weight="bold"' : ''}>${escape(name)}</text>`

    if (table.runs > 0 || table.repeats > 0) {
      const from = x - 8
      const stuck = table.repeats > 0
      house += `<rect x="${from}" y="${ground + 21}" width="9" height="5" fill="${stuck ? '#ff4d4d' : '#f1f1f1'}"><animate attributeName="x" from="${from}" to="${from + 74}" dur="${stuck ? 14 : 3}s" repeatCount="indefinite"/></rect>`
    }

    parts.push(`<g>${house}</g>`)
  }

  const open = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" width="${width}" height="${height}"><rect width="${width}" height="${height}" fill="${hex(NIGHT)}"/>`
  // The element takes 131072 characters: houses at the end go before it is refused.
  let body = ''
  for (const part of parts) {
    if (open.length + body.length + part.length > 130000) break
    body += part
  }

  return `${open}${body}</svg>`
}
