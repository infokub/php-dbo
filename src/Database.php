<?php
declare(strict_types=1);

namespace Infokub\DBO;

use PDO;
use PDOStatement;
use Infokub\Common\Logger;

final class Database
{
    private static ?self $default = null;

    private PDO $pdo;
    private int $transactionLevel = 0;

    public function __construct(
		string $host,
		string $database,
		string $user,
		string $password
	) {
		$this->pdo = new PDO(
			"mysql:host={$host};dbname={$database};charset=utf8mb4",
			$user,
			$password,
			[
				PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				PDO::ATTR_EMULATE_PREPARES   => false,
			]
		);

		if (self::$default === null) {
			self::$default = $this;
		}
	}

    public static function default(): self
    {
        return self::$default
            ?? throw new \RuntimeException(
                'Default database has not been initialized.'
            );
    }

    public static function setDefault(self $database): void
    {
        self::$default = $database;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function run(
        string $sql,
        array $params = []
    ): PDOStatement {
        if (defined('MODE') && MODE !== 'prod') {
            Logger::log(
                $sql . ' -- ' . json_encode($params),
                'sql'
            );
        }

        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    public function lastInsertId(): string
    {
        return $this->pdo->lastInsertId();
    }

    public function transaction(callable $callback): mixed
    {
        $this->begin();

        try {
            $result = $callback($this);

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

        ++$this->transactionLevel;
    }

    private function commit(): void
    {
        --$this->transactionLevel;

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