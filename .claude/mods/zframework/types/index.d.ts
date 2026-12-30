/** What `php terminal inspect status --json` answers. */
export type ZfError = {
  id: string
  at: number
  class: string
  message: string
  url: string
  where: string
  sql: string
  count: number
}

export type ZfMigrations = {
  error: string | null
  create: string[]
  add: string[]
  change: string[]
  index: string[]
  drop: string[]
}

export type ZfQuery = {
  source: string
  query: string
  url: string
  times: number
  distinct: number
  total_ms: number
}

export type ZfStatus = {
  lang: string | null
  errors: ZfError[]
  migrations: Record<string, ZfMigrations>
  queries: ZfQuery[]
}

/** What `php terminal inspect map --json` answers. */
export type ZfTable = {
  name: string
  connection: string
  rows: number
  bytes: number
  runs: number
  ms: number
  repeats: number
  errors: number
  pending: boolean
}

export type ZfMap = {
  lang: string | null
  tables: ZfTable[]
  relations: [string, string][]
  errors: number
}

export type ZfMigrateRun = { isRunning: boolean; hasFailed: boolean; lines: string[] }

declare module 'claude-code' {
  interface PluginState {
    zframework: {
      status: Shaped<ZfStatus | null>
      /** Why the last `php terminal inspect` said nothing. */
      failure: string | null
      /** Errors up to this moment (ms) are dealt with. */
      cleared: number
      isAsking: boolean
      migrate: Shaped<ZfMigrateRun | null>
      map: Shaped<ZfMap | null>
      selected: string | null
    }
  }
}
