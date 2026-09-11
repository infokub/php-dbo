<?php
declare(strict_types=1);

namespace Infokub\DBO;

use PDOStatement;

final class Result
{
    public function __construct(
        private readonly PDOStatement $statement,
        private readonly string $sql
    ) {
    }

    public function query(): string
    {
        return $this->sql;
    }

    public function fetch(): ?array
    {
        $row = $this->statement->fetch();

        return $row === false ? null : $row;
    }

    public function all(): ?array
    {
        $rows = $this->statement->fetchAll();

        return $rows === [] ? null : $rows;
    }

    public function rows(): int
    {
        return $this->statement->rowCount();
    }
}