<?php
declare(strict_types=1);

namespace Infokub\DBO;

use PDO;
use PDOStatement;
use Infokub\Common\Logger;

/**
 * Remplace SKDBO.
 * Instanciable librement (plusieurs connexions possibles), avec un
 * singleton auto-référencé paresseux via default() pour l'usage courant
 * où on ne veut pas repasser $db partout.
 */
final class Database
{
    private static ?self $default = null;

    private PDO $pdo;
    private int $transactionLevel = 0;

    public function __construct(string $dsn, string $user, string $pwd)
    {
        $this->pdo = new PDO($dsn, $user, $pwd, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    /**
     * Singleton paresseux : se construit lui-même à partir des constantes
     * SQL_HOST/SQL_DB/SQL_USER/SQL_PWD au premier appel, si personne n'a
     * fourni de connexion explicite avant.
     */
    public static function default(): self
    {
        return self::$default ??= new self(
            'mysql:host=' . SQL_HOST . ';dbname=' . SQL_DB . ';charset=utf8mb4',
            SQL_USER,
            SQL_PWD
        );
    }

    /** Permet de remplacer le singleton (tests, connexion secondaire, etc.) */
    public static function setDefault(self $db): void
    {
        self::$default = $db;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<string,mixed> $params
     */
    public function run(string $sql, array $params = []): PDOStatement
    {
        if (defined('MODE') && MODE !== 'prod') {
            Logger::log($sql . ' -- ' . json_encode($params), 'sql');
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function lastInsertId(): string
    {
        return $this->pdo->lastInsertId();
    }

    public function transaction(callable $fn): mixed
    {
        $this->begin();
        try {
            $result = $fn($this);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    private function begin(): void
    {
        if ($this->transactionLevel === 0) {
            $this->pdo->beginTransaction();
        }
        $this->transactionLevel++;
    }

    private function commit(): void
    {
        $this->transactionLevel--;
        if ($this->transactionLevel === 0) {
            $this->pdo->commit();
        }
    }

    private function rollback(): void
    {
        if ($this->transactionLevel > 0) {
            $this->pdo->rollBack();
        }
        $this->transactionLevel = 0;
    }
}