<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle;

/** Materialized results only: neither PDO nor statements may escape the file lock. */
final class CoordinatedSession
{
    /** @internal Created and closed by ConnectionCoordinator. */
    public function __construct(private ?\PDO $connection)
    {
    }

    public function execute(string $sql, array $parameters = []): int
    {
        $statement = $this->database()->prepare($sql);
        $statement->execute($parameters);

        return $statement->rowCount();
    }

    public function fetchAll(string $sql, array $parameters = []): array
    {
        $statement = $this->database()->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function fetchOne(string $sql, array $parameters = []): mixed
    {
        $statement = $this->database()->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchColumn();
    }

    /** @internal Invalidates even a session retained by the callback. */
    public function close(): void
    {
        $this->connection = null;
    }

    private function database(): \PDO
    {
        return $this->connection ?? throw new \LogicException('DuckDB session has ended. Start another coordinated operation.');
    }
}
