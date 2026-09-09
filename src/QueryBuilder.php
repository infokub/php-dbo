<?php
declare(strict_types=1);

namespace App\Db;

/**
 * Remplace la construction SQL de SKTable::select().
 * Model EN HÉRITE (comme Comment héritait de SKTable) : pas de couche
 * séparée qui redupliquerait la construction du WHERE pour insert/update/delete.
 *
 * Propriétés en protected + retours en `static` : une classe fille qui hérite
 * (Model) continue de chaîner ->where()->orderBy() en gardant son propre type,
 * et accède directement à $this->table, $this->wheres, etc. sans getters.
 */
class QueryBuilder
{
    protected string $table;
    protected ?string $alias = null;
    protected array $columns = ['*'];
    protected array $joins = [];
    protected array $wheres = [];
    protected ?string $orderBy = null;
    protected ?int $limit = null;
    protected ?int $offset = null;
    protected int $paramCounter = 0;
    protected ?FieldList $fieldList = null;

    public function __construct(string $table, ?string $alias = null)
    {
        $this->table = $table;
        $this->alias = $alias;
    }

    public static function table(string $table, ?string $alias = null): static
    {
        return new static($table, $alias);
    }

    public function withFields(FieldList $fields): static
    {
        $this->fieldList = $fields;
        return $this;
    }

    public function select(array|string $columns): static
    {
        $this->columns = is_array($columns) ? $columns : [$columns];
        return $this;
    }

    public function join(string $type, string $table, string $onSql): static
    {
        $this->joins[] = strtoupper($type) . " JOIN {$table} ON {$onSql}";
        return $this;
    }

    public function innerJoin(string $table, string $onSql): static
    {
        return $this->join('INNER', $table, $onSql);
    }

    public function leftJoin(string $table, string $onSql): static
    {
        return $this->join('LEFT OUTER', $table, $onSql);
    }

    /**
     * JOIN validé contre un autre Model : $localColumn est vérifiée contre
     * $this->fieldList (la table courante), $foreignColumn contre le
     * FieldList de $modelClass. Contrairement à join()/leftJoin(), une
     * colonne inconnue de part ou d'autre lève une exception avant même
     * d'atteindre MySQL.
     *
     * @param class-string<Model> $modelClass
     */
    public function joinModel(
        string $type,
        string $modelClass,
        string $localColumn,
        string $operator,
        string $foreignColumn
    ): static {
        $this->assertKnownColumn($localColumn);

        $targetFields = $modelClass::fields();
        if (!$targetFields->has($foreignColumn)) {
            throw new \InvalidArgumentException(
                "Colonne inconnue sur {$modelClass} : {$foreignColumn}"
            );
        }

        $targetAlias = $modelClass::tableAlias();
        $onSql = "{$this->qualify($localColumn)} {$operator} {$targetAlias}.{$foreignColumn}";

        return $this->join($type, "{$modelClass::tableName()} {$targetAlias}", $onSql);
    }

    /** @param class-string<Model> $modelClass */
    public function innerJoinModel(string $modelClass, string $localColumn, string $operator, string $foreignColumn): static
    {
        return $this->joinModel('INNER', $modelClass, $localColumn, $operator, $foreignColumn);
    }

    /** @param class-string<Model> $modelClass */
    public function leftJoinModel(string $modelClass, string $localColumn, string $operator, string $foreignColumn): static
    {
        return $this->joinModel('LEFT OUTER', $modelClass, $localColumn, $operator, $foreignColumn);
    }

    protected function assertKnownColumn(string $column): void
    {
        if ($this->fieldList !== null && !$this->fieldList->has($column)) {
            throw new \InvalidArgumentException("Colonne inconnue pour cette table : {$column}");
        }
    }

    public function where(string $column, string $operator, mixed $value = null): static
    {
        $this->assertKnownColumn($column);

        if ($this->fieldList !== null && $value !== null) {
            $value = $this->fieldList->cast($column, $value);
        }

        if (func_num_args() === 2) {
            $this->wheres[] = ['sql' => "{$this->qualify($column)} {$operator}", 'params' => []];
            return $this;
        }

        $ph = $this->placeholder();
        $this->wheres[] = ['sql' => "{$this->qualify($column)} {$operator} {$ph}", 'params' => [$ph => $value]];
        return $this;
    }

    public function whereAll(array $conditions): static
    {
        foreach ($conditions as $col => $val) {
            $this->where($col, '=', $val);
        }
        return $this;
    }

    public function whereIn(string $column, array $values): static
    {
        $this->assertKnownColumn($column);

        if (empty($values)) {
            return $this;
        }
        $placeholders = [];
        $params = [];
        foreach ($values as $v) {
            if ($this->fieldList !== null) {
                $v = $this->fieldList->cast($column, $v);
            }
            $ph = $this->placeholder();
            $placeholders[] = $ph;
            $params[$ph] = $v;
        }
        $this->wheres[] = [
            'sql' => $this->qualify($column) . ' IN (' . implode(',', $placeholders) . ')',
            'params' => $params,
        ];
        return $this;
    }

    public function whereRaw(string $sql, array $params = []): static
    {
        $this->wheres[] = ['sql' => $sql, 'params' => $params];
        return $this;
    }

    public function orderBy(string $orderBy): static
    {
        $this->orderBy = $orderBy;
        return $this;
    }

    public function limit(int $limit, int $offset = 0): static
    {
        $this->limit = $limit;
        $this->offset = $offset;
        return $this;
    }

    protected function placeholder(): string
    {
        return ':p' . $this->paramCounter++;
    }

    protected function qualify(string $column): string
    {
        return $this->alias ? "{$this->alias}.{$column}" : $column;
    }

    /** Factorisé : réutilisé par toSql() ET par Model::update()/delete() */
    protected function buildWhereClause(): string
    {
        if (empty($this->wheres)) {
            return '';
        }
        return ' WHERE ' . implode(' AND ', array_map(fn($w) => $w['sql'], $this->wheres));
    }

    public function toSql(): string
    {
        $cols = implode(',', $this->columns);
        $from = $this->table . ($this->alias ? " {$this->alias}" : '');
        $sql = "SELECT {$cols} FROM {$from}";

        foreach ($this->joins as $join) {
            $sql .= " {$join}";
        }

        $sql .= $this->buildWhereClause();

        if ($this->orderBy !== null) {
            $sql .= " ORDER BY {$this->orderBy}";
        }

        if ($this->limit !== null) {
            $sql .= $this->offset > 0
                ? " LIMIT {$this->offset},{$this->limit}"
                : " LIMIT {$this->limit}";
        }

        return $sql;
    }

    public function __toString(): string
    {
        return $this->toSql();
    }

    public function toParams(): array
    {
        $params = [];
        foreach ($this->wheres as $w) {
            $params += $w['params'];
        }
        return $params;
    }

    public function lastQuery(): string
    {
        return $this->toSql();
    }

    public function get(?Database $db = null): array
    {
        $db ??= Database::default();
        return $db->run($this->toSql(), $this->toParams())->fetchAll();
    }

    public function first(?Database $db = null): ?array
    {
        $original = $this->limit;
        $this->limit(1);
        $row = $this->get($db);
        $this->limit = $original;
        return $row[0] ?? null;
    }

    public function count(?Database $db = null): int
    {
        $db ??= Database::default();
        $clone = clone $this;
        $clone->columns = ['COUNT(*) as total'];
        $clone->orderBy = null;
        $row = $db->run($clone->toSql(), $clone->toParams())->fetch();
        return (int) ($row['total'] ?? 0);
    }
}
