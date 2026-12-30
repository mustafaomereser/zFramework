// What a developer new to the framework gets wrong, and what costs them data.

const TERMINAL = String.raw`\bphp(?:\.exe)?["']?\s[^|;&\n]*\bterminal["']?\s+[^|;&\n]*`

const RISKY: [RegExp, string][] = [
  [new RegExp(TERMINAL + String.raw`\bdb\s+migrate\b[^|;&\n]*--fresh\b`), 'db migrate --fresh drops every table and its data.'],
  [new RegExp(TERMINAL + String.raw`\bdb\s+diff\b[^|;&\n]*--prune\b`), 'db diff --prune drops tables and columns that have no migration.'],
  [new RegExp(TERMINAL + String.raw`\bdb\s+restore\b`), 'db restore writes a backup over the database.'],
  [new RegExp(TERMINAL + String.raw`\bsecurity\s+key\b[^|;&\n]*--regen\b`), 'A new crypt key signs everybody out, and nothing encoded with the old one can be read.'],
  [new RegExp(TERMINAL + String.raw`\bupdate\b(?![^|;&\n]*--check\b)`), 'terminal update replaces the framework core.'],
  [/\btaskkill\b[^|;&\n]*\/im\s+php/i, 'This stops every php on the machine, other projects included.'],
]

const MIGRATE = new RegExp(TERMINAL + String.raw`\bdb\s+migrate\b`)

/** Why a command should be the person's to allow, or null. */
export function risk(command: string): string | null {
  return RISKY.find(([pattern]) => pattern.test(command))?.[1] ?? null
}

export function isMigrate(command: string): boolean {
  return MIGRATE.test(command)
}

// `@@if` is how a template prints a literal one.
const DIRECTIVE = /(?<![@\w.])@(for|endfor|while|endwhile|switch|endswitch|auth|endauth|guest|endguest|csrf|method|push|endpush|stack|component|endcomponent|each|error|enderror)\b/

const INSTEAD: Record<string, string> = {
  csrf: '<?= csrf() ?>',
  method: "<?= inputMethod('PATCH') ?>",
  for: '<?php for (...): ?>',
  while: '<?php while (...): ?>',
}

/** Laravel habits in what was just written to a PHP file; empty when there are none. */
export function habits(path: string, text: string): string[] {
  const file = path.replace(/\\/g, '/')
  const isView = /\/(resource\/views|modules\/[^/]+\/views)\//.test(file)
  const isOurs = isView || /\/(App|modules|route|database)\//.test(file)
  if (!isOurs || !file.endsWith('.php')) return []

  const found: string[] = []

  if (/^\s*use\s+Illuminate\\/m.test(text)) found.push('There is no Illuminate here: the classes are under zFramework\\Core.')

  if (/Route::resource\([^;]*\)\s*->\s*(only|except|names|parameters)\s*\(/.test(text)) found.push('Route::resource() takes no options: write the routes you need one by one.')
  if (/Route::apiResource\s*\(/.test(text)) found.push('There is no Route::apiResource(): Route::resource(), under a group with noCSRF().')
  if (/Route::prefix\s*\(/.test(text)) found.push('The prefix is Route::pre(), not Route::prefix().')

  if (/\bAuth::user\(\)\s*\??->\s*\w/.test(text)) found.push("Auth::user() is an array: Auth::user()['name'].")

  // Only variables this very text filled from a query: anything else may be an object.
  const rows = new Set<string>()
  for (const match of text.matchAll(/\$(\w+)\s*=\s*[^;=]*->(?:first|find|findOrFail|firstOrFail)\s*\([^;]*;/g)) rows.add(match[1]!)
  const lists = new Set<string>()
  for (const match of text.matchAll(/\$(\w+)\s*=\s*[^;=]*->get\s*\(\s*\)\s*;/g)) lists.add(match[1]!)
  for (const match of text.matchAll(/foreach\s*\(\s*\$(\w+)\s+as\s+(?:\$\w+\s*=>\s*)?\$(\w+)\s*\)/g)) if (lists.has(match[1]!)) rows.add(match[2]!)
  for (const name of rows) {
    const used = new RegExp(String.raw`\$${name}\s*\??->\s*(\w+)`).exec(text)
    if (used) found.push(`Rows are arrays: $${name}['${used[1]}'], not $${name}->${used[1]}.`)
  }

  if (isView) {
    const directive = DIRECTIVE.exec(text)?.[1]
    if (directive) found.push(`@${directive} does not exist and is printed into the page${INSTEAD[directive] ? `: write ${INSTEAD[directive]}` : ''}.`)
  } else if (/extends\s+Controller\b/.test(text) && /function\s+destroy\s*\(/.test(text)) found.push('Route::resource() dispatches to delete(), not destroy().')

  return found
}
