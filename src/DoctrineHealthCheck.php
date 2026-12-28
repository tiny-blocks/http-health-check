<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Doctrine\DBAL\Connection;
use TinyBlocks\HttpHealthCheck\Internal\DatabaseProbe;

/**
 * {@see HealthCheck} that verifies database availability through a Doctrine DBAL connection.
 *
 * <p>The default probe is the platform's own dummy select, resolved from the connection, so the
 * check works on any DBAL platform without assuming a specific database. A custom probe query can
 * be supplied with {@see withQuery()}.</p>
 *
 * <p>A connection that was open before the probe and lost its session is closed, and the probe runs once more on a
 * new one, so that probe can take twice the limit of time. This never happens inside a transaction, nor when the
 * session answers and only the query fails.</p>
 *
 * <p>Give the check a connection of its own with a short limit of time, because it waits for as long as the driver
 * does. <code>PDO::ATTR_TIMEOUT</code> is enough to open a connection in PostgreSQL. In MySQL it limits only the TCP
 * connect, and a server that accepts and stays silent holds the check, unless the <code>mysqli</code> driver is used
 * with <code>MYSQLI_OPT_READ_TIMEOUT</code>.</p>
 *
 * <p>It checks one connection. With <code>PrimaryReadReplicaConnection</code> that is a replica, so give the primary
 * a connection of its own and a second check, told apart with {@see withName()}.</p>
 */
final readonly class DoctrineHealthCheck implements HealthCheck
{
    private function __construct(private ?string $name, private ?string $query, private Connection $connection)
    {
    }

    /**
     * Creates a DoctrineHealthCheck probing the given connection with the platform default select.
     *
     * @param Connection $connection The DBAL connection used to check the database, configured with a short timeout.
     * @return DoctrineHealthCheck The check.
     */
    public static function from(Connection $connection): DoctrineHealthCheck
    {
        return new DoctrineHealthCheck(name: null, query: null, connection: $connection);
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function check(): Health
    {
        return DatabaseProbe::from(query: $this->query, connection: $this->connection)->health();
    }

    /**
     * Returns a copy of the DoctrineHealthCheck with the discriminator name set.
     *
     * @param string $name The discriminator distinguishing this check in the report.
     * @return DoctrineHealthCheck A new check carrying the given name.
     */
    public function withName(string $name): DoctrineHealthCheck
    {
        return new DoctrineHealthCheck(name: $name, query: $this->query, connection: $this->connection);
    }

    public function component(): string
    {
        return 'database';
    }

    /**
     * Returns a copy of the DoctrineHealthCheck with the probe query replaced.
     *
     * @param string $query The SQL query issued to verify availability.
     * @return DoctrineHealthCheck A new check using the given query.
     */
    public function withQuery(string $query): DoctrineHealthCheck
    {
        return new DoctrineHealthCheck(name: $this->name, query: $query, connection: $this->connection);
    }
}
