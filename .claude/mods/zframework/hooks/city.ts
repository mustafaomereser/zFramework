// The database as a city. Pure: a map in, cells or markup out.

import type { ZfMap, ZfTable } from '../types'

// The terminal draws two pixels in a cell, one over the other: `▀` in the color of
// the upper on a paper of the lower. Heights below are pixels unless they say rows.
const LOT = 14
const FLOORS = 7
/** What stands on the ground, and the sky over it. */
const GROUND = 30
/** Rows of one street: the houses, the curb, the names, two lanes. */
export const STREET = GROUND / 2 + 4
const MAX_ROWS = 256

const SKY = [0x0b1030, 0x11143a, 0x191845, 0x241d50, 0x33235a, 0x472b61, 0x5e3565]
const FAR = 0x17183c
const FAR_LIGHT = 0x5a4a6e
const CURB = 0x808080
const PAVING = 0x1c1c1c
const ROAD = 0x303030
const LANE = 0xa89a5a
const WALLS = [0x3f6fa3, 0xa35d4e, 0x3f8a7c, 0x7a5fa8, 0xb0854a, 0x5c7c9a, 0x9a4f74, 0x5f8f55]
const ROOFS = [0x8f3b34, 0x4b4f73, 0x7a4a2b]
const LIT = [0xffdf8a, 0xffc45c]
const DIM = 0x8a7148
const DARK = 0x1a1f38
const CARS = [0xe8e8ec, 0x4aa3ff, 0xffc83d, 0x59d185]

export type Lot = { table: ZfTable; slot: number; street: number; floors: number; width: number; wall: number }
export type City = { lots: Lot[]; columns: number; perStreet: number; streets: number; cut: number }

function hash(text: string): number {
  let value = 7
  for (const letter of text) value = Math.imul(value ^ letter.codePointAt(0)!, 16777619)
  // Names that differ in the last letter would land side by side.
  value = Math.imul(value ^ (value >>> 15), 2246822507)

  return (value ^ (value >>> 13)) >>> 0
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

  const streets = Math.ceil(tables.length / perStreet)
  const lots = tables.map((table, index) => {
    const street = Math.floor(index / perStreet)
    // The last street has room left on both sides, not all of it on the right.
    const here = street === streets - 1 ? tables.length - street * perStreet : perStreet

    return {
      table,
      street,
      slot: (index % perStreet) + Math.floor((perStreet - here) / 2),
      floors: Math.max(1, Math.min(FLOORS, 1 + Math.floor(Math.log10(table.rows + 1)))),
      width: table.bytes > 16 * 1024 * 1024 ? 11 : table.bytes > 1024 * 1024 ? 9 : 7,
      wall: WALLS[hash(table.name) % WALLS.length]!,
    }
  })

  return { lots, columns: Math.max(1, Math.min(512, columns)), perStreet, streets, cut }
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

const shade = (color: number, by: number) => {
  const part = (shift: number) => Math.max(0, Math.min(255, Math.round(((color >> shift) & 255) * by)))

  return (part(16) << 16) | (part(8) << 8) | part(0)
}

/** One frame for the terminal's Raster. */
export function raster(city: City, map: ZfMap, selected: string | null, frame: number): Drawing {
  const { columns } = city
  const rows = Math.max(1, city.streets * STREET)
  const pixels = new Uint32Array(columns * rows * 2)
  const near = related(map, selected)
  const margin = Math.max(0, Math.floor((columns - city.perStreet * LOT) / 2))
  const busiest = Math.max(1, ...map.tables.map(table => table.runs))

  const dot = (x: number, y: number, color: number) => {
    if (x >= 0 && y >= 0 && x < columns && y < rows * 2) pixels[y * columns + x] = color
  }
  const block = (x: number, y: number, width: number, height: number, color: number) => {
    for (let down = 0; down < height; down++) for (let across = 0; across < width; across++) dot(x + across, y + down, color)
  }
  const tree = (x: number, ground: number, seed: number) => {
    const leaf = [0x2f7d4a, 0x3c9156, 0x276b4a][seed % 3]!
    block(x + 1, ground - 2, 1, 2, 0x6b4a2f)
    block(x, ground - 5, 3, 3, leaf)
    dot(x + 1, ground - 6, leaf)
    dot(x, ground - 5, shade(leaf, 1.3))
  }

  for (let street = 0; street < city.streets; street++) {
    const top = street * STREET * 2
    const ground = top + GROUND

    for (let y = 0; y < GROUND; y++) block(0, top + y, columns, 1, SKY[Math.min(SKY.length - 1, Math.floor((y * SKY.length) / GROUND))]!)
    for (let star = 0; star < columns / 7; star++) {
      const seed = hash(`${street}*${star}`)
      if ((frame + seed) % 23 !== 0) dot(seed % columns, top + ((seed >>> 9) % 14), (seed >>> 5) % 3 === 0 ? 0xdfe6ff : 0x6f78a8)
    }
    if (street === 0 && columns > 40) {
      const x = columns - 14
      block(x + 1, top + 2, 4, 6, 0xf4ecc8)
      block(x, top + 3, 6, 4, 0xf4ecc8)
      dot(x + 2, top + 4, 0xd8cda0)
      dot(x + 4, top + 5, 0xd8cda0)
    }

    // The city behind the city.
    for (let x = 0, at = 0; x < columns; at++) {
      const seed = hash(`${street}~${at}`)
      const width = 5 + (seed % 6)
      const height = 5 + ((seed >>> 4) % 9)
      block(x, ground - height, width, height, FAR)
      for (let light = 0; light < 2; light++) dot(x + 1 + ((seed >>> (6 + light * 3)) % (width - 1)), ground - 2 - ((seed >>> (8 + light)) % (height - 2)), FAR_LIGHT)
      x += width + ((seed >>> 3) % 3)
    }

    block(0, ground, columns, 2, CURB)
    block(0, ground + 1, columns, 1, shade(CURB, 0.7))
    block(0, ground + 2, columns, 2, PAVING)
    block(0, ground + 4, columns, 4, ROAD)
    for (let x = 0; x < columns; x++) if (x % 6 < 3) dot(x, ground + 5, LANE)

    // A park where nobody built, a lamp between the lots.
    const taken = new Set(city.lots.filter(lot => lot.street === street).map(lot => lot.slot))
    for (let slot = 0; slot < city.perStreet; slot++) {
      const x = margin + slot * LOT
      if (!taken.has(slot)) {
        const seed = hash(`${street}/${slot}`)
        block(x + 1, ground - 1, LOT - 2, 1, 0x2c6b45)
        tree(x + 2 + (seed % 2), ground - 1, seed)
        tree(x + 7 + ((seed >>> 3) % 3), ground - 1, seed >>> 2)
      }
      const lamp = x + LOT - 1
      block(lamp, ground - 6, 1, 6, 0x3b3f55)
      dot(lamp, ground - 7, 0xfff0b0)
      dot(lamp - 1, ground - 7, 0xb89a5c)
    }
  }

  const names: { lot: Lot; x: number; row: number }[] = []
  for (const lot of city.lots) {
    const { table, width } = lot
    const ground = lot.street * STREET * 2 + GROUND
    const corner = margin + lot.slot * LOT
    const left = corner + 1 + Math.floor((11 - width) / 2)
    const isBurning = table.errors > 0
    const wall = isBurning ? shade(lot.wall, 0.55) : lot.wall
    const share = table.runs / busiest
    const isHouse = lot.floors === 1
    const height = isHouse ? 6 : lot.floors * 3 + 2
    const roof = ground - height
    const edge = table.name === selected ? 0xffffff : near.has(table.name) ? 0x5ce1e6 : null
    names.push({ lot, x: corner, row: (ground + 2) / 2 })

    block(left, roof, width, height, wall)
    block(left, roof, 1, height, shade(wall, 1.25))
    block(left + width - 1, roof, 1, height, shade(wall, 0.7))

    const light = (seed: number) => {
      if (share > 0 && seed % 100 < 35 + 65 * share) return LIT[(seed >>> 7) % 2]!

      return seed % 100 < 12 ? DIM : DARK
    }

    if (isHouse) {
      const tiles = edge ?? ROOFS[hash(table.name) % ROOFS.length]!
      for (let step = 0; step < 4; step++) block(left - 1 + step, roof - 1 - step, width + 2 - step * 2, 1, step % 2 ? shade(tiles, 0.85) : tiles)
      block(left + width - 2, roof - 5, 1, 3, 0x6e5a58)
      if (share > 0) dot(left + width - 2 + (Math.floor(frame / 3) % 2), roof - 7 - (frame % 3), 0x7d7f95)
      const seed = hash(`${table.name}w`)
      block(left + 1, ground - 4, 2, 2, light(seed))
      block(left + width - 3, ground - 4, 2, 2, light(seed >>> 4))
      block(left + 3, ground - 4, 1, 4, 0x3a2a24)
    } else {
      block(left, roof, width, 1, edge ?? shade(wall, 1.45))
      for (let floor = 0; floor < lot.floors; floor++) for (let x = 1; x < width - 1; x += 2) {
        const y = ground - 4 - floor * 3
        if (floor === 0 && x === Math.floor(width / 2 / 2) * 2 + 1) block(left + x, ground - 3, 1, 3, 0x2a1d1a)
        else block(left + x, y, 1, 2, light(hash(`${table.name}${floor}/${x}`)))
      }
      if (lot.floors >= 6) {
        block(left + Math.floor(width / 2), roof - 4, 1, 4, 0x8a8fa8)
        if (frame % 6 < 3) dot(left + Math.floor(width / 2), roof - 4, 0xff4040)
      } else if (hash(table.name) % 2) block(left + 1, roof - 2, 3, 2, shade(wall, 0.6))
    }
    if (edge !== null) {
      block(left - 1, roof, 1, height, edge)
      block(left + width, roof, 1, height, edge)
    }

    if (isBurning) {
      for (let x = 0; x < width; x++) {
        const tall = 2 + (hash(`${table.name}${x}:${frame}`) % 5)
        for (let y = 0; y < tall; y++) dot(left + x, roof - y + 1, y < 2 ? 0xffe066 : y < 4 ? 0xff9a2e : 0xe8432e)
      }
      for (let puff = 0; puff < 3; puff++) dot(left + ((frame + puff * 3) % width), roof - 6 - ((frame + puff * 2) % 5), 0x55576b)
    } else if (table.pending) {
      const mast = left + width
      const jib = Math.max(ground - 26, roof - 9)
      block(mast, jib, 1, ground - jib, 0xf2b01e)
      block(mast - 9, jib, 12, 1, 0xf2b01e)
      block(mast + 2, jib + 1, 1, 2, 0x8a8fa8)
      const swing = Math.floor(frame / 4) % 10
      const hook = mast - 2 - (swing < 5 ? swing : 10 - swing)
      block(hook, jib + 1, 1, 2, 0xb8bccb)
      block(hook, jib + 3, 1, 1, 0xff7a3d)
    } else if (isHouse) tree(corner + 10, ground, hash(table.name))
  }

  // Somebody is always out.
  for (let street = 0; street < city.streets; street++) {
    const ground = street * STREET * 2 + GROUND
    const x = (hash(`walk${street}`) + Math.floor(frame / 2)) % columns
    dot(x, ground - 2, 0xf0c8a0)
    dot(x, ground - 1, 0xd05a7a)
  }

  // A car is as many queries as the busiest table makes of it; at rest, none.
  const car = (x: number, y: number, color: number, goesRight: boolean, isStuck: boolean) => {
    block(x + 1, y, 2, 1, shade(color, 0.75))
    block(x, y + 1, 4, 1, color)
    dot(goesRight ? x + 3 : x, y + 1, 0xfff3b0)
    dot(goesRight ? x : x + 3, y + 1, isStuck && frame % 4 < 2 ? 0xff2020 : 0xb02a2a)
  }
  for (let street = 0; street < city.streets; street++) {
    const road = street * STREET * 2 + GROUND + 4
    const here = city.lots.filter(lot => lot.street === street)
    const cars = Math.min(Math.floor(columns / 12), here.reduce((sum, lot) => sum + Math.ceil((3 * lot.table.runs) / busiest), 0))
    for (let one = 0; one < cars; one++) {
      const seed = hash(`car${street}/${one}`)
      const goesRight = one % 2 === 0
      const way = (Math.floor((one * (columns + 6)) / cars) + (seed % 5) + frame) % (columns + 6)
      car(goesRight ? way - 5 : columns - way, goesRight ? road + 2 : road, CARS[seed % CARS.length]!, goesRight, false)
    }
    for (const lot of here) {
      const corner = margin + lot.slot * LOT
      if (lot.table.repeats > 0) for (let one = 0; one < 5; one++) car(corner - 2 + Math.floor(one / 2) * 5 + (one % 2) * 2, one % 2 ? road : road + 2, 0xc8423c, one % 2 === 0, true)
      if (lot.table.errors > 0) {
        block(corner + 2, road, 8, 2, 0xd42a2a)
        block(corner + 3, road, 5, 1, 0xe8e8ec)
        dot(corner + 9, road, frame % 2 ? 0x3d7bff : 0xff4040)
      }
    }
  }

  const words = new Uint32Array(columns * rows * 3)
  const upper = '▀'.codePointAt(0)!
  for (let y = 0; y < rows; y++) for (let x = 0; x < columns; x++) {
    const at = (y * columns + x) * 3
    words[at] = upper
    words[at + 1] = pixels[y * 2 * columns + x]!
    words[at + 2] = pixels[(y * 2 + 1) * columns + x]!
  }

  for (const { lot, x, row } of names) {
    const room = LOT - 1
    const { name } = lot.table
    const shown = name.length > room ? `${name.slice(0, room - 1)}…` : name
    const isSelected = name === selected
    const start = x + Math.floor((room - shown.length) / 2)
    ;[...shown].forEach((letter, index) => {
      if (start + index >= columns) return
      const at = (row * columns + start + index) * 3
      words[at] = /^[\x20-\x7e…]$/.test(letter) ? letter.codePointAt(0)! : 63
      words[at + 1] = isSelected ? 0x12131c : lot.table.errors > 0 ? 0xff7a66 : lot.table.repeats > 0 || lot.table.pending ? 0xffc65c : near.has(name) ? 0x5ce1e6 : 0xb9bed6
      words[at + 2] = isSelected ? 0xffffff : PAVING
    })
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
    const x = lot.slot * lotWidth + 10
    const ground = (lot.street + 1) * street - 30
    const w = lot.width * 7
    const h = lot.floors * 13
    const about = `${table.name}: ${table.rows}`
    let house = `<title>${escape(about)}</title><rect x="${x}" y="${ground - h}" width="${w}" height="${h}" fill="${hex(table.errors > 0 ? 0x7a2d22 : lot.wall)}"/>`

    let lights = ''
    for (let floor = 0; floor < lot.floors; floor++) for (let pane = 0; pane < Math.floor(w / 14); pane++)
      if (table.runs > 0 && hash(`${table.name}${floor}/${pane}`) % 100 < 15 + (85 * table.runs) / busiest) lights += `M${x + 5 + pane * 14} ${ground - 10 - floor * 13}h6v6h-6z`
    if (lights) house += `<path d="${lights}" fill="${hex(LIT[0]!)}"/>`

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

  const open = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" width="${width}" height="${height}"><rect width="${width}" height="${height}" fill="${hex(SKY[1]!)}"/>`
  // The element takes 131072 characters: houses at the end go before it is refused.
  let body = ''
  for (const part of parts) {
    if (open.length + body.length + part.length > 130000) break
    body += part
  }

  return `${open}${body}</svg>`
}
