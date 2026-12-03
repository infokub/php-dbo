<?php
declare(strict_types=1);

namespace Infokub\DBO;

final class FieldList
{
    public const T_TEXT = 'text';
    public const T_NUM  = 'num';
    public const T_DATE = 'date';
    public const T_BOOL = 'bool';
    public const T_SQL  = 'sql';

    private array $fields = [];
    private array $values = [];

    public function add(
        string $name,
        string $type
    ): static {
        $this->fields[$name] = $type;
        return $this;
    }

    public function import(FieldList $fields): static
    {
        $this->fields = array_merge($this->fields, $fields->fields);
        return $this;
    }

    public function has(string $field): bool
    {
        return array_key_exists($field, $this->fields);
    }

    public function type(string $field): ?string
    {
        return $this->fields[$field] ?? null;
    }

    public function names(): array
    {
        return array_keys($this->fields);
    }

    public function preparedNames(): array
    {
        return array_keys($this->values);
    }

    public function isSet(string $field): bool
    {
        return array_key_exists($field, $this->values);
    }

    public function value(string $field, mixed $value = null): static
    {
        if ($this->has($field)) {
            $this->values[$field] = $value;
        }

        return $this;
    }

    public function values(array $values): static
    {
        foreach ($values as $field => $value) {
            $this->value($field, $value);
        }

        return $this;
    }

    public function field(string $field): mixed
    {
        return $this->values[$field] ?? null;
    }

    public function clear(): static
    {
        $this->values = [];
        return $this;
    }

    public function cast(string $field, mixed $value): mixed
    {
        if (!$this->has($field)) {
            throw new \InvalidArgumentException("Unknown field: {$field}");
        }

        if ($value === null) {
            return null;
        }

        return match ($this->fields[$field]) {
            self::T_NUM  => is_numeric($value) ? $value + 0 : 0,
            self::T_DATE => $this->castDate($value),
            self::T_BOOL => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            self::T_SQL  => $value,
            default      => (string) $value,
        };
    }

    public function castAll(array $data): array
    {
        $result = [];

        foreach ($data as $field => $value) {
            $result[$field] = $this->cast($field, $value);
        }

        return $result;
    }

    private function castDate(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        if (!preg_match(
            '#^([0-9]{1,2})/([0-9]{1,2})/([0-9]{4})( ([0-9]{2}:[0-9]{2}:[0-9]{2}))?$#',
            $value,
            $matches
        )) {
            return $value;
        }

        [, $day, $month, $year] = $matches;

        return sprintf(
            '%04d-%02d-%02d%s',
            (int) $year,
            (int) $month,
            (int) $day,
            $matches[4] ?? ''
        );
    }
}