<?php
declare(strict_types=1);

namespace Infokub\DBO;

abstract class QueryBuilder
{
    protected string $table;
    protected ?string $alias;

    protected ?FieldList $fieldList = null;

    protected array $joins = [];
    protected array $conditions = [];
    protected array $groupBy = [];
    protected array $orderBy = [];

    protected ?int $limit = null;
    protected ?int $offset = null;

    protected ?string $customQuery = null;

    protected array $functions = [];

    public function __construct(
        string $table,
        ?string $alias = null
    ) {
        $this->table = $table;
        $this->alias = $alias;
    }

    public function withFields(FieldList $fields): static
    {
        $this->fieldList = $fields;

        return $this;
    }

    public function queryFields(): ?FieldList
    {
        return $this->fieldList;
    }

    public function alias(?string $alias): static
    {
        $this->alias = $alias;

        return $this;
    }

    protected function tableReference(): string
    {
        if ($this->alias === null) {
            return $this->table;
        }

        return $this->table . ' ' . $this->alias;
    }

    protected function fieldReference(string $field): string
    {
        if (
            $this->alias === null
            || str_contains($field, '.')
        ) {
            return $field;
        }

        return $this->alias . '.' . $field;
    }

    public function join(
        string $type,
        string $table,
        string $onSql
    ): static {
        $this->joins[] =
            strtoupper($type)
            . ' JOIN '
            . $table
            . ' ON '
            . $onSql;

        return $this;
    }

    public function innerJoin(
        string $table,
        string $onSql
    ): static {
        return $this->join(
            'INNER',
            $table,
            $onSql
        );
    }

    public function leftJoin(
        string $table,
        string $onSql
    ): static {
        return $this->join(
            'LEFT OUTER',
            $table,
            $onSql
        );
    }

    public function where(
        string|array $field,
        string $operator = '=',
        mixed $value = null
    ): static {
        if (is_array($field)) {
            foreach ($field as $name => $conditionValue) {
                $this->conditions[] = [
                    'field'    => $name,
                    'operator' => '=',
                    'value'    => $conditionValue,
                    'function' => $this->functions[$name] ?? null,
                ];
            }

            return $this;
        }

        $this->conditions[] = [
            'field'    => $field,
            'operator' => strtoupper($operator),
            'value'    => $value,
            'function' => $this->functions[$field] ?? null,
        ];

        return $this;
    }

    public function whereIn(
        string $field,
        array $values
    ): static {
        $this->conditions[] = [
            'field'    => $field,
            'operator' => 'IN',
            'value'    => $values,
            'function' => $this->functions[$field] ?? null,
        ];

        return $this;
    }

    public function whereNull(string $field): static
    {
        return $this->where(
            $field,
            'IS NULL',
            null
        );
    }

    public function whereNotNull(string $field): static
    {
        return $this->where(
            $field,
            'IS NOT NULL',
            null
        );
    }

    public function applyFunction(
        string $field,
        string $function
    ): static {
        $this->functions[$field] = $function;

        return $this;
    }

    public function groupBy(
        string|array $fields
    ): static {
        if (is_array($fields)) {
            foreach ($fields as $field) {
                $this->groupBy[] = $field;
            }

            return $this;
        }

        $this->groupBy[] = $fields;

        return $this;
    }

    public function orderBy(
        string $field,
        string $direction = 'ASC'
    ): static {
        $this->orderBy[] = [
            'field'     => $field,
            'direction' => strtoupper($direction),
        ];

        return $this;
    }

    public function limit(
        int $limit,
        int $offset = 0
    ): static {
        $this->limit = $limit;
        $this->offset = $offset;

        return $this;
    }

    public function customQuery(string $query): static
    {
        $this->customQuery = $query;

        return $this;
    }

    public function get(
        array|string $columns = '*',
        ?Database $db = null
    ): array {
        $result = $this->select(
            $columns,
            $db
        );

        return $result->all() ?? [];
    }

    public function first(
        ?Database $db = null,
        array|string $columns = '*'
    ): ?array {
        $this->limit(1);

        return $this
            ->select($columns, $db)
            ->fetch();
    }

    public function select(
        array|string $columns = '*',
        ?Database $db = null
    ): Result {
        $db ??= Database::default();

        try {
            $params = [];

            $sql = $this->buildSelect(
                $columns,
                $params
            );

            return new Result(
                $db->run($sql, $params),
                $sql
            );
        } finally {
            $this->reset();
        }
    }

    protected function buildSelect(
        array|string $columns,
        array &$params
    ): string {
        if (is_array($columns)) {
            $columns = implode(',', $columns);
        }

        if ($this->customQuery !== null) {
            $sql = $this->customQuery;
        } else {
            $sql = sprintf(
                'SELECT %s FROM %s',
                $columns,
                $this->tableReference()
            );
        }

        foreach ($this->joins as $join) {
            $sql .= ' ' . $join;
        }

        $where = $this->buildWhere($params);

        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }

        if ($this->groupBy !== []) {
            $groups = [];

            foreach ($this->groupBy as $field) {
                $groups[] = $this->fieldReference($field);
            }

            $sql .= ' GROUP BY ' . implode(',', $groups);
        }

        if ($this->orderBy !== []) {
            $order = [];

            foreach ($this->orderBy as $item) {
                $direction = $item['direction'];

                if (!in_array(
                    $direction,
                    ['ASC', 'DESC'],
                    true
                )) {
                    throw new \InvalidArgumentException(
                        'Invalid ORDER BY direction.'
                    );
                }

                $order[] =
                    $this->fieldReference($item['field'])
                    . ' '
                    . $direction;
            }

            $sql .= ' ORDER BY ' . implode(',', $order);
        }

        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;

            if (
                $this->offset !== null
                && $this->offset > 0
            ) {
                $sql .= ' OFFSET ' . $this->offset;
            }
        }

        return $sql;
    }

    protected function buildWhere(array &$params): string
    {
        if ($this->conditions === []) {
            return '';
        }

        $groups = [];

        foreach ($this->conditions as $condition) {
            $field = $this->fieldReference(
                $condition['field']
            );

            $function = $condition['function'];

            if ($function !== null) {
                $field =
                    $function
                    . '('
                    . $field
                    . ')';
            }

            $operator = $condition['operator'];
            $value = $condition['value'];

            if (
                $operator === 'IS NULL'
                || $operator === 'IS NOT NULL'
            ) {
                $groups[] =
                    $field
                    . ' '
                    . $operator;

                continue;
            }

            if ($operator === 'IN') {
                $placeholders = [];

                foreach ($value as $item) {
                    $placeholder =
                        ':p'
                        . count($params);

                    $params[$placeholder] = $item;
                    $placeholders[] = $placeholder;
                }

                $groups[] =
                    $field
                    . ' IN ('
                    . implode(',', $placeholders)
                    . ')';

                continue;
            }

            $placeholder =
                ':p'
                . count($params);

            $params[$placeholder] = $value;

            $groups[] =
                $field
                . ' '
                . $operator
                . ' '
                . $placeholder;
        }

        return implode(' AND ', $groups);
    }

    public function insert(
        array $data,
        ?Database $db = null
    ): int|string {
        $db ??= Database::default();

        try {
            if ($this->fieldList !== null) {
                $data = $this->fieldList->castAll($data);
            }

            $columns = array_keys($data);
            $placeholders = [];
            $params = [];

            foreach ($data as $field => $value) {
                $placeholder = ':' . $field;

                $placeholders[] = $placeholder;
                $params[$placeholder] = $value;
            }

            $sql = sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $this->table,
                implode(',', $columns),
                implode(',', $placeholders)
            );

            $db->run(
                $sql,
                $params
            );

            return $db->lastInsertId();
        } finally {
            $this->reset();
        }
    }

    public function update(
        array $data,
        ?Database $db = null
    ): bool {
        $db ??= Database::default();

        try {
            if ($this->fieldList !== null) {
                $data = $this->fieldList->castAll($data);
            }

            $sets = [];
            $params = [];

            foreach ($data as $field => $value) {
                $placeholder =
                    ':set_' . $field;

                $sets[] =
                    $field
                    . ' = '
                    . $placeholder;

                $params[$placeholder] = $value;
            }

            $where = $this->buildWhere($params);

            $sql = sprintf(
                'UPDATE %s SET %s',
                $this->tableReference(),
                implode(',', $sets)
            );

            if ($where !== '') {
                $sql .= ' WHERE ' . $where;
            }

            return $db
                ->run($sql, $params)
                ->rowCount() > 0;
        } finally {
            $this->reset();
        }
    }

    public function delete(
        ?Database $db = null
    ): bool {
        $db ??= Database::default();

        try {
            $params = [];

            $sql =
                'DELETE FROM '
                . $this->tableReference();

            $where = $this->buildWhere($params);

            if ($where !== '') {
                $sql .= ' WHERE ' . $where;
            }

            return $db
                ->run($sql, $params)
                ->rowCount() > 0;
        } finally {
            $this->reset();
        }
    }

    public function reset(): static
    {
        $this->joins = [];
        $this->conditions = [];
        $this->groupBy = [];
        $this->orderBy = [];
        $this->limit = null;
        $this->offset = null;
        $this->customQuery = null;
        $this->functions = [];

        return $this;
    }
}