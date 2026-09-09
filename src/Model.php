<?php
declare(strict_types=1);

namespace App\Db;

/**
 * Remplace SKTable. Hérite de QueryBuilder (comme Comment héritait de
 * SKTable) : pas de duplication de la construction SQL. insert/update/delete
 * réutilisent l'état déjà accumulé par le builder ($this->table, $this->wheres
 * via buildWhereClause(), $this->toParams()) au lieu de le reconstruire.
 *
 * ->where()->orderBy()->limit() restent chaînables sur un Model exactement
 * comme sur un QueryBuilder brut : c'est la même classe, augmentée.
 */
abstract class Model extends QueryBuilder
{
    protected static string $tableName;
    protected static string $primaryKey = 'id';
    protected static ?string $tableAlias = null;

    private static array $fieldListCache = [];

    protected array $attributes = [];

    public function __construct(array $attributes = [])
    {
        parent::__construct(static::$tableName, static::$tableAlias);
        $this->withFields(static::fields());
        $this->attributes = $attributes;
    }

    public function __get(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
    }

    public function toArray(): array
    {
        return $this->attributes;
    }

    /**
     * Déclaration des colonnes, à implémenter par sous-classe :
     *   protected static function defineFields(): FieldList
     *   {
     *       return (new FieldList())->add('com_id', FieldList::T_NUM)...;
     *   }
     */
    abstract protected static function defineFields(): FieldList;

    /** Cache statique par classe : defineFields() n'est appelé qu'une fois par sous-classe */
    public static function fields(): FieldList
    {
        return self::$fieldListCache[static::class] ??= static::defineFields();
    }

    public static function primaryKeyName(): string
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

    public static function fromRow(array $row): static
    {
        return new static($row);
    }

    // -- Point d'entrée pour chaîner : reprend TOUTES les méthodes de QueryBuilder --

    public static function query(): static
    {
        return new static();
    }

    public static function find(int|string $id, ?Database $db = null): ?static
    {
        $row = static::query()
            ->where(static::$primaryKey, '=', $id)
            ->first($db);

        return $row ? static::fromRow($row) : null;
    }

    public static function all(?Database $db = null): array
    {
        return array_map(
            static fn(array $row) => static::fromRow($row),
            static::query()->get($db)
        );
    }

    /**
     * Insère les $data fournis (ou $this->attributes si non précisé).
     * $this->table est celui posé par QueryBuilder au constructeur : pas de
     * duplication du nom de table entre Model et builder.
     */
    public function insert(?array $data = null, ?Database $db = null): int
    {
        $db ??= Database::default();
        $data = $this->fieldList->castAll($data ?? $this->attributes);

        $cols = array_keys($data);
        $placeholders = array_map(static fn($c) => ":{$c}", $cols);

        $sql = 'INSERT INTO ' . $this->table
            . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $placeholders) . ')';

        $params = [];
        foreach ($data as $col => $val) {
            $params[":{$col}"] = $val;
        }

        $db->run($sql, $params);
        $this->attributes[static::$primaryKey] = (int) $db->lastInsertId();
        return $this->attributes[static::$primaryKey];
    }

    /**
     * Met à jour les lignes correspondant au WHERE déjà posé via ->where().
     * Réutilise buildWhereClause()/toParams() de QueryBuilder : le WHERE
     * n'est écrit qu'une fois, que ce soit pour un select() ou un update().
     *
     * Usage : (new static())->where('com_id','=',$id)->update(['com_title' => $t]);
     */
    public function update(array $data, ?Database $db = null): bool
    {
        $db ??= Database::default();
        $data = $this->fieldList->castAll($data);

        $set = [];
        $params = $this->toParams(); // reprend les bindings du WHERE déjà posé
        foreach ($data as $col => $val) {
            $ph = ":set_{$col}";
            $set[] = "{$col} = {$ph}";
            $params[$ph] = $val;
        }

        $sql = 'UPDATE ' . $this->table . ' SET ' . implode(',', $set) . $this->buildWhereClause();

        return $db->run($sql, $params)->rowCount() > 0;
    }

    /** Raccourci : met à jour PAR clé primaire, sans avoir à poser le where() soi-même. */
    public static function updateById(int|string $id, array $data, ?Database $db = null): bool
    {
        return static::query()
            ->where(static::$primaryKey, '=', $id)
            ->update($data, $db);
    }

    /**
     * Supprime les lignes correspondant au WHERE déjà posé via ->where().
     * Même principe que update() : le WHERE n'est construit qu'une fois.
     */
    public function delete(?Database $db = null): bool
    {
        $db ??= Database::default();

        $sql = 'DELETE FROM ' . $this->table . $this->buildWhereClause();

        return $db->run($sql, $this->toParams())->rowCount() > 0;
    }

    public static function deleteById(int|string $id, ?Database $db = null): bool
    {
        return static::query()
            ->where(static::$primaryKey, '=', $id)
            ->delete($db);
    }
}
