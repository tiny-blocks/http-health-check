<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use Doctrine\DBAL\Connection;
use TinyBlocks\HttpHealthCheck\Health;

final readonly class DatabaseQuery
{
    private function __construct(private ?string $sql, private Connection $connection)
    {
    }

    public static function from(?string $sql, Connection $connection): DatabaseQuery
    {
        return new DatabaseQuery(sql: $sql, connection: $connection);
    }

    public function health(): Health
    {
        return Attempt::of(probe: function (): Health {
            $sql = ($this->sql ?? $this->connection->getDatabasePlatform()->getDummySelectSQL());
            $this->connection->executeQuery($sql);

            return Health::up();
        })->health();
    }

    public function isRefusedByLiveSession(): bool
    {
        return !is_null($this->sql)
            && $this->connection->isConnected()
            && DatabaseQuery::from(sql: null, connection: $this->connection)->health()->isUp();
    }
}
