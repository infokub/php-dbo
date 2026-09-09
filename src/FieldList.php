<?php
declare(strict_types=1);

namespace App\Db;

/**
 * Remplace SKFieldList.
 *
 * Avant : chaque champ produisait lui-même son fragment SQL échappé
 * ("'".addslashes($v)."'", floatval($v), parsing de date à la main...)
 * pour être concaténé dans la requête.
 *
 * Avec PDO + requêtes préparées, l'échappement n'a plus de raison d'être :
 * les valeurs sont toujours liées via bindValue(), jamais concaténées.
 * Le rôle de FieldList devient donc :
 *   1. décrire les colonnes valides d'une table (whitelist anti-erreur/injection de nom de colonne)
 *   2. normaliser/caster une valeur PHP vers ce que la colonne attend avant binding
 *      (ex: 'num' -> float, 'date' -> format Y-m-d H:i:s, 'sql' -> passe telle quelle)
 */
final class FieldList
{
    public const T_TEXT = 'text';
    public const T_NUM  = 'num';
    public const T_DATE = 'date';
    public const T_SQL  = 'sql'; // valeur volontairement non castée, ex: expression SQL (NOW(), etc.)

    /** @var array<string,string> nom de colonne => type */
    private array $fields = [];

    public function add(string $name, string $type): static
    {
        $this->fields[$name] = $type;
        return $this;
    }

    public function import(FieldList $other): static
    {
        $this->fields = array_merge($this->fields, $other->fields);
        return $this;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->fields);
    }

    public function type(string $name): ?string
    {
        return $this->fields[$name] ?? null;
    }

    /** @return string[] */
    public function names(): array
    {
        return array_keys($this->fields);
    }

    /**
     * Caste une valeur PHP selon le type déclaré de la colonne, prête à être
     * liée via bindValue(). Ne fait plus d'échappement de string.
     */
    public function cast(string $name, mixed $value): mixed
    {
        if (!$this->has($name)) {
            throw new \InvalidArgumentException("Colonne inconnue : {$name}");
        }

        if ($value === null) {
            return null;
        }

        return match ($this->fields[$name]) {
            self::T_NUM  => is_numeric($value) ? $value + 0 : 0, // +0 : int si possible, sinon float
            self::T_DATE => $this->castDate($value),
            self::T_SQL  => $value, // laissé tel quel, à l'appelant de garantir que ce n'est pas une entrée utilisateur brute
            default      => (string) $value, // T_TEXT et types inconnus
        };
    }

    /**
     * Convertit dd/mm/yyyy[ HH:MM:SS] -> yyyy-mm-dd[ HH:MM:SS].
     * Si la valeur est déjà au format SQL ou n'est pas reconnue, elle est renvoyée telle quelle.
     */
    private function castDate(string $value): string
    {
        if (!preg_match('#^([0-9]{1,2})/([0-9]{1,2})/([0-9]{4})( ([0-9]{2}:[0-9]{2}:[0-9]{2}))?$#', $value, $m)) {
            return $value;
        }

        [, $day, $month, $year] = $m;
        $time = $m[4] ?? '';

        return sprintf('%04d-%02d-%02d%s', (int) $year, (int) $month, (int) $day, $time);
    }

    /**
     * Caste un tableau colonne => valeur en une seule passe (utilisé par Model::insert/updateById).
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function castAll(array $data): array
    {
        $out = [];
        foreach ($data as $name => $value) {
            $out[$name] = $this->cast($name, $value);
        }
        return $out;
    }
}
