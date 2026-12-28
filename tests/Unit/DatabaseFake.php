<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\PDO\Connection as Session;
use Doctrine\DBAL\Driver\PDO\Exception;
use Pdo\Sqlite;
use PDOException;
use SensitiveParameter;
use SQLite3;

final class DatabaseFake extends AbstractPostgreSQLDriver
{
    private ?string $outage = null;

    private ?Sqlite $session = null;

    private int $openings = 0;

    public function stop(string $message): void
    {
        $this->outage = $message;
    }

    public function connect(#[SensitiveParameter] array $params): Connection
    {
        $this->openings++;

        if (!is_null($this->outage)) {
            throw Exception::new(new PDOException(message: $this->outage));
        }

        $this->session = new Sqlite('sqlite::memory:');

        return new Session($this->session);
    }

    public function openings(): int
    {
        return $this->openings;
    }

    public function loseSession(string $message): void
    {
        $this->session?->setAuthorizer(static fn(int $action): int => match ($action) {
            SQLite3::TRANSACTION => Sqlite::OK,
            default              => throw new PDOException(message: $message)
        });
    }
}
