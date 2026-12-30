import { expect, mock, test } from 'claude-code/testing'
import type { On } from 'claude-code'

import { plan, raster, svg } from '../hooks/city'
import { habits, isMigrate, risk } from '../hooks/guard'
import type { ZfMap, ZfStatus, ZfTable } from '../types'

const table = (name: string, more: Partial<ZfTable> = {}): ZfTable => ({ name, connection: 'local', rows: 0, bytes: 0, runs: 0, ms: 0, repeats: 0, errors: 0, pending: false, ...more })

const STATUS: ZfStatus = {
  lang: 'tr',
  errors: [{ id: '2026-a.html', at: 2000, class: 'PDOException', message: 'no `such` column', url: 'GET /x', where: 'App/Models/Post.php:12', sql: 'SELECT * FROM `posts`', count: 2 }],
  migrations: { local: { error: null, create: [], add: ['posts.slug'], change: [], index: [], drop: ['posts.old'] } },
  queries: [{ source: 'App/X.php:9', query: 'SELECT * FROM posts', url: 'GET /list', times: 40, distinct: 40, total_ms: 12 }],
}

const MAP: ZfMap = {
  lang: 'tr',
  tables: [table('users', { rows: 12000, runs: 9 }), table('posts', { rows: 40 }), table('logs', { pending: true }), table('carts', { repeats: 40, runs: 3 })],
  relations: [['posts', 'users']],
  errors: 0,
}

const PANE = {
  plugin: 'zframework',
  component: 'Pane',
  props: { title: 'zFramework', isFocused: false, bodyColumns: 80, placement: 'dock', scroll: { offset: 0, bodyRows: 40 }, view: {} },
} as const

type Seen = { settle: () => Promise<void>; runs: string[][]; prompts: { text: string; consent?: string }[] }

/** A project whose `php terminal` answers from here. */
function project(on: On, status: ZfStatus = STATUS): Seen {
  const clock = mock.clock(on, { now: 5000000 })
  const seen: Seen = { settle: () => clock.settle(), runs: [], prompts: [] }
  on('command.register', (_, e) => ({ value: { command: e.name } }))
  on('ui.open', () => ({ value: { isPlaced: true } }))
  on('ui.toast', () => ({ value: undefined }))
  on('fs.exists', () => ({ value: true }))
  on('fs.list', () => ({ value: [] }))
  on('store.get', () => ({ value: undefined }))
  on('store.set', () => ({ value: undefined }))
  on('session.start', (_, e) => ({ cwd: e.cwd }))
  on('process.run', (_, e) => {
    seen.runs.push([...e.argv])
    const what = e.argv.includes('map') ? MAP : status
    const stdout = e.argv.includes('migrate') ? 'migrate complete.' : `\n\n\njson:${JSON.stringify(what)}\n`

    return { value: { exitCode: 0, stdout, stderr: '', isStdoutTruncated: false, isStderrTruncated: false } }
  })
  on('prompt.submit', (_, e) => {
    seen.prompts.push({ text: e.text })

    return { text: e.text }
  })

  return seen
}

const typed = { origin: { kind: 'composer' }, presentation: { isFullscreen: false, columns: 120 } } as const
const start = { cwd: '/app', surface: 'terminal', isInteractive: true } as const

test('the panel lists what is wrong, on every surface', async ($, on) => {
  project(on)
  await $.session.start(start)
  await $.command.run({ command: 'zf', args: '', ...typed })

  for (const surface of ['terminal', 'desktop', 'vscode', 'mobile'] as const) {
    const ui = await $.ui.mount({ ...PANE, requestId: 'zframework', surface })
    expect(await ui.find({ type: 'Text', text: /no such column/ })).toBeDefined()
    expect(await ui.find({ type: 'Text', text: /slug/ })).toBeDefined()
    expect(await ui.find({ type: 'Text', text: /SİLİNİYOR/ })).toBeDefined()
    expect(await ui.find({ type: 'Text', text: /40 kez/ })).toBeDefined()
    await ui.unmount()
  }
})

test('Fix hands the error over, with the report to read', async ($, on) => {
  const seen = project(on)
  await $.session.start(start)
  await $.command.run({ command: 'zf', args: '', ...typed })
  const ui = await $.ui.mount({ ...PANE, requestId: 'zframework', surface: 'terminal' })
  await ui.press({ key: 'fix-2026-a.html' })
  expect(seen.prompts.length).toBe(1)
  expect(seen.prompts[0]!.text).toContain('App/Models/Post.php:12')
  expect(seen.prompts[0]!.text).toContain('inspect error 2026-a.html')
})

test('a migrate that drops a column is asked twice, and cancel runs nothing', async ($, on) => {
  const seen = project(on)
  await $.session.start(start)
  await $.command.run({ command: 'zf', args: '', ...typed })
  const ui = await $.ui.mount({ ...PANE, requestId: 'zframework', surface: 'terminal' })
  const migrated = () => seen.runs.filter(argv => argv.includes('migrate')).length

  await ui.press({ key: 'migrate' })
  expect(migrated()).toBe(0)
  await ui.press({ key: 'cancel' })
  expect(migrated()).toBe(0)

  await ui.press({ key: 'migrate' })
  await ui.press({ key: 'migrate-drop' })
  expect(migrated()).toBe(1)
})

test('the city draws, and next walks it', async ($, on) => {
  const seen = project(on)
  await $.session.start(start)
  await $.command.run({ command: 'zf-city', args: '', ...typed })
  await seen.settle()
  for (const surface of ['terminal', 'desktop', 'vscode', 'mobile'] as const) {
    const ui = await $.ui.mount({ ...PANE, requestId: 'zframework-city', surface })
    if (!(await ui.find({ type: surface === 'terminal' ? 'Raster' : 'Svg' }))) throw new Error('no drawing on ' + surface)
    await ui.press({ key: 'next' })
    if (!(await ui.find({ type: 'Text', text: /satır/ }))) throw new Error('no text on ' + surface)
    await ui.unmount()
  }
})

test('a fire in the city is handed over, and Clear puts it out', async ($, on) => {
  const seen = project(on)
  await $.session.start(start)
  await $.command.run({ command: 'zf-city', args: '', ...typed })
  await seen.settle()
  const ui = await $.ui.mount({ ...PANE, requestId: 'zframework-city', surface: 'terminal' })
  expect(await ui.find({ type: 'Text', text: /posts no such column/ })).toBeDefined()
  await ui.press({ key: 'fire-2026-a.html' })
  expect(seen.prompts.length).toBe(1)

  const panel = await $.ui.mount({ ...PANE, requestId: 'zframework', surface: 'terminal' })
  await panel.press({ key: 'clear' })
  expect(await ui.find({ key: 'fire-2026-a.html' })).toBe(undefined)
})

test('the guard asks in the session, and the lint reaches Claude', async ($, on) => {
  project(on)
  on('tool.check', () => ({ decision: 'allow' }))
  on('tool.call', () => ({ result: 'written' }) as never)
  await $.session.start(start)

  const check = (tool: 'Bash' | 'PowerShell', command: string) => $.tool.check({ tool, input: { command } } as never)
  expect((await check('Bash', 'php terminal db migrate --fresh')).decision).toBe('ask')
  expect((await check('PowerShell', 'php terminal update')).decision).toBe('ask')
  // STATUS has a column to drop.
  expect(await check('Bash', 'php terminal db migrate')).toMatchObject({ decision: 'ask', reason: 'This migrate drops, with the data in them: posts.old.' })
  expect((await check('Bash', 'php terminal db diff')).decision).toBe('allow')

  const wrote = await $.tool.call({ tool: 'Write', file_path: '/app/App/X.php', content: '<?php echo Auth::user()->name;' } as never)
  expect(JSON.stringify(wrote)).toContain('not Laravel')
})

test('outside a project nothing is drawn and nothing is run', async ($, on) => {
  let runs = 0
  on('command.register', (_, e) => ({ value: { command: e.name } }))
  on('fs.exists', () => ({ value: false }))
  on('session.start', (_, e) => ({ cwd: e.cwd }))
  on('process.run', () => {
    runs += 1

    return { deny: 'no' }
  })
  await $.session.start(start)
  expect((await $.command.run({ command: 'zf', args: '', ...typed })).text).toMatch(/not a zFramework/)
  expect(runs).toBe(0)
})

test('what loses data is asked about, what does not is left alone', () => {
  for (const command of [
    'php terminal db migrate --fresh --seed',
    'cd /app && php terminal db migrate --module=blog --fresh',
    'php.exe terminal db diff --prune',
    'php terminal db restore',
    'php terminal update',
    'php terminal security key --regen',
    'taskkill /F /IM php.exe',
  ]) expect(risk(command)).not.toBe(null)

  for (const command of ['php terminal db migrate', 'php terminal db diff', 'php terminal update --check', 'grep -rn "db migrate --fresh" README.md', 'php terminal tests run db', 'taskkill /PID 12']) expect(risk(command)).toBe(null)

  expect(isMigrate('php terminal db migrate --seed')).toBe(true)
  expect(isMigrate('git commit -m "db migrate"')).toBe(false)
})

test('Laravel habits are caught, the framework\'s own code is not', () => {
  const app = '/p/App/Controllers/X.php'
  expect(habits(app, '$post = (new Post)->find(1);\nreturn $post->title;')[0]).toContain("$post['title']")
  expect(habits(app, '$posts = $this->post->get();\nforeach ($posts as $post) echo $post->title;')[0]).toContain("$post['title']")
  expect(habits(app, 'echo Auth::user()->name;').length).toBe(1)
  expect(habits('/p/route/web.php', "Route::resource('/x', X::class)->only(['index']);").length).toBe(1)
  expect(habits('D:\\p\\resource\\views\\app\\x.php', '<form>@csrf</form>')[0]).toContain('csrf()')

  expect(habits(app, "$post = (new Post)->find(1);\n$post['update'](['a' => 1]);")).toEqual([])
  expect(habits(app, '$post = new Post;\n$post->where(1)->first();')).toEqual([])
  expect(habits('/p/resource/views/app/x.php', '@foreach($a as $b) @endforeach @media print {} @@for me@each.com')).toEqual([])
  expect(habits('/p/zFramework/Core/X.php', 'Auth::user()->name')).toEqual([])
})

test('the city fits whatever it is given', () => {
  const many: ZfMap = { lang: null, errors: 0, relations: [], tables: Array.from({ length: 400 }, (_, i) => table(`table_${i}`, { rows: i, errors: i === 3 ? 1 : 0, runs: i })) }
  for (const columns of [5, 44, 150, 220]) {
    const city = plan(many, columns)
    const drawn = raster(city, many, 'table_3', 1)
    expect(drawn.rows <= 256 && drawn.columns <= 512).toBe(true)
    expect(city.lots.length + city.cut).toBe(400)
    expect(city.lots.some(lot => lot.table.name === 'table_3')).toBe(true)

    // The engine draws a cell from at most 1024 pairs of colors.
    const words = new Uint32Array((Uint8Array as unknown as { fromBase64(text: string): Uint8Array }).fromBase64(drawn.cells).buffer)
    const pairs = new Set<string>()
    for (let at = 0; at < words.length; at += 3) pairs.add(`${words[at + 1]}/${words[at + 2]}`)
    expect(pairs.size < 1024).toBe(true)
  }

  const evil: ZfMap = { ...many, tables: [table('a"><script>')] }
  const markup = svg(plan(evil, 99), evil, null)
  expect(markup.includes('<script>')).toBe(false)
  expect(svg(plan(many, 99), many, null).length <= 131072).toBe(true)
})
