<?php

namespace zFramework\Core\Facades\DB\Drivers;

class mysql
{
    protected $parent;
    public function __construct($parent)
    {
        $this->parent = $parent;

        # Ask the server for its database name once per connection, not once per builder.
        if (!isset($GLOBALS['databases']['connected'][$this->parent->db]['name']))
            $GLOBALS['databases']['connected'][$this->parent->db]['name'] = $GLOBALS['databases']['connections'][$this->parent->db]->query('SELECT DATABASE()')->fetchColumn();
    }

    /**
     * Point the shared builder at the DB instance that is about to use it.
     *
     * One builder is reused per connection, so its owner has to be refreshed
     * right before every build() / tables() call.
     *
     * @param object $parent
     * @return self
     */
    public function setParent($parent): self
    {
        $this->parent = $parent;
        return $this;
    }

    /**
     * Table scheme blueprint
     * @return array
     */
    public function tables(): array
    {
        $engines = [];
        $tables  = $this->parent->prepare("SELECT TABLE_NAME, ENGINE FROM information_schema.tables WHERE table_schema = :table_scheme", ['table_scheme' => $this->parent->dbname])->fetchAll(\PDO::FETCH_ASSOC);

        # Every column of every table in one round-trip rather than a query per
        # table. information_schema is slow enough that the number of queries is
        # what costs, not the size of the answer - and this is paid in full
        # whenever the scheme cache is cold: after a deploy, after a migration
        # drops scheme.json, or when a new tenant connects.
        $rows = $this->parent->prepare("SELECT TABLE_NAME, COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH, COLUMN_TYPE, COLUMN_KEY FROM information_schema.columns WHERE table_schema = :table_scheme ORDER BY TABLE_NAME, ORDINAL_POSITION", ['table_scheme' => $this->parent->dbname])->fetchAll(\PDO::FETCH_ASSOC);

        $grouped = [];
        foreach ($rows as $row) {
            $table = $row['TABLE_NAME'];
            unset($row['TABLE_NAME']); # the per-table shape never carried it
            $grouped[$table][] = $row;
        }

        # Initialised, so a schema with no tables still returns the same shape.
        $data = ["TABLE_COLUMNS" => []];

        foreach ($tables as $key => $table) {
            $name          = $table['TABLE_NAME'];
            $tables[$key]  = $name;
            $engines[$name] = $table['ENGINE'];

            $columns = $grouped[$name] ?? [];
            $data["TABLE_COLUMNS"][$name] = [
                'primary' => (($idx = array_search("PRI", array_column($columns, 'COLUMN_KEY'))) !== false) ? $columns[$idx]['COLUMN_NAME'] : null,
                'columns' => $columns
            ];
        }

        $data["TABLES"]         = $tables;
        $data["TABLE_ENGINES"]  = $engines;

        return $data;
    }

    /**
     * Get Select
     * @return null|string
     */
    private function getSelect(): null|string
    {
        $select = $this->parent->buildQuery['select'];
        return is_array($select) ? ($select ? implode(', ', $select) : null) : $select;
    }

    /**
     * get joins output
     * @return string
     */
    private function getJoin(): string
    {
        $output = "";
        foreach ($this->parent->buildQuery['join'] as $join) {
            $table = class_exists($join[1]) ? (new $join[1])->table : $join[1];
            $output .= " " . $join[0] . " JOIN $table ON " . $join[2] . " ";
        }
        return $output;
    }

    /**
     * Get limits
     * @return null|string
     */
    # protected, not private: sqlsrv overrides this and a private method is not
    # polymorphic - build() below resolved to this one whatever the driver was, so
    # sqlsrv shipped MySQL LIMIT syntax to SQL Server and every limited query failed.
    protected function getLimit(): null|string
    {
        $limit = @$this->parent->buildQuery['limit'];
        return $limit ? " LIMIT " . ($limit[0] . ($limit[1] ? ", " . $limit[1] : null)) : null;
    }

    /**
     * Get group by list
     * @return null|string
     */
    private function getGroupBy(): null|string
    {
        return @$this->parent->buildQuery['groupBy'] ? " GROUP BY " . implode(", ", $this->parent->buildQuery['groupBy']) : null;
    }

    /**
     * Parse and get where or having.
     * @param bool $checkSoftDelete
     * @param string $gettype
     * @return null|string
     */
    private function getWhereOrHaving($checkSoftDelete = true, string $gettype = 'where'): null|string
    {
        # The soft-delete condition is its own clause, AND-ed around whatever the
        # caller built. It used to be appended as one more row with a bare AND, so
        # `where(a)->whereOr(b)` came out as `a OR b AND deleted_at IS NULL` - AND
        # binds tighter, the OR side never saw the condition, and a deleted row
        # came back through it. On an UPDATE or DELETE the same clause decided
        # which rows were written.
        $soft = null;
        if ($checkSoftDelete && isset($this->parent->softDelete)) {
            $column = $this->parent->table . '.' . $this->parent->deleted_at;
            $soft   = $this->parent->deleted_at_type === 'bool' ? "$column = 1" : "$column IS NULL";
        }

        # Where a chunk goes on, for the same reason outside what the caller built.
        if ($gettype === 'where' && isset($this->parent->buildQuery['chunk']['after']))
            $soft = ($soft ? "$soft AND " : '') . $this->parent->buildQuery['chunk']['column'] . ' > :' . $this->parent->buildQuery['chunk']['after'];

        if (!count($this->parent->buildQuery[$gettype])) return $soft ? " " . strtoupper($gettype) . " $soft " : null;

        $output = "";
        foreach ($this->parent->buildQuery[$gettype] as $where_key => $where) {
            $response = "";
            foreach ($where['queries'] as $query_key => $query) {
                $query['prev'] = strtoupper($query['prev']);

                if (!isset($query['raw'])) if ($query['value'] !== null) {
                    $hashed_key = $this->parent->hashedKey($query['key']);
                    $this->parent->buildQuery['data'][$hashed_key] = $query['value'];
                }

                # By kind, not by count. A group carries its outer connector on the
                # wrapper below, so its first condition must not repeat it - counting
                # instead meant a group holding exactly one condition emitted both and
                # produced `AND (AND title LIKE :title)`, which is a 1064. A row has no
                # wrapper, so it needs the connector unless it opens the clause.
                if ($where['type'] == 'group') $prev = ($query_key > 0) ? $query['prev'] : null;
                else $prev = ($where_key + $query_key > 0) ? $query['prev'] : null;

                $response .= implode(" ", [
                    $prev,
                    isset($query['raw']) ? $query['key'] : $this->column($query['key'], $query['operator']),
                    $this->operator($query['operator']),
                    (isset($query['raw']) ? $query['value'] . " " : ($query['value'] !== null ? ":$hashed_key " : null))
                ]);
            }

            if ($where['type'] == 'group') $response = (!empty($output) ? $where['queries'][0]['prev'] . " " : null) . "(" . rtrim($response) . ") ";
            $output .= $response;
        }

        if ($soft) $output = "(" . trim($output) . ") AND $soft";

        return " " . strtoupper($gettype) . " $output ";
    }

    /**
     * A comparison operator in this dialect. MySQL takes them as written; a
     * driver whose LIKE is case-sensitive (PostgreSQL) maps it here so an
     * application's `where('name', 'LIKE', ...)` means the same thing everywhere.
     *
     * @param string $operator
     * @return string
     */
    protected function operator(string $operator): string
    {
        return $operator;
    }

    /**
     * The compared column in this dialect, see operator().
     *
     * @param string $column
     * @param string $operator
     * @return string
     */
    protected function column(string $column, string $operator): string
    {
        return $column;
    }

    /**
     * After an INSERT that named its own key. MySQL's AUTO_INCREMENT has moved past it.
     *
     * @param string $column The primary key.
     * @param mixed  $value  What the row was given.
     * @return void
     */
    public function keyInserted(string $column, mixed $value): void {}

    /**
     * Get order by list
     * @return string|null
     */
    protected function getOrderBy(): string|null
    {
        $orderBy = $this->parent->buildQuery['orderBy'] ?? [];
        if (!count($orderBy)) return null;

        $output = '';
        foreach ($orderBy as $column => $order) $output .= "$column $order, ";
        $output = rtrim($output, ', ');
        return " ORDER BY $output ";
    }


    /**
     * Build SQL
     * @param string $type
     * @return string
     */
    public function build(string $type): string
    {
        $table           = $this->parent->table;
        $checkSoftDelete = true;
        $limit           = $this->getLimit();

        switch ($type) {
            case 'select':
                $select = $this->getSelect();
                $select = strlen($select ?? '') ? $select : (count($this->parent->guard ?? []) ? "$table." . implode(", $table.", $this->parent->columns()) : "$table.*");
                # Appended rather than merged into select() so an explicit select() call
                # cannot drop the ranking column, and vice versa. See DB::withRealOrder().
                if ($realOrder = $this->parent->buildQuery['realOrder'] ?? null) $select .= ", $realOrder";
                # The key a chunk goes on from, whatever select() or $guard left of the row.
                if (isset($this->parent->buildQuery['chunk'])) $select .= ', ' . $this->parent->buildQuery['chunk']['column'] . ' AS zf_chunk';
                $type   = "SELECT $select FROM";
                break;

            case 'delete':
                $type = "DELETE FROM";
                break;

            case 'insert':
                $type = "INSERT INTO";
                $sets = $this->parent->buildQuery['sets'];
                $checkSoftDelete = false;
                break;

            case 'update':
                $type = "UPDATE";
                $sets = $this->parent->buildQuery['sets'];
                break;

            default:
                throw new \Exception('something wrong, build invalid type.');
        }

        return "$type " . $this->parent->table . " " . @$sets . $this->getJoin() . $this->getWhereOrHaving($checkSoftDelete) . $this->getGroupBy() . $this->getWhereOrHaving(false, 'having') . $this->getOrderBy() . $limit;
    }
}
