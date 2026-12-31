<?php

namespace zFramework\Kernel\Modules;

use zFramework\Core\Facades\DB as FacadesDB;
use zFramework\Kernel\Helpers\Ask;
use zFramework\Kernel\Helpers\MySQLBackup;
use zFramework\Kernel\Terminal;
use zFramework\Run;

class Db
{
    static $db;
    static $dbname;
    static $tables = null;
    static $all_modules = [];

    public static function begin($methods)
    {
        if (!in_array(@Terminal::$commands[1], $methods)) return Terminal::text('[color=red]You must select in method list: ' . implode(', ', $methods) . '[/color]');

        # --db is what the docblocks advertise and what parseCommands() stores, dashes
        # and all; the bare key is kept so anything already typed that way still works.
        self::connectDB(Terminal::$parameters['--db'] ?? Terminal::$parameters['db'] ?? array_keys($GLOBALS['databases']['connections'])[0]);
        self::$all_modules = array_column(Run::findModules(base_path('/modules'))::$modules, 'module');
        self::{Terminal::$commands[1]}();
    }

    /**
     * PDO driver name of the current connection - the migration speaks two
     * dialects, and this is how it picks (see pg()).
     */
    private static ?string $driver = null;

    private static function pg(): bool
    {
        return self::$driver === 'pgsql';
    }

    private static function connectDB($db)
    {
        self::$db                = new FacadesDB($db);
        self::$db->ignoreAnalyze = true;
        self::$driver            = self::$db->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        $previous     = self::$dbname;
        self::$dbname = self::$db->dbname;

        # $tables lists what exists in the database we are connected to, so it stops
        # being an answer the moment that changes. migrate() reconnects per migration
        # class, and a stale list reported a table missing - which is how a populated
        # table in the second database met DROP TABLE IF EXISTS without --fresh.
        # Compared rather than cleared: one query per database, not per migration.
        if ($previous !== self::$dbname) self::$tables = null;
    }

    /**
     * A column definition as ALTER COLUMN statements - PostgreSQL has no
     * MODIFY; type, nullability and default each travel alone. USING makes
     * the type change explicit, so int-to-text and back both work.
     *
     * @param string $table
     * @param string $column
     * @param array  $data The definition the switch above built.
     * @return array
     */
    private static function pgModify(string $table, string $column, array $data): array
    {
        $statements = [];
        $primary    = isset($data['index']); # an identity has no default, a key no null

        # Off first: a default the new type cannot take would stop the change. What the
        # definition does not say is taken away, as MySQL's MODIFY does.
        if (!$primary) $statements[] = "ALTER TABLE $table ALTER COLUMN $column DROP DEFAULT";

        if ($type = trim((string) @$data['type'])) $statements[] = "ALTER TABLE $table ALTER COLUMN $column TYPE $type USING $column::$type";

        if (!$primary) $statements[] = "ALTER TABLE $table ALTER COLUMN $column " . (str_contains($data['nullstatus'] ?? '', 'NOT') ? 'SET NOT NULL' : 'DROP NOT NULL');

        if (isset($data['default'])) {
            $default = trim(preg_replace('/^\s*DEFAULT\s*/i', '', $data['default']));
            if ($default !== '' && strtoupper($default) !== 'NULL') $statements[] = "ALTER TABLE $table ALTER COLUMN $column SET DEFAULT $default";
        }

        return $statements;
    }

    /**
     * Compared the way the server reports them: `utf8` is utf8mb3 on newer servers.
     */
    private static function collationName(string $collation): string
    {
        return preg_replace('/^utf8_/', 'utf8mb3_', strtolower($collation));
    }

    /**
     * May text in this character set be rewritten into that one? The same set keeps
     * its bytes; ascii and utf8mb3 are subsets of utf8mb4. Anything else can turn
     * characters into `?` without an error, whatever sql_mode says.
     */
    private static function charsetSafe(string $from, string $to): bool
    {
        $from = strtok(self::collationName($from . '_'), '_');
        $to   = strtok(self::collationName($to . '_'), '_');

        return $from === $to || ($to === 'utf8mb4' && in_array($from, ['ascii', 'utf8mb3']));
    }

    /**
     * Character set and collation of a table's text columns, by lower-cased name.
     */
    private static function columnCharsets(string $table): array
    {
        $charsets = [];
        foreach (self::$db->prepare("SELECT COLUMN_NAME AS name, CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :dbname AND TABLE_NAME = :t AND COLLATION_NAME IS NOT NULL", ['dbname' => self::$dbname, 't' => $table])->fetchAll(\PDO::FETCH_ASSOC) as $row)
            $charsets[strtolower($row['name'])] = ['charset' => $row['charset'], 'collation' => $row['collation']];

        return $charsets;
    }

    /**
     * What differs between an existing table and its migration's collations, and
     * which of it may be converted. A change of character set that could lose data
     * lands in `refused`. Without a $charset only a column's own charset: counts.
     *
     * @return array{differs: string[], refused: string[], convert: array{columns: array<string, true>, default: bool}}
     */
    private static function charsetDifferences(string $table, ?string $charset, array $columns, ?string $prefix = null): array
    {
        $found = self::$db->prepare("SELECT TABLE_COLLATION AS collation FROM information_schema.TABLES WHERE TABLE_SCHEMA = :dbname AND TABLE_NAME = :t", ['dbname' => self::$dbname, 't' => $table])->fetch(\PDO::FETCH_ASSOC);
        $convert = ['columns' => [], 'default' => false];
        $differs = $refused = [];

        if ($charset && $found && self::collationName($found['collation']) !== self::collationName($charset)) {
            if (self::charsetSafe($found['collation'], $charset)) $convert['default'] = true;
            else $refused[] = "table default {$found['collation']} -> $charset";
            $differs[] = "table default {$found['collation']} -> $charset";
        }

        $current = self::columnCharsets($table);
        foreach ($columns as $name => $parameters) {
            if (!is_array($parameters)) continue;

            $text = false;
            $want = $charset;
            foreach ($parameters as $parameter) {
                $switch = explode(':', (string) $parameter);
                if (in_array($switch[0], ['text', 'longtext', 'varchar', 'char', 'uuid'])) $text = true;
                if ($switch[0] === 'charset' && isset($switch[1])) $want = $switch[1];
            }

            $name = strtolower(($prefix ? $prefix . "_" : '') . $name);
            if (!$want || !$text || !isset($current[$name]) || self::collationName($current[$name]['collation']) === self::collationName($want)) continue;

            $differs[] = "$name {$current[$name]['collation']} -> $want";
            if (self::charsetSafe($current[$name]['charset'], $want)) $convert['columns'][$name] = true;
            else $refused[] = "$name {$current[$name]['collation']} -> $want";
        }

        return ['differs' => $differs, 'refused' => $refused, 'convert' => $convert];
    }

    /**
     * Say what differs on the way through a migrate. Without --convert-charset that
     * is all it does; with it, the answer is what migrate() converts.
     *
     * @return array{columns: array<string, true>, default: bool, pending?: bool}
     */
    private static function charsetDrift(string $table, string $charset, array $columns, ?string $prefix, bool $apply): array
    {
        ['differs' => $differs, 'refused' => $refused, 'convert' => $convert] = self::charsetDifferences($table, $charset, $columns, $prefix);

        if (!$differs) return $convert;

        if (!$apply) Terminal::text("[color=yellow]`" . self::$dbname . ".$table` charset differs from its migration: " . implode(', ', $differs) . ".[/color]");

        if ($refused) Terminal::text("[color=red]`" . self::$dbname . ".$table` refused, the character set would change and text could be lost: " . implode(', ', $refused) . ". Convert it by hand after a backup.[/color]");

        # Reported only: `pending` is what the reminder at the end of the run counts.
        return $apply ? $convert : ['columns' => [], 'default' => false, 'pending' => $convert['columns'] || $convert['default']];
    }

    /**
     * The CHARACTER SET / COLLATE part of a column's ADD or MODIFY.
     *
     * Left out, MODIFY moves the column to the table's default - so a migration
     * that only changed a default also changed the column's collation, and rewrote
     * its text if the default was another character set. What the migration asks
     * for is written; a change that could lose data is not, and the column stays
     * exactly as it is.
     */
    private static function charsetClause(string $table, string $column, array $data, ?string $charset, array $current): string
    {
        if (!preg_match('/\b(VARCHAR|CHAR|TEXT|LONGTEXT)\b/i', (string) ($data['type'] ?? ''))) return (string) ($data['charset'] ?? '');

        $want = preg_match('/COLLATE (\S+)/', (string) ($data['charset'] ?? ''), $m) ? $m[1] : $charset;
        $have = $current[strtolower($column)] ?? null;

        if ($have && $want && !self::charsetSafe($have['charset'], $want)) {
            Terminal::text("[color=red]-> `$column` stays {$have['collation']}: $want would change its character set and text could be lost.[/color]");
            $want = null;
        }

        if ($want) return " CHARACTER SET " . strtok($want, '_') . " COLLATE $want ";

        return $have ? " CHARACTER SET {$have['charset']} COLLATE {$have['collation']} " : '';
    }

    private static function table_exists($table = null)
    {
        if (!empty($table)) Terminal::$parameters['table'] = $table;

        if (!self::$tables) {
            # PostgreSQL scopes information_schema by SCHEMA, not database name.
            $tables = self::pg()
                ? self::$db->prepare('SELECT table_name AS "TABLE_NAME" FROM information_schema.tables WHERE table_schema = current_schema()')->fetchAll(\PDO::FETCH_ASSOC)
                : self::$db->prepare("SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema = :dbname", ['dbname' => self::$dbname])->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($tables as $key => $table) $tables[$key] = $table['TABLE_NAME'];
            self::$tables = $tables;
        }

        if (in_array(Terminal::$parameters['table'], self::$tables)) return true;

        # Windows and macOS servers keep `MixedCase` as `mixedcase`, or compare it so. Not
        # found by its bytes, it was dropped and created again - with its rows. On Linux
        # the two are different tables.
        if (self::pg() || !(int) self::$db->prepare('SELECT @@lower_case_table_names')->fetchColumn()) return false;
        return in_array(strtolower(Terminal::$parameters['table']), array_map('strtolower', self::$tables), true);
    }

    # The five below are for Inspect. No doc block: that is what makes a method a command.

    # Every migration of the application and its modules: connection => table => class.
    private static function migrations(): array
    {
        if (!self::$all_modules) self::$all_modules = array_column(Run::findModules(base_path('/modules'))::$modules, 'module');

        $files = [];
        foreach (array_merge([BASE_PATH . '/database/migrations'], array_map(fn($module) => BASE_PATH . "/modules/$module/migrations", self::$all_modules)) as $scan) if (is_dir($scan)) $files = array_merge($files, self::recursiveScanMigrations($scan));

        $found = [];
        foreach ($files as $file) {
            if (!str_ends_with($file, '.php')) continue;
            $class = str_replace(['.php', str_replace('\\', '/', BASE_PATH), '/'], ['', '', '\\'], str_replace('\\', '/', $file));
            if (class_exists($class)) $found[$class::$db][$class::$table][] = new $class;
        }

        return $found;
    }

    # Connect without the error page a server that is down would end the process with.
    private static function reach(string $connection): ?string
    {
        $entry = $GLOBALS['databases']['connections'][$connection] ?? null;
        if (!$entry) return 'not in database/connections.php';

        if (is_array($entry)) try {
            new \PDO($entry[0], $entry[1] ?? null, $entry[2] ?? null, [\PDO::ATTR_TIMEOUT => 2, \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\PDOException $e) {
            $message = $e->getMessage();
            # Windows answers in its own code page.
            return mb_check_encoding($message, 'UTF-8') ? $message : 'no connection (' . $e->getCode() . ')';
        }

        self::connectDB($connection);
        return null;
    }

    # What `db migrate` would do, per connection, without doing it.
    public static function pending(): array
    {
        $pending = [];
        foreach (self::migrations() as $connection => $tables) {
            $state = ['error' => self::reach($connection), 'create' => [], 'add' => [], 'change' => [], 'index' => [], 'drop' => []];
            if ($state['error']) {
                $pending[$connection] = $state;
                continue;
            }

            $columns = $indexes = [];
            $schema  = self::pg() ? 'current_schema()' : 'DATABASE()';
            foreach (self::$db->prepare("SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = $schema")->fetchAll(\PDO::FETCH_NUM) as [$table, $column]) $columns[strtolower($table)][strtolower($column)] = $column;
            foreach (self::$db->prepare(self::pg() ? 'SELECT tablename, indexname FROM pg_indexes WHERE schemaname = current_schema()' : 'SELECT DISTINCT table_name, index_name FROM information_schema.statistics WHERE table_schema = DATABASE()')->fetchAll(\PDO::FETCH_NUM) as [$table, $index]) $indexes[strtolower($table)][strtolower($index)] = true;

            $last = json_decode((string) @file_get_contents(self::$db->cache_dir . '/' . self::$dbname . '/last-migrate.json'), true)['tables'] ?? [];

            foreach ($tables as $table => $classes) {
                $name = strtolower($table);
                if (!isset($columns[$name])) {
                    $state['create'][] = $table;
                    continue;
                }

                $declared = $wanted = $touch = [];
                foreach ($classes as $class) {
                    $own = self::declaredColumns($class, $class::columns());
                    foreach ($own as $column => $parameters) $declared[strtolower($column)] = self::definition($column, $parameters, $wanted, $touch);
                    $wanted = self::withSuggested($class, $wanted, $own);
                }

                # What the last migrate wrote down. A database it never ran on here says nothing.
                $before = array_change_key_case($last[self::pg() ? $name : $table]['columns'] ?? [], CASE_LOWER);
                foreach ($declared as $column => $data) {
                    if (!isset($columns[$name][$column])) $state['add'][] = "$name.$column";
                    elseif (isset($before[$column]) && ($before[$column]['data'] ?? null) != $data) $state['change'][] = "$name.$column";
                }
                foreach (array_diff_key($columns[$name], $declared) as $column) $state['drop'][] = "$name.$column";
                foreach (array_keys($wanted) as $index) if ($wanted[$index] && !isset($indexes[$name][strtolower(self::indexName($name, $index))])) $state['index'][] = "$name $index";
            }

            $pending[$connection] = $state;
        }

        return $pending;
    }

    # table => declared column names, whatever the database has.
    public static function declaredTables(): array
    {
        $declared = [];
        foreach (self::migrations() as $tables) foreach ($tables as $table => $classes) foreach ($classes as $class)
            $declared[$table] = array_merge($declared[$table] ?? [], array_map('strval', array_keys(self::declaredColumns($class, $class::columns()))));

        return $declared;
    }

    # table => rows (the server's estimate) and bytes.
    public static function sizes(string $connection, bool $reachable): array
    {
        if (!$reachable) return [];
        self::connectDB($connection);

        $sizes = [];
        foreach (self::$db->prepare(self::pg()
            ? "SELECT relname, GREATEST(reltuples, 0), pg_total_relation_size(oid) FROM pg_class WHERE relkind IN ('r', 'p') AND relnamespace = current_schema()::regnamespace"
            : "SELECT table_name, table_rows, data_length + index_length FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_NUM) as [$table, $rows, $bytes]) $sizes[$table] = ['rows' => (int) $rows, 'bytes' => (int) $bytes];

        return $sizes;
    }

    # [table, the table it points at] pairs.
    public static function foreignKeys(string $connection): array
    {
        self::connectDB($connection);

        return self::$db->prepare(self::pg()
            ? "SELECT a.relname, b.relname FROM pg_constraint c JOIN pg_class a ON a.oid = c.conrelid JOIN pg_class b ON b.oid = c.confrelid WHERE c.contype = 'f' AND a.relnamespace = current_schema()::regnamespace"
            : 'SELECT table_name, referenced_table_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_schema = DATABASE()')->fetchAll(\PDO::FETCH_NUM);
    }

    # Whether the user the shipped migration seeds is still there with its password.
    public static function defaultAdmin(string $connection): bool
    {
        self::connectDB($connection);

        try {
            $hash = self::$db->prepare("SELECT password FROM users WHERE email = 'admin@localhost.com'")->fetchColumn();
        } catch (\PDOException) {
            return false;
        }

        return is_string($hash) && (password_verify('admin', $hash) || $hash === md5('admin'));
    }

    private static function recursiveScanMigrations($path)
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS)) as $file) if ($file->isFile()) $files[] = $file->getPathname();
        return $files;
    }

    /**
     * A migration's columns() as the table will have them: prefix applied, the
     * timestamps and softDelete shorthands expanded.
     */
    private static function declaredColumns(object $class, array $columns): array
    {
        #region: setting prefix.
        if (isset($class::$prefix)) foreach ($columns as $name => $val) {
            unset($columns[$name]);
            $name = ($class::$prefix ? $class::$prefix . "_" : null) . $name;
            $columns[$name] = $val;
        }
        #endregion

        #region: Setting consts
        $consts = config('model.consts');
        if (strlen($key = array_search('timestamps', $columns))) {
            unset($columns[$key]);
            $columns = ($columns + [
                $consts['updated_at'] => ['required', 'datetime', 'default:CURRENT_TIMESTAMP', 'onupdate'],
                $consts['created_at'] => ['required', 'datetime', 'default:CURRENT_TIMESTAMP'],
            ]);
        }

        if (strlen($key = array_search('softDelete', $columns))) {
            unset($columns[$key]);
            $columns = ($columns + [$consts['deleted_at'] => [
                'date' => ['nullable', 'datetime', 'default'],
                'bool' => ['bool', 'default:1', 'required']
            ][config('model.deleted_at_type') ?? 'date']]);
        }
        #endregion

        return $columns;
    }

    /**
     * Description: List what the database and the migrations disagree on. Changes nothing without --prune.
     * Usage: php terminal db diff [--prune] [--db=default] [--path=sub]
     * @param --prune            (optional) after the list and a Y, drop the tables and columns with no migration
     * @param --db={key}         (optional) compare only this connection, all migrations against it
     * @param --path={subdir}    (optional) sub-path inside migrations folder
     */
    public static function diff()
    {
        $path  = Terminal::$parameters['--path'] ?? null;
        $sub   = 'migrations' . ($path ? "/$path" : null);
        $files = [];

        # Every module, always: a table a module migrates is not an orphan just
        # because the module was not asked about.
        foreach (array_merge([BASE_PATH . "/database/$sub"], array_map(fn($module) => BASE_PATH . "/modules/$module/$sub", self::$all_modules)) as $scan)
            if (is_dir($scan)) $files = array_merge($files, self::recursiveScanMigrations($scan));

        $prune    = in_array('--prune', Terminal::$parameters);
        $unread   = false;
        $declared = [];
        foreach ($files as $file) {
            if (!str_ends_with($file, '.php')) continue;

            $class = str_replace(['.php', BASE_PATH, '/'], ['', '', '\\'], $file);
            if (!class_exists($class)) {
                Terminal::text("[color=red]There are not a $class migrate class.[/color]");
                $unread = true;
                continue;
            }

            $class = new $class;
            if (isset(Terminal::$parameters['--db'])) $class::$db = Terminal::$parameters['--db'];
            # Added, not replaced: two migrations of one table both declare what they declare.
            $declared[$class::$db][$class::$table] = ($declared[$class::$db][$class::$table] ?? []) + array_change_key_case(self::declaredColumns($class, $class::columns()), CASE_LOWER);
            $charsets[$class::$db][$class::$table] = $class::$charset ?? null;
        }

        # A connection nothing migrates has nothing to compare with: every table on it
        # would be listed, and it may well belong to something else entirely.
        if (!$declared) return Terminal::text("[color=red]You haven't a migration to compare with.[/color]");

        # Two connection keys can reach one database, and a table the other key
        # migrates has a migration all the same.
        $migrated = [];
        foreach ($declared as $connection => $tables) if (isset($GLOBALS['databases']['connections'][$connection])) {
            self::connectDB($connection);
            foreach ($tables as $table => $columns) $migrated[self::$dbname][strtolower($table)] = true;
        }

        # A migration that could not be read makes its table look unneeded.
        if ($prune && $unread) {
            Terminal::text('[color=red]--prune refused: a migration above could not be read, and its table would look unneeded. Nothing will be dropped.[/color]');
            $prune = false;
        }

        foreach ($declared as $connection => $tables) {
            if (!isset($GLOBALS['databases']['connections'][$connection])) {
                Terminal::text("[color=red]$connection database is not exists.[/color]");
                continue;
            }

            self::connectDB($connection);
            self::table_exists(array_key_first($tables));

            # Under --path only part of the migrations were read, so the rest of the
            # tables say nothing about having one.
            # Without regard to case: on lower_case_table_names=1 the server answers
            # `users` for a migration that says `Users`.
            $orphanTables = $path ? [] : array_values(array_filter(self::$tables, fn($table) => !isset($migrated[self::$dbname][strtolower($table)])));
            $orphans = $missingTables = $missingColumns = $charsetDiffers = $charsetRefused = [];
            foreach ($tables as $table => $columns) {
                if (!in_array($table, self::$tables)) {
                    $missingTables[] = $table;
                    continue;
                }

                $existing = self::pg()
                    ? self::$db->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t', ['t' => $table])->fetchAll(\PDO::FETCH_COLUMN)
                    : self::$db->prepare("DESCRIBE $table")->fetchAll(\PDO::FETCH_COLUMN);

                foreach ($existing as $column) if (!isset($columns[strtolower($column)])) $orphans[] = [$table, $column];
                foreach (array_diff(array_keys($columns), array_map('strtolower', $existing)) as $column) $missingColumns[] = "$table.$column";

                if (!self::pg()) {
                    $charsetState = self::charsetDifferences($table, $charsets[$connection][$table], $columns);
                    foreach (array_diff($charsetState['differs'], $charsetState['refused']) as $item) $charsetDiffers[] = "$table: $item";
                    foreach ($charsetState['refused'] as $item) $charsetRefused[] = "$table: $item";
                }
            }

            Terminal::text("\n[color=green]`" . self::$dbname . "` ($connection):[/color]");

            $sections = [
                ['Tables with no migration', 'db migrate leaves them alone', 'yellow', $orphanTables],
                ['Columns with no migration', 'the next db migrate of that table asks to drop them', 'red', array_map(fn($orphan) => implode('.', $orphan), $orphans)],
                ['Tables not in the database', 'db migrate creates them', 'blue', $missingTables],
                ['Columns not in the database', 'db migrate adds them', 'blue', $missingColumns],
                ['Charset differs', 'db migrate --convert-charset converts them', 'yellow', $charsetDiffers],
                ['Charset differs, refused', 'the character set would change and text could be lost: by hand, after a backup', 'red', $charsetRefused],
            ];

            if (!$orphanTables && !$orphans && !$missingTables && !$missingColumns && !$charsetDiffers && !$charsetRefused) Terminal::text('[color=dark-gray]No difference.[/color]');

            foreach ($sections as [$title, $note, $color, $items]) if ($items) {
                Terminal::text("[color=$color]{$title}[/color] [color=dark-gray]({$note})[/color]");
                foreach ($items as $item) Terminal::text("[color=$color]-> {$item}[/color]");
            }

            if (!$orphanTables && !$orphans) continue;

            if (!in_array('--prune', Terminal::$parameters)) {
                Terminal::text('[color=dark-gray]db diff --prune drops the tables and columns with no migration, after asking.[/color]');
                continue;
            }

            if ($prune) self::prune($orphanTables, $orphans);
        }
    }

    /**
     * Asks, naming the database, then drops. There is no undo, so there is no flag
     * that skips the question: where nobody can answer, nothing is dropped.
     *
     * @param array $tables  Table names.
     * @param array $columns [table, column] pairs.
     */
    private static function prune(array $tables, array $columns): void
    {
        if (in_array('--web', Terminal::$parameters) || !function_exists('readline')) {
            Terminal::text('[color=red]--prune asks first, and nobody can answer here. Nothing was dropped: run it in a terminal.[/color]');
            return;
        }

        # information_schema lists views as tables, and DROP TABLE does not take one.
        $views = self::pg()
            ? self::$db->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'VIEW'")->fetchAll(\PDO::FETCH_COLUMN)
            : self::$db->prepare("SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema = :dbname AND table_type = 'VIEW'", ['dbname' => self::$dbname])->fetchAll(\PDO::FETCH_COLUMN);

        foreach (array_intersect($tables, $views) as $view) Terminal::text("[color=dark-gray]-> $view is a view, it stays.[/color]");
        $tables = array_values(array_diff($tables, $views));
        if (!$tables && !$columns) return;

        Terminal::text("\n[color=yellow]Take a backup first if you may want these back (db backup).[/color]");
        Ask::do('[color=red]Drop ' . count($tables) . ' table(s) and ' . count($columns) . ' column(s) from `' . self::$dbname . '`? This cannot be undone.[/color]', function () use ($tables, $columns) {
            $q    = self::pg() ? '"' : '`';
            $name = fn(string $identifier) => $q . str_replace($q, $q . $q, $identifier) . $q;

            foreach ($columns as [$table, $column]) try {
                self::$db->prepare('ALTER TABLE ' . $name($table) . ' DROP COLUMN ' . $name($column));
                Terminal::text("[color=yellow]Dropped column: {$table}.{$column}[/color]");
            } catch (\Throwable $e) {
                Terminal::text("[color=red]Column stays: $table.$column - " . $e->getMessage() . '[/color]');
            }

            # A table another one points at can only go after it, and nothing says which
            # comes first: round again while a round dropped something. Foreign key
            # checks stay on, so a table something still points at stays too.
            $errors = [];
            do {
                $dropped = false;
                foreach ($tables as $key => $table) try {
                    self::$db->prepare('DROP TABLE ' . $name($table));
                    Terminal::text("[color=yellow]Dropped table: {$table}[/color]");
                    unset($tables[$key], $errors[$table]);
                    $dropped = true;
                } catch (\Throwable $e) {
                    $errors[$table] = $e->getMessage();
                }
            } while ($dropped && $tables);

            foreach ($errors as $table => $error) Terminal::text("[color=red]Table stays: {$table} - {$error}[/color]");

            self::$tables = null;
            self::$db->forgetScheme();
        });
    }

    /**
     * One column of columns(), as the pieces of its SQL definition in this server's
     * dialect. What it asks for beside the column is added to the two lists.
     *
     * @param string $column
     * @param array  $parameters
     * @param array  $indexes index name => columns
     * @param array  $touch   columns with `onupdate`, where that takes a trigger
     * @return array type, nullstatus, default, index, charset - those that apply
     */
    private static function definition(string $column, array $parameters, array &$indexes, array &$touch): array
    {
        $MySQL_defines      = ['CURRENT_TIMESTAMP'];

        $data = ['type' => 'INT'];

        foreach ($parameters as $parameter) {
            $switch = explode(':', $parameter);
            switch ($switch[0]) {
                case 'primary':
                    # `primary`             -> PRIMARY KEY AUTO_INCREMENT (default)
                    # `primary:noincrement` -> PRIMARY KEY only, for uuid/char/natural keys
                    $data['index'] = " PRIMARY KEY " . (in_array(strtolower($switch[1] ?? ''), ['noincrement', 'noai', 'false']) ? null : "AUTO_INCREMENT ");
                    break;

                case 'required':
                    $data['nullstatus'] = " NOT NULL ";
                    break;

                case 'nullable':
                    $data['nullstatus'] = " NULL ";
                    break;

                case 'unique':
                    $indexes["unique_" . (isset($switch[1]) ? $switch[1] : $column)][] = $column;
                    break;

                case 'index':
                    $indexes["idx_" . (isset($switch[1]) ? $switch[1] : $column)][] = $column;
                    break;

                case 'fulltext':
                    $indexes["fulltext_" . (isset($switch[1]) ? $switch[1] : $column)][] = $column;
                    break;

                # String: start
                case 'text':
                    $data['type'] = " TEXT ";
                    break;

                case 'longtext':
                    $data['type'] = " LONGTEXT ";
                    break;

                case 'varchar':
                    $data['type'] = " VARCHAR(" . ($switch[1] ?? 255) . ") ";
                    break;

                case 'char':
                    $data['type'] = " CHAR(" . ($switch[1] ?? 50) . ") ";
                    break;

                case 'json':
                    $data['type'] = " JSON ";
                    break;

                # Canonical 36-char textual uuid. Pair with `primary:noincrement`
                # and `default:(UUID())` for a self-populating uuid key.
                case 'uuid':
                    $data['type'] = " CHAR(36) ";
                    break;
                # String: end

                # INT: start
                case 'bigint':
                    $data['type'] = " BIGINT ";
                    break;

                case 'int':
                    $data['type'] = " INT ";
                    break;

                case 'smallint':
                    $data['type'] = " SMALLINT ";
                    break;

                case 'tinyint':
                    $data['type'] = " TINYINT ";
                    break;

                case 'bool':
                    $data['type'] = " TINYINT(1) ";
                    break;

                case 'decimal':
                    $data['type'] = " DECIMAL ";
                    break;

                case 'float':
                    $data['type'] = " FLOAT ";
                    break;

                case 'real':
                    $data['type'] = " REAL ";
                    break;

                # INT: end

                # Date: start
                case 'date':
                    $data['type'] = " DATE ";
                    break;

                case 'datetime':
                    $data['type'] = " DATETIME ";
                    break;

                case 'time':
                    $data['type'] = " TIME ";
                    break;
                # Date: end

                case 'default':
                    # `default:(EXPRESSION)` passes through verbatim: MySQL 8.0.13+ requires
                    # function defaults to be wrapped in parentheses, e.g. `default:(UUID())`.
                    if (isset($switch[1]) && str_starts_with($switch[1], '(')) $data['default'] = " DEFAULT " . implode(':', array_slice($switch, 1)) . " ";
                    else $data['default'] = " DEFAULT" . ((isset($switch[1]) && strlen($switch[1])) ? (!in_array($switch[1], $MySQL_defines) ? ((is_numeric($switch[1]) ? " " . $switch[1] : " '" . (self::pg() ? str_replace("'", "''", $switch[1]) : addslashes($switch[1])) . "' ")) : (" " . $switch[1])) : ' NULL') . " ";
                    break;

                case 'charset':
                    $data['charset'] =  " CHARACTER SET " . strtok($switch[1], '_') . " COLLATE " . $switch[1] . " ";
                    break;

                case 'onupdate':
                    # No ON UPDATE clause in PostgreSQL; a trigger written
                    # after the columns does the same job - see below.
                    if (self::pg()) $touch[] = $column;
                    else $data['default'] = $data['default'] . " ON UPDATE CURRENT_TIMESTAMP";
                    break;
            }
        }

        # One dialect in the migration files, two on the wire. The switch
        # above speaks MySQL; for PostgreSQL the finished definition is
        # translated in one place rather than forked case by case.
        if (self::pg()) {
            $data['type'] = ' ' . strtr(trim((string) @$data['type']), [
                'LONGTEXT'   => 'TEXT',
                'TINYINT(1)' => 'SMALLINT',
                'TINYINT'    => 'SMALLINT',
                'DATETIME'   => 'TIMESTAMP',
                # JSONB, not JSON: it is the indexed, binary form - the one
                # anyone means when they ask PostgreSQL for json.
                'JSON'       => 'JSONB',
                'FLOAT'      => 'DOUBLE PRECISION',
                # MySQL's REAL is a double, PostgreSQL's keeps six digits.
                'REAL'       => 'DOUBLE PRECISION',
            ]) . ' ';
            if (isset($data['index'])) $data['index'] = str_replace('AUTO_INCREMENT', 'GENERATED BY DEFAULT AS IDENTITY', $data['index']);
            unset($data['charset']); # per-column charsets are a MySQL concept
        }

        # AUTO_INCREMENT is integer-only. A `primary` on a uuid/char/date column
        # would fail with 1063; drop the increment instead of breaking the migration.
        if (isset($data['index']) && (str_contains($data['index'], 'AUTO_INCREMENT') || str_contains($data['index'], 'IDENTITY')) && !preg_match('/\b(TINYINT|SMALLINT|MEDIUMINT|INT|BIGINT)\b/i', $data['type'])) $data['index'] = " PRIMARY KEY ";

        return $data;
    }

    /**
     * The migration's indexes and those /profiling/queries wrote. Beside the columns' own,
     * not merged into them: index:name follows the order columns are declared in, and an
     * index's order is what the suggestion is about.
     */
    private static function withSuggested(object $class, array $indexes, array $columns): array
    {
        if (!isset($class::$suggested_indexes) || !is_array($class::$suggested_indexes)) return $indexes;

        $declared = array_change_key_case($columns, CASE_LOWER);
        foreach ($class::$suggested_indexes as $name => $list)
            $indexes["idx_$name"] = array_values(array_filter((array) $list, fn($column) => isset($declared[strtolower($column)])));

        return $indexes;
    }

    /**
     * Create a table that does not exist yet, whole: columns and indexes in one statement.
     * A column at a time is one ALTER each, and the server syncs to disk after every one.
     *
     * @return bool False when the server refused it: going column by column says which one.
     */
    private static function create(string $table, array $definitions, array $indexes, ?string $charset, string $storageEngine): bool
    {
        $lines = [];
        foreach ($definitions as $column => $data)
            $lines[] = trim("$column " . $data['type'] . (self::pg() ? null : self::charsetClause($table, $column, $data, $charset, [])) . @$data['nullstatus'] . @$data['default'] . @$data['index']);

        # PostgreSQL writes its indexes as statements of their own.
        if (!self::pg()) foreach ($indexes as $name => $columns)
            $lines[] = (str_starts_with($name, 'unique_') ? 'UNIQUE ' : (str_starts_with($name, 'fulltext_') ? 'FULLTEXT ' : '')) . 'INDEX `' . substr($name, 0, 60) . '` (`' . implode('`, `', $columns) . '`)';

        $options = self::pg() ? '' : " ENGINE = '$storageEngine'" . ($charset ? ' DEFAULT CHARACTER SET ' . strtok($charset, '_') . " COLLATE $charset" : '');

        try {
            self::$db->prepare("CREATE TABLE $table (" . implode(', ', $lines) . ")$options");
            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * An index name on this server. PostgreSQL keeps them per schema, not per table:
     * `unique:email` in two migrations is one name, and the second was never created.
     */
    private static function indexName(string $table, string $name): string
    {
        if (!self::pg()) return substr($name, 0, 60);

        $name = "{$table}_$name";
        return strlen($name) > 63 ? substr($name, 0, 54) . '_' . substr(md5($name), 0, 8) : $name;
    }

    /**
     * Columns of a table that no migration of it declares. A table may have more
     * than one: read alone, each would call the other's columns its own to drop.
     *
     * Case-insensitively, as MySQL names columns: `email` renamed to `Email` in the
     * migration is the same column.
     *
     * @param object   $class       The migration being run.
     * @param string   $table
     * @param string[] $present     The columns the table has.
     * @param string   $connection  What the migration's $db said before --db.
     * @return string[]
     */
    private static function undeclared(object $class, string $table, array $present, string $connection): array
    {
        $left = fn(object $class, array $present) => array_filter($present, fn($column) => !isset(array_change_key_case(self::declaredColumns($class, $class::columns()), CASE_LOWER)[strtolower($column)]));

        if (!$present = $left($class, $present)) return [];

        foreach (self::migrations() as $key => $tables) if (in_array($key, [$connection, $class::$db], true))
            foreach ($tables as $name => $classes) if (strcasecmp($name, $table) === 0)
                foreach ($classes as $sibling) $present = $left($sibling, $present);

        return array_values($present);
    }

    /**
     * Say which columns stayed, and which of them will stop an insert: the
     * application no longer knows the column, so it will not fill it.
     */
    private static function keepColumns(string $table, array $columns): void
    {
        Terminal::text('[color=yellow]-> `' . implode('`, `', $columns) . '`: not in the migration, kept. Run again with --no-ask to drop, data included.[/color]');

        $required = self::$db->prepare(self::pg()
            ? "SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t AND is_nullable = 'NO' AND column_default IS NULL AND is_identity = 'NO' AND is_generated = 'NEVER'"
            : "SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t AND is_nullable = 'NO' AND column_default IS NULL AND extra NOT LIKE '%auto_increment%' AND extra NOT LIKE '%GENERATED%'", ['t' => $table])->fetchAll(\PDO::FETCH_COLUMN);

        if ($required = array_intersect($columns, $required))
            Terminal::text('[color=red]   `' . implode('`, `', $required) . '`: NOT NULL without a default, so an insert that leaves it out fails. Drop it, or let it be NULL.[/color]');
    }

    private static function dropColumns(string $table, array $columns): void
    {
        foreach ($columns as $column) try {
            self::alter($table, 'ALTER TABLE ' . self::quote($table) . ' DROP COLUMN ' . self::quote($column));
            Terminal::text("[color=yellow]Dropped column: $column" . '[/color]');
        } catch (\PDOException $e) {
            Terminal::text("[color=red]Column stays: $column - " . $e->getMessage() . '[/color]');
        }
    }

    /**
     * Change a table that is in use. MySQL is asked for the way that leaves reads and
     * writes running; what cannot be done like that is done the slow way, and said
     * first when there are enough rows to notice.
     *
     * PostgreSQL has no such request: adding and dropping a column is instant there,
     * and a change of type that rewrites the table holds it either way.
     */
    private static function alter(string $table, string $sql): void
    {
        $sql = rtrim($sql, '; ');
        if (!self::pg()) {
            # Whatever INSTANT was refused for, the next one runs into it again or does not mind.
            try {
                self::$db->prepare("$sql, ALGORITHM=INSTANT");
                return;
            } catch (\PDOException) {
            }

            try {
                self::$db->prepare("$sql, LOCK=NONE");
                return;
            } catch (\PDOException $e) {
                # Not without a lock (1845, 1846). Anything else is about the change itself.
                if (!in_array((int) ($e->errorInfo[1] ?? 0), [1845, 1846], true)) throw $e;
            }

            $rows = (int) self::$db->prepare('SELECT table_rows FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $table])->fetchColumn();
            if ($rows >= 100000) Terminal::text("[color=yellow]This one copies `$table` (about " . number_format($rows) . ' rows): writes to it wait until it is done.[/color]');
        }

        self::$db->prepare($sql);
    }

    private static function quote(string $identifier): string
    {
        $q = self::pg() ? '"' : '`';
        return $q . str_replace($q, $q . $q, $identifier) . $q;
    }

    /**
     * A table's indexes but its primary key: name => indexSignature(), or '' for one
     * a migration would not have written like that.
     */
    private static function indexes(string $table): array
    {
        $indexes = [];

        if (self::pg()) {
            $rows = self::$db->prepare("SELECT c.relname AS name, i.indisunique AS uniq, i.indisvalid AND i.indpred IS NULL AS plain, m.amname AS kind, obj_description(c.oid, 'pg_class') AS note,
                (SELECT string_agg(a.attname, ',' ORDER BY k.n) FROM unnest(i.indkey) WITH ORDINALITY AS k(attnum, n) JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum) AS columns
                FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_am m ON m.oid = c.relam
                WHERE i.indrelid = to_regclass(:t) AND NOT i.indisprimary", ['t' => self::quote($table)])->fetchAll(\PDO::FETCH_ASSOC);

            foreach ($rows as $row) $indexes[$row['name']] = match (true) {
                !$row['plain'] || $row['plain'] === 'f' => '',
                $row['kind'] === 'gin'   => (string) $row['note'],
                $row['kind'] === 'btree' => self::indexSignature($row['uniq'] && $row['uniq'] !== 'f' ? 'unique_' : '', explode(',', (string) $row['columns'])),
                default                  => '',
            };

            return $indexes;
        }

        $found = [];
        foreach (self::$db->prepare("SHOW INDEX FROM $table")->fetchAll(\PDO::FETCH_ASSOC) as $row) if ($row['Key_name'] !== 'PRIMARY') {
            $found[$row['Key_name']]['kind']      = $row['Index_type'] === 'FULLTEXT' ? 'fulltext_' : ($row['Non_unique'] ? '' : 'unique_');
            $found[$row['Key_name']]['columns'][] = $row['Column_name'];
            # A prefix, an expression or a hidden one: not what a migration writes.
            if ($row['Sub_part'] || !$row['Column_name'] || ($row['Visible'] ?? 'YES') === 'NO' || ($row['Collation'] ?? 'A') === 'D') $found[$row['Key_name']]['odd'] = true;
        }
        foreach ($found as $name => $index) $indexes[$name] = isset($index['odd']) ? '' : self::indexSignature($index['kind'], $index['columns']);

        return $indexes;
    }

    /**
     * An index said in one line, for comparing the one that is there with the one
     * the migration asks for.
     */
    private static function indexSignature(string $key, array $columns): string
    {
        $kind = str_starts_with($key, 'unique_') ? 'unique' : (str_starts_with($key, 'fulltext_') ? 'fulltext' : 'index');
        return "$kind:" . strtolower(implode(',', $columns));
    }

    /**
     * Description: Migrate database
     * Usage: php terminal db migrate [--fresh] [--force] [--no-ask] [--convert-charset] [--seed] [--all] [--module=blog] [--db=default] [--path=sub]
     * @param --fresh            (optional) drop all tables and re-migrate
     * @param --force            (optional) force migration even if unchanged
     * @param --no-ask           (optional) drop the columns the migration no longer has without asking
     * @param --convert-charset  (optional) bring existing text columns and the table default to the migration's collation
     * @param --seed             (optional) run seeders after migrate
     * @param --all              (optional) include all module migrations
     * @param --module={name}    (optional) migrate only this module
     * @param --db={key}         (optional) override db connection key
     * @param --path={subdir}    (optional) sub-path inside migrations folder
     */
    public static function migrate()
    {
        $migrations         = [];
        $path               = Terminal::$parameters['--path'] ?? null;
        $migrations_path    = 'migrations' . ($path ? "/$path" : null);
        $migrate_fresh      = in_array('--fresh', Terminal::$parameters) ?? false;
        $migrate_force      = in_array('--force', Terminal::$parameters) ?? false;
        $migrate_convert    = in_array('--convert-charset', Terminal::$parameters);
        $no_ask             = in_array('--no-ask', Terminal::$parameters);
        $charset_pending    = 0;
        $init_column_name   = "table_initilazing";
        $types              = [3 => ['not changed.', 'dark-gray'], 1 => ['added', 'green'], 2 => ['modified', 'yellow'], 0 => ['FAILED - see the error above', 'red']];

        $scans = [BASE_PATH . "/database/$migrations_path"];

        if (in_array('--all', Terminal::$parameters)) foreach (self::$all_modules as $module) $scans[] = BASE_PATH . "/modules/$module/$migrations_path";
        else {
            if (isset(Terminal::$parameters['--module'])) {
                # select one module migrations
                #
                # Matched without regard to case and then used as the directory is
                # actually spelled: the container is lowercase and the module is not,
                # so `--module=blog` is what gets typed and `modules/Blog` is what is
                # there. BASE_PATH was missing from the scan path too, while both
                # sibling branches have it, so this looked for `blog/migrations` beside
                # the working directory and reported the module had no migrations.
                $module   = Terminal::$parameters['--module'];
                $resolved = null;
                foreach (self::$all_modules as $known) if (strcasecmp($known, (string) $module) === 0) $resolved = $known;

                if (!$resolved) return Terminal::text("[color=red]You haven't a module like this.[/color]");

                $module = $resolved;
                $scans  = [BASE_PATH . "/modules/$module/$migrations_path"];
                Terminal::text("[color=blue]You have selected a module: `$module`.[/color]");
                #
            } else if (in_array('--module', Terminal::$parameters)) {
                # select all modules migrations
                $scans = [];
                foreach (self::$all_modules as $module) $scans[] = BASE_PATH . ("/modules/$module") . "/$migrations_path";
                Terminal::text('[color=blue]All modules migrates selected.[/color]');
                #
            }
        }

        foreach ($scans as $scan) if (is_dir($scan)) $migrations = array_merge($migrations, self::recursiveScanMigrations($scan));

        if (!count($migrations)) {
            Terminal::text("[color=red]You haven't a migration in `" . implode(', ', $scans) . "`.[/color]");
            return false;
        }

        foreach ($migrations as $migration) {
            $last_modify     = filemtime($migration);
            $touch_columns   = [];
            $table_failed    = false;
            $cleared_indexes = [];
            $class           = str_replace(['.php', BASE_PATH, '/'], ['', '', '\\'], $migration);

            // control
            if (!class_exists($class)) {
                Terminal::text("[color=red]There are not a $class migrate class.[/color]");
                continue;
            }

            $class = new $class;

            $written_for = $class::$db;
            if (isset(Terminal::$parameters['--db'])) $class::$db = Terminal::$parameters['--db'];

            if (!isset($GLOBALS['databases']['connections'][$class::$db])) {
                Terminal::text("[color=red]" . $class::$db . " database is not exists.[/color]");
                continue;
            }

            # connect to model's database
            self::connectDB($class::$db);

            $last_migrate  = json_decode(@file_get_contents(self::$db->cache_dir . "/" . self::$dbname . "/last-migrate.json") ?? '[]', true);
            $columns       = $class::columns();
            $storageEngine = $class::$storageEngine ?? 'InnoDB';
            $charset       = $class::$charset ?? null;
            # Written unquoted, so PostgreSQL has it in lower case. Asked for as declared it
            # was never found: a new table every time, over the one with the rows.
            $table         = self::pg() ? strtolower($class::$table) : $class::$table;

            #region: Reset Table.
            $fresh   = $migrate_fresh;
            $created = false;
            if (!$fresh && !self::table_exists($table)) $fresh = true;
            if ($fresh) {
                Terminal::text('[color=blue]Info: Migrate forcing.[/color]');
                self::$db->prepare("DROP TABLE IF EXISTS $table");

                $queue_index_list = $definitions = [];
                foreach (self::declaredColumns($class, $columns) as $column => $parameters) $definitions[$column] = self::definition($column, $parameters, $queue_index_list, $touch_columns);
                $queue_index_list = self::withSuggested($class, $queue_index_list, $definitions);
                $created          = self::create($table, $definitions, $queue_index_list, $charset, $storageEngine);
            }

            if ($fresh && !$created) {
                self::$db->prepare("CREATE TABLE $table ($init_column_name int DEFAULT 1 NOT NULL)" . ($charset && !self::pg() ? " CHARACTER SET " . strtok($charset, '_') . " COLLATE $charset" : null));
            }
            #endregion

            # Before the up-to-date check: a table whose migration has not changed can
            # still have drifted, and that is the table --convert-charset is run for.
            $convert = !$fresh && $charset && !self::pg() ? self::charsetDrift($table, $charset, $columns, $class::$prefix ?? '', $migrate_convert) : ['columns' => [], 'default' => false];
            if ($convert['pending'] ?? false) $charset_pending++;

            $tableColumns = $created ? [] : (self::pg()
                ? self::$db->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t', ['t' => $table])->fetchAll(\PDO::FETCH_COLUMN)
                : self::$db->prepare("DESCRIBE $table")->fetchAll(\PDO::FETCH_COLUMN));
            $existing = array_flip(array_map('strtolower', $tableColumns));

            # last-migrate.json says what a migrate did, not what is there: a column taken
            # out of the migration and put back, or a database set up again, was "not
            # changed" for good and never came.
            $missing = $fresh ? [] : array_diff_key(array_change_key_case(self::declaredColumns($class, $columns), CASE_LOWER), $existing);

            # The other way round: in the table and in no migration of it. The column a
            # table is created with is the framework's own, and goes without a question.
            $undeclared = $fresh ? [] : self::undeclared($class, $table, $tableColumns, $written_for);
            $undeclared = array_values(array_diff($undeclared, [$init_column_name]));

            if (!($fresh || $missing || $migrate_force || $convert['columns'] || $convert['default']) && strtotime($last_migrate['tables'][$table]['date'] ?? 0) > $last_modify) {
                Terminal::text("\n[color=green]`" . self::$dbname . ".$table` is up to date.[/color]");
                # Kept by an earlier run. Asked once is enough; --no-ask is the answer.
                if ($undeclared && !$no_ask) self::keepColumns($table, $undeclared);
                elseif ($undeclared) {
                    self::dropColumns($table, $undeclared);
                    self::$db->forgetScheme();
                }
                continue;
            }

            #region: detect indexes
            $indexes = [];
            if (!$created) try {
                $indexes = self::indexes($table);
            } catch (\PDOException $e) {
                Terminal::text("\n[color=yellow]`" . self::$dbname . ".$table` cannot access indexes.[/color]");
            }
            #endregion

            $columns = self::declaredColumns($class, $columns);

            Terminal::text("\n[color=green]`" . self::$dbname . ".$table` migrating:[/color]");

            $queue_index_list = $definitions = $touch_columns = [];
            foreach ($columns as $column => $parameters) $definitions[$column] = self::definition($column, $parameters, $queue_index_list, $touch_columns);
            $queue_index_list = self::withSuggested($class, $queue_index_list, $columns);

            $current_charsets = self::pg() || $created ? [] : self::columnCharsets($table);

            #region: Migrate stuff
            $last_column = null;
            foreach ($columns as $column => $parameters) {
                $data = $definitions[$column];

                if ($fresh || $migrate_force || isset($missing[strtolower($column)]) || isset($convert['columns'][strtolower($column)])) $column_need_update = true;
                else $column_need_update = !isset($last_migrate['tables'][$table]['columns'][$column]['data']) || $last_migrate['tables'][$table]['columns'][$column]['data'] != $data;

                $result = ['loop' => true, 'status' => 0];
                if ($created) $result = ['loop' => false, 'status' => 1];
                elseif ($column_need_update) {
                    # Column position (AFTER/FIRST) is MySQL-only; PostgreSQL
                    # appends, and the order of columns() is cosmetic anyway.
                    $position = self::pg() ? ' ' : ($last_column ? " AFTER $last_column " : ' FIRST ');
                    $buildSQL = str_replace(['  ', ' ;'], [' ', ';'], ("ALTER TABLE $table ADD $column " . (@$data['type'] . (self::pg() ? null : self::charsetClause($table, $column, $data, $charset, $current_charsets)) . @$data['nullstatus'] . @$data['default'] . @$data['index']) . $position . (isset($data['extras']) ? ", " . implode(', ', $data['extras']) : null) . ";"));
                    while ($result['loop'] == true) {
                        try {
                            if ($fresh) self::$db->prepare($buildSQL);
                            else self::alter($table, $buildSQL);
                            # insert edildiği anlamına geliyor.
                            if ($result['status'] == 0) $result['status'] = 1;
                            #
                            $result['loop'] = false;
                        } catch (\PDOException $e) {
                            # MySQL speaks in errno (errorInfo[1]), PostgreSQL in
                            # SQLSTATE (errorInfo[0]) - its errno slot holds a 7.
                            switch (self::pg() ? (string) $e->errorInfo[0] : (string) $e->errorInfo['1']) {
                                # Duplicate column: the column exists, apply the
                                # definition to it instead.
                                case '42701':
                                    # No MODIFY here: type, nullability and default are
                                    # their own ALTER COLUMN statements. The identity/
                                    # primary part is left alone - it already is one.
                                    foreach (self::pgModify($table, $column, $data) as $statement) self::$db->prepare($statement);
                                    $result['status'] = 2;
                                    $result['loop']   = false;
                                    break;

                                case '1060':
                                    $buildSQL = str_replace("$table ADD", "$table MODIFY", $buildSQL);
                                    $result['status'] = 2;
                                    break;

                                # "Multiple primary key defined": MODIFY re-declared PRIMARY KEY
                                # on the column that already is one. Once more without it -
                                # the rest of the definition still has to be applied. Mapped
                                # straight to "not changed" before, so a type change on the
                                # key column was never made and recorded as if it had been.
                                case '42P16': # multiple primary keys - PostgreSQL's 1068
                                case '1068':
                                    if (str_contains($buildSQL, 'PRIMARY KEY')) {
                                        $buildSQL = str_replace(' PRIMARY KEY ', ' ', $buildSQL);
                                        break;
                                    }
                                    $result['status'] = 3;
                                    $result['loop']   = false;
                                    break;

                                default:
                                    Terminal::text('[color=red]Unkown Error: ' . $e->getMessage() . '[/color]');
                                    # A MODIFY that failed had status 2 from the ADD before
                                    # it: printed "modified", recorded as done, never retried.
                                    $result['status'] = 0;
                                    $result['loop']   = false;
                                    continue 2;
                            }
                        }
                    }
                } else {
                    $result['status'] = 3;
                    $result['loop']   = false;
                }

                $migrate_diffs = [];
                if ($result['status'] == 2) $migrate_diffs = array_diff($last_migrate['tables'][$table]['columns'][$column]['data'] ?? [], $data);

                Terminal::text(
                    "[color=" . $types[$result['status']][1] . "]-> `$column` " . $types[$result['status']][0] . "[/color]" .
                        (count($migrate_diffs) ? " [color=dark-gray]diff:" . implode(",", $migrate_diffs) . "[/color]" : null)
                );

                # A failed column pins the table's date to the epoch: the next run must
                # not read it as up to date and skip the column that never landed.
                if ($result['status'] === 0) $table_failed = true;
                $last_migrate['tables'][$table]['date']             = $table_failed ? '1970-01-01 00:00:00' : date('Y-m-d H:i:s');
                $last_migrate['tables'][$table]['columns'][$column] = ['result' => ['status' => $result['status'], 'message' => $types[$result['status']][0]], 'data' => $result['status'] === 0 ? null : $data];
                # Not one that failed: AFTER it, the next column would fail as well.
                if ($result['status'] !== 0) $last_column = $column;
            }
            #endregion

            #region: index management
            # One that is there as declared is left alone: dropping and building every
            # index again is the slowest thing a migrate can do to a large table, and
            # its queries went without them meanwhile.
            foreach ($queue_index_list as $index_key => $index_columns) {
                $name = self::indexName($table, $index_key);
                if (!isset($indexes[$name]) || $indexes[$name] !== self::indexSignature($index_key, $index_columns)) continue;
                unset($indexes[$name], $queue_index_list[$index_key]);
            }

            foreach (array_keys($indexes) as $index) try {
                self::$db->prepare(self::pg() ? "DROP INDEX \"$index\"" : "ALTER TABLE $table DROP INDEX $index");
                $cleared_indexes[] = $index;
            } catch (\Throwable $e) {
                Terminal::text('[color=red]ERR: ' . $e->getMessage() . '[/color]');
            }

            if (count($cleared_indexes)) {
                Terminal::text("[color=dark-gray]" . str_repeat('.', 40) . "[/color]");
                foreach ($cleared_indexes as $index) Terminal::text("[color=yellow]-> `$index`[/color] [color=dark-gray]cleared index key[/color]");
                Terminal::text("[color=dark-gray]" . str_repeat('.', 40) . "[/color]");
            }

            foreach ($queue_index_list as $index_key => $index_columns) try {
                $q = self::pg() ? '"' : '`'; # identifier quote: backtick is MySQL-only
                $fulltext = str_starts_with($index_key, 'fulltext_');
                $kind     = str_starts_with($index_key, 'unique_') ? 'UNIQUE' : ($fulltext && !self::pg() ? 'FULLTEXT' : '');
                if (self::pg()) $index_columns = array_map('strtolower', $index_columns);
                $on       = $fulltext && self::pg() ? ' USING GIN (' . \zFramework\Core\Facades\DB::searchVector($index_columns) . ')' : "($q" . implode("$q, $q", $index_columns) . "$q)";
                $name     = $q . self::indexName($table, $index_key) . $q;
                # CONCURRENTLY: PostgreSQL holds every write to the table until the index
                # is built otherwise. MySQL picks the non-blocking way by itself.
                $online   = self::pg() && !$fresh ? 'CONCURRENTLY ' : '';
                if (!$created || self::pg()) try {
                    self::$db->prepare("CREATE $kind INDEX $online$name ON $q$table$q$on;");
                    if ($fulltext && self::pg()) self::$db->prepare("COMMENT ON INDEX $name IS '" . self::indexSignature($index_key, $index_columns) . "'");
                } catch (\PDOException $e) {
                    # Built this way, a failed one stays behind: taking writes, answering nothing.
                    if ($online) self::$db->prepare("DROP INDEX IF EXISTS $name");
                    throw $e;
                }
                Terminal::text("[color=green]-> added index key `$index_key`[/color][color=dark-gray](" . implode(', ', $index_columns) . ")[/color]");
            } catch (\Throwable $e) {
                Terminal::text('[color=red]ERR: ' . $e->getMessage() . '[/color]');
            }
            #endregion

            #region: drop columns
            if (isset($existing[$init_column_name])) self::dropColumns($table, [$init_column_name]);
            if ($undeclared) {
                $list  = '`' . implode('`, `', $undeclared) . '`';
                $these = count($undeclared) > 1 ? 'these columns' : 'this column';
                if (!$no_ask && Ask::possible()) {
                    $kept = true;
                    Ask::do("[color=red]$list: in `$table`, not in its migration. Drop $these and the data in " . (count($undeclared) > 1 ? 'them' : 'it') . '?[/color]', function () use ($table, $undeclared, &$kept) {
                        $kept = false;
                        self::dropColumns($table, $undeclared);
                    });
                    if ($kept) self::keepColumns($table, $undeclared);
                } elseif ($no_ask) self::dropColumns($table, $undeclared);
                else self::keepColumns($table, $undeclared);
            }
            #endregion

            #region: table default collation
            # Metadata only, no row is touched. Last, and not after a failed column:
            # the table must not claim a collation its columns did not reach.
            if ($convert['default'] && !$table_failed) try {
                self::$db->prepare("ALTER TABLE $table DEFAULT CHARACTER SET " . strtok($charset, '_') . " COLLATE $charset");
                Terminal::text("[color=yellow]`" . self::$dbname . ".$table` default collation is[/color] [color=blue]`$charset`[/color]");
            } catch (\PDOException $e) {
                Terminal::text('[color=red]Error: ' . $e->getMessage() . '[/color]');
            }
            #endregion

            #region: update storage engine.
            if (!self::pg()) {
                # Only a table on another engine: saying the same one again rewrites every row.
                if (!$created && strcasecmp((string) self::$db->prepare('SELECT ENGINE FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $table])->fetchColumn(), $storageEngine))
                    self::$db->prepare("ALTER TABLE $table ENGINE = '$storageEngine'");
                Terminal::text("[color=yellow]`" . self::$dbname . ".$table` storage engine is[/color] [color=blue]`$storageEngine`[/color]");
            }
            #endregion

            #region: onupdate triggers (PostgreSQL)
            # MySQL writes ON UPDATE CURRENT_TIMESTAMP into the column;
            # PostgreSQL has no such clause, so each onupdate column gets a
            # BEFORE UPDATE trigger doing the same thing. Re-runnable: the
            # function is CREATE OR REPLACE, the trigger dropped first.
            if (self::pg() && !$created) foreach (self::$db->prepare("SELECT tgname FROM pg_trigger WHERE tgrelid = to_regclass(:t) AND NOT tgisinternal AND starts_with(tgname, 'zf_touch_')", ['t' => $table])->fetchAll(\PDO::FETCH_COLUMN) as $trigger)
                self::$db->prepare("DROP TRIGGER \"$trigger\" ON $table");

            foreach ($touch_columns as $touch) {
                $fn = strtolower("zf_touch_{$table}_{$touch}");
                if (strlen($fn) > 63) $fn = substr($fn, 0, 54) . '_' . substr(md5($fn), 0, 8);
                self::$db->prepare("CREATE OR REPLACE FUNCTION $fn() RETURNS trigger AS \$zf\$ BEGIN NEW.$touch := CURRENT_TIMESTAMP; RETURN NEW; END \$zf\$ LANGUAGE plpgsql");
                self::$db->prepare("DROP TRIGGER IF EXISTS $fn ON $table");
                self::$db->prepare("CREATE TRIGGER $fn BEFORE UPDATE ON $table FOR EACH ROW EXECUTE FUNCTION $fn()");
                Terminal::text("[color=green]-> trigger `$fn`[/color] [color=dark-gray]keeps $touch current on update[/color]");
            }
            #endregion

            Terminal::text("[color=green]`" . self::$dbname . ".$table` migrate complete.[/color]");

            # The table just changed shape, so every cached copy of the scheme is stale.
            # This has to happen BEFORE the seeder runs: seeders go through the model
            # layer and would otherwise write against the pre-migration column list.
            # (The APCu drop only reaches this CLI process - apcu.enable_cli is off by
            # default - but web processes are covered by the mtime check in DB::tables().)
            self::$db->forgetScheme();

            if ($fresh && in_array('oncreateSeeder', get_class_methods($class))) {
                Terminal::text("\n[color=green]`" . self::$dbname . ".$table` Oncreate seeder.[/color]");
                Terminal::text("-> [color=green]Seeding.[/color]", true);
                $class::oncreateSeeder($class::$db);
                Terminal::text("-> [color=green]Seeded.[/color]", true);
            }

            file_put_contents2(self::$db->cache_dir . "/" . self::$dbname . "/last-migrate.json", json_encode(['date' => date('Y-m-d H:i:s')] + $last_migrate, JSON_UNESCAPED_UNICODE));
        }

        if ($charset_pending) Terminal::text("\n[color=yellow]$charset_pending table(s) differ from their migration's charset and were not converted. Back up (`php terminal db backup`), then run again with --convert-charset.[/color]");

        if (in_array('--seed', Terminal::$parameters)) self::seed();
    }

    /**
     * Description: Run database seeders
     * Usage: php terminal db seed [--db=default]
     * @param --db={key}  (optional) db connection key, defaults to first
     */
    public static function seed()
    {
        $seeders = glob(BASE_PATH . '/database/seeders/*.php');
        if (!count($seeders)) return Terminal::text("[color=red]You haven't any seeder.[/color]");
        foreach ($seeders as $inc) {
            $className = ucfirst(str_replace(['.php', BASE_PATH, '/'], ['', '', '\\'], $inc));
            (new $className())->destroy()->seed();
            Terminal::text("[color=green]$className seeded.[/color]");
        }

        return true;
    }

    /**
     * Description: Backup database to file
     * Usage: php terminal db backup [--compress] [--separate]
     * @param --compress  (optional) gzip compress the backup file
     * @param --separate  (optional) save each table as a separate file
     */
    public static function backup()
    {
        # The dumper speaks MySQL (SHOW CREATE, quoting, the works). PostgreSQL
        # ships its own excellent tool; pointing this one at it would produce a
        # file that restores nowhere.
        if (self::pg()) return Terminal::text('[color=red]`db backup` is MySQL-only - use pg_dump for a PostgreSQL connection.[/color]');

        $title = date('Y-m-d~H-i-s');
        (new MySQLBackup(self::$db, [
            'dir'      => base_path('/database/backups'),
            'save_as'  => $title,
            'compress' => in_array('--compress', Terminal::$parameters),
            'separate' => in_array('--separate', Terminal::$parameters)
        ]))->backup();
        return true;
    }

    /**
     * Split a dump into statements the way the server would read it.
     *
     * explode(';') cut every INSERT whose text held a semicolon, and the halves came
     * back as two syntax errors while the command still reported success. It also had
     * no idea about DELIMITER, which the dump wraps trigger and routine bodies in
     * precisely because those bodies are full of semicolons.
     *
     * @param string $sql
     * @return array
     */
    private static function splitStatements(string $sql): array
    {
        $statements = [];
        $current    = '';
        $quote      = null;
        $delimiter  = ';';
        $length     = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($quote !== null) {
                $current .= $char;

                # A backslash escapes whatever follows, the closing quote included.
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $sql[++$i];
                    continue;
                }

                # A doubled quote inside a string is one literal quote, not the end of it.
                if ($char === $quote) {
                    if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                        $current .= $sql[++$i];
                        continue;
                    }
                    $quote = null;
                }

                continue;
            }

            # DELIMITER is a client directive rather than SQL, so it is consumed here and
            # never handed to the server. \G anchors the match at the current offset.
            if (($i === 0 || $sql[$i - 1] === "\n") && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[^\n]*(\n|$)/i', $sql, $match, 0, $i)) {
                $delimiter = $match[1];
                $i += strlen($match[0]) - 1;
                continue;
            }

            # Comments are skipped whole, so a quote or a delimiter inside one is never
            # read: `-- Database: it's` opened a string that ran to the next apostrophe
            # in the data, and a `;` in a trailing comment cut the statement it followed.
            # `/*!` is kept - that is a versioned statement the server does execute.
            if ($char === '#' || ($char === '-' && preg_match('/\G--(?:[ \t]|\r?\n|$)/', $sql, $m, 0, $i))) {
                $end      = strpos($sql, "\n", $i);
                $i        = $end === false ? $length : $end;
                $current .= "\n";
                continue;
            }

            if ($char === '/' && substr($sql, $i, 2) === '/*' && substr($sql, $i, 3) !== '/*!') {
                $end = strpos($sql, '*/', $i);
                $i   = $end === false ? $length : $end + 1;
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote    = $char;
                $current .= $char;
                continue;
            }

            if (substr($sql, $i, strlen($delimiter)) === $delimiter) {
                $statements[] = $current;
                $current      = '';
                $i           += strlen($delimiter) - 1;
                continue;
            }

            $current .= $char;
        }

        $statements[] = $current;

        return array_values(array_filter(array_map('trim', $statements), fn($statement) => $statement !== ''));
    }

    /**
     * Description: Restore a database backup (interactive)
     * Usage: php terminal db restore [--db=default]
     * @param --db={key}  (optional) db connection key, defaults to first
     */
    public static function restore()
    {
        # The dumps this reads are MySQL dumps written by `db backup`; replaying
        # one into PostgreSQL would fail statement by statement at best.
        if (self::pg()) return Terminal::text('[color=red]`db restore` is MySQL-only - use psql/pg_restore for a PostgreSQL connection.[/color]');

        $backups = glob(base_path('database/backups/' . self::$dbname . '/*'));

        if (!count($backups)) return Terminal::text("[color=yellow](" . self::$dbname . ") " . self::$db->db . " haven't any backup.[/color]");

        Terminal::text("\n[color=yellow]*[/color] [color=blue]Backup list for `" . self::$dbname . "` database[/color]");
        $list = [];
        foreach ($backups as $key => $name) {
            Terminal::text("[color=yellow]" . ($key + 1) . "[/color]. [color=green]" . basename($name) . "[/color]");
            $list[$key] = glob("$name/*");
            if (!count($list[$key])) Terminal::text(" -> [color=dark-gray]this backup is empty[/color]");
            else foreach ($list[$key] as $file) Terminal::text(" -> [color=yellow]" . basename($file) . "[/color]");
            Terminal::text("");
        }
        Terminal::text("\n[color=yellow]*[/color] [color=blue]Select a backup[/color]");
        $backup = (int) readline('> ');

        if (!is_int($backup) || !isset($backups[$backup - 1])) return Terminal::clear()::text('[color=red]Selection is not acceptable.[/color]');

        $backup = $list[$backup - 1];
        if (!count($backup)) return Terminal::text("[color=dark-gray]this backup is empty[/color]", true);

        Terminal::clear()::text("[color=yellow]Database's tables is dropping...[/color]", true);
        $clear = self::$db->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema = :DB_NAME", ['DB_NAME' => self::$dbname])->fetchAll(\PDO::FETCH_ASSOC);
        if (count($clear)) self::$db->prepare(implode(';', array_map(fn($table_name) => "DROP TABLE IF EXISTS $table_name", array_column($clear, 'table_name'))));

        Terminal::text("[color=green]Tables dropped...[/color]", true);
        Terminal::text("[color=yellow]Backup restoring...[/color]", true);

        foreach ($backup as $file) {
            $data = file_get_contents($file);
            if (str_ends_with($file, '.sql.gz')) $data = gzdecode($data);
            // self::$db->connection()->exec($data);
            // Terminal::text("[color=green]" . basename($file) . " backup restored... (" . substr_count($data, ';') . " queries executed)[/color]", true);
            $queries   = self::splitStatements($data);
            $totalRows = 0;
            foreach ($queries as $sql) {
                if (trim($sql) === '') continue;

                try {
                    $totalRows += self::$db->connection()->exec($sql);
                } catch (\Throwable $e) {
                    Terminal::text('[color=red]ERR: ' . $e->getMessage() . '[/color]');
                }
            }

            Terminal::text("[color=green]" . basename($file) . " restored... (" . count($queries) . " queries, ~$totalRows rows affected)[/color]", true);
        }

        return true;
    }
}
