<?php
declare(strict_types=1);

namespace Infokub\DBO;

abstract class Model extends QueryBuilder
{
    protected static string $tableName;

    protected static string|array $primaryKey = 'id';

    protected static ?string $tableAlias = null;

    private static array $fieldListCache = [];

    protected ?Database $database;

    public function __construct(?Database $database = null)
    {
        $this->database = $database;

        parent::__construct(
            static::$tableName,
            static::$tableAlias
        );

        $this->withFields(static::fields());
    }

    abstract protected static function defineFields(): FieldList;

    public static function fields(): FieldList
    {
        return self::$fieldListCache[static::class]
            ??= static::defineFields();
    }

    public static function primaryKeyName(): string|array
    {
        return static::$primaryKey;
    }

    public static function tableName(): string
    {
        return static::$tableName;
    }

    public static function tableAlias(): string
    {
        return static::$tableAlias ?? static::$tableName;
    }
	
	public function joinTo(
		string $fieldSource,
		string $modelDest,
		string $fieldDest
	): static {
		if (!is_a($modelDest, self::class, true)) {
			throw new \InvalidArgumentException(
				"Invalid destination model: {$modelDest}"
			);
		}

		if (!static::fields()->has($fieldSource)) {
			throw new \InvalidArgumentException(
				'Unknown source field: ' . static::class . '::' . $fieldSource
			);
		}

		if (!$modelDest::fields()->has($fieldDest)) {
			throw new \InvalidArgumentException(
				'Unknown destination field: ' . $modelDest . '::' . $fieldDest
			);
		}

		$sourceAlias = static::tableAlias();
		$destAlias = $modelDest::tableAlias();

		$destTable = $modelDest::tableName();

		if ($destAlias !== $destTable) {
			$destTable .= ' ' . $destAlias;
		}

		return $this->innerJoin(
			$destTable,
			$sourceAlias . '.' . $fieldSource
				. ' = '
				. $destAlias . '.' . $fieldDest
		);
	}

    public function find(array $conditions): ?array
    {
        foreach ($conditions as $field => $value) {
            if (is_array($value)) {
                $this->where($field, $value);
            } else {
                $this->where($field, '=', $value);
            }
        }

        return $this->first($this->database);
    }

    public function updateById(array $id, array $data): bool
    {
        foreach ($this->primaryKeyValues($id) as $field => $value) {
            $this->where($field, '=', $value);
        }

        return $this->update($data, $this->database);
    }

    public function deleteById(array $id): bool
    {
        foreach ($this->primaryKeyValues($id) as $field => $value) {
            $this->where($field, '=', $value);
        }

        return $this->delete($this->database);
    }

    private function primaryKeyValues(int|string|array $id): array
	{
		if (is_string(static::$primaryKey)) {
			if (is_array($id)) {
				if (!array_key_exists(static::$primaryKey, $id)) {
					throw new \InvalidArgumentException(
						'Missing primary key value: ' . static::$primaryKey
					);
				}

				return [
					static::$primaryKey => $id[static::$primaryKey],
				];
			}

			return [
				static::$primaryKey => $id,
			];
		}

		if (!is_array($id)) {
			throw new \InvalidArgumentException(
				'Composite primary key requires an associative array.'
			);
		}

		$result = [];

		foreach (static::$primaryKey as $field) {
			if (!array_key_exists($field, $id)) {
				throw new \InvalidArgumentException(
					"Missing primary key value: {$field}"
				);
			}

			$result[$field] = $id[$field];
		}

		return $result;
	}
}