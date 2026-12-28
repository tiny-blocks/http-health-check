<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use Doctrine\DBAL\Connection;
use TinyBlocks\HttpHealthCheck\Health;

final readonly class DatabaseProbe
{
    private function __construct(private DatabaseQuery $query, private Connection $connection)
    {
    }

    public static function from(?string $query, Connection $connection): DatabaseProbe
    {
        return new DatabaseProbe(
            query: DatabaseQuery::from(sql: $query, connection: $connection),
            connection: $connection
        );
    }

    public function health(): Health
    {
        if (!$this->connection->isConnected() || $this->connection->isTransactionActive()) {
            return $this->query->health();
        }

        $health = $this->query->health();

        if ($health->isUp() || $this->query->isRefusedByLiveSession()) {
            return $health;
        }

        $this->connection->close();

        return $this->query->health();
    }
}
