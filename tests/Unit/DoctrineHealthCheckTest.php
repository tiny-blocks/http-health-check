<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\HttpHealthCheck\DoctrineHealthCheck;

final class DoctrineHealthCheckTest extends TestCase
{
    public function testFromThenNameIsNull(): void
    {
        /** @Given a DBAL connection */
        $connection = $this->createStub(Connection::class);

        /** @When building the check from the connection */
        $name = DoctrineHealthCheck::from(connection: $connection)->name();

        /** @Then the name is null */
        self::assertNull($name);
    }

    public function testFromThenComponentIsDatabase(): void
    {
        /** @Given a DBAL connection */
        $connection = $this->createStub(Connection::class);

        /** @When building the check from the connection */
        $component = DoctrineHealthCheck::from(connection: $connection)->component();

        /** @Then the component is database */
        self::assertSame('database', $component);
    }

    public function testWithNameThenReflectsGivenName(): void
    {
        /** @Given a DBAL connection */
        $connection = $this->createStub(Connection::class);

        /** @When setting a discriminator name */
        $name = DoctrineHealthCheck::from(connection: $connection)->withName('primary')->name();

        /** @Then the name reflects the given value */
        self::assertSame('primary', $name);
    }

    #[DataProvider('lostSessionsDataProvider')]
    public function testCheckWhenSessionWasLostThenHealthIsUp(string $message): void
    {
        /** @Given a database */
        $database = new DatabaseFake();

        /** @And a connection to it */
        $connection = new Connection(params: [], driver: $database);

        /** @And the connection opened a session */
        $connection->executeQuery('SELECT 1');

        /** @And the session was lost since then */
        $database->loseSession(message: $message);

        /** @When checking the database */
        $health = DoctrineHealthCheck::from(connection: $connection)->check();

        /** @Then the health is up, because the database accepts a new session */
        self::assertTrue($health->isUp());

        /** @And the application works again on the same connection */
        self::assertSame(1, $connection->fetchOne('SELECT 1'));
    }

    public function testWithQueryWhenCheckingThenUsesGivenQuery(): void
    {
        /** @Given a database platform exposing a dummy select */
        $platform = $this->createStub(AbstractPlatform::class);

        /** @And the platform returns its dummy select */
        $platform->method('getDummySelectSQL')->willReturn('SELECT 1');

        /** @And a DBAL connection backed by that platform */
        $connection = $this->createMock(Connection::class);

        /** @And the connection resolves the platform */
        $connection->method('getDatabasePlatform')->willReturn($platform);

        /** @And the connection expects the custom probe query, not the platform default */
        $connection->expects(self::once())->method('executeQuery')->with('SELECT version()');

        /** @When checking the database with a custom query */
        $health = DoctrineHealthCheck::from(connection: $connection)->withQuery('SELECT version()')->check();

        /** @Then the health is up */
        self::assertTrue($health->isUp());
    }

    public function testCheckWhenOnlyTheQueryFailsThenSessionIsKept(): void
    {
        /** @Given a database */
        $database = new DatabaseFake();

        /** @And a connection to it */
        $connection = new Connection(params: [], driver: $database);

        /** @And a temporary table, which lives as long as the session */
        $connection->executeStatement('CREATE TEMPORARY TABLE carts (id INTEGER)');

        /** @When checking the database with a query that it refuses */
        $health = DoctrineHealthCheck::from(connection: $connection)
            ->withQuery(query: 'SELECT * FROM missing')
            ->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the temporary table is still there */
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM carts'));
    }

    public function testCheckWhenConnectionWasNeverOpenThenConnectsOnce(): void
    {
        /** @Given a database */
        $database = new DatabaseFake();

        /** @And the database refuses connections */
        $database->stop(message: 'connection refused');

        /** @When checking the database */
        $health = DoctrineHealthCheck::from(connection: new Connection(params: [], driver: $database))->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And only one connection was tried */
        self::assertSame(1, $database->openings());
    }

    public function testCheckWhenDefaultProbeThenIssuesPlatformDummySelect(): void
    {
        /** @Given a database platform exposing a dummy select */
        $platform = $this->createStub(AbstractPlatform::class);

        /** @And the platform returns its dummy select */
        $platform->method('getDummySelectSQL')->willReturn('SELECT 1 AS health');

        /** @And a DBAL connection backed by that platform */
        $connection = $this->createMock(Connection::class);

        /** @And the connection resolves the platform */
        $connection->method('getDatabasePlatform')->willReturn($platform);

        /** @And the connection expects the platform dummy select as the probe */
        $connection->expects(self::once())->method('executeQuery')->with('SELECT 1 AS health');

        /** @When checking the database with the default probe */
        $health = DoctrineHealthCheck::from(connection: $connection)->check();

        /** @Then the health is up */
        self::assertTrue($health->isUp());
    }

    #[DataProvider('lostSessionsDataProvider')]
    public function testCheckWhenSessionWasLostAndQueryIsGivenThenHealthIsUp(string $message): void
    {
        /** @Given a database */
        $database = new DatabaseFake();

        /** @And a connection to it */
        $connection = new Connection(params: [], driver: $database);

        /** @And the connection opened a session */
        $connection->executeQuery('SELECT 1');

        /** @And the session was lost since then */
        $database->loseSession(message: $message);

        /** @When checking the database with a custom query */
        $health = DoctrineHealthCheck::from(connection: $connection)->withQuery(query: 'SELECT 2')->check();

        /** @Then the health is up, because the database accepts a new session */
        self::assertTrue($health->isUp());
    }

    public function testCheckWhenConnectionThrowsThenHealthIsDownWithNeutralDetail(): void
    {
        /** @Given the failure of an unreachable database */
        $failure = new RuntimeException(message: 'access denied for user root');

        /** @And a database platform exposing a dummy select */
        $platform = $this->createStub(AbstractPlatform::class);

        /** @And the platform returns its dummy select */
        $platform->method('getDummySelectSQL')->willReturn('SELECT 1');

        /** @And a DBAL connection backed by that platform */
        $connection = $this->createStub(Connection::class);

        /** @And the connection resolves the platform */
        $connection->method('getDatabasePlatform')->willReturn($platform);

        /** @And the connection throws on the probe query */
        $connection->method('executeQuery')->willThrowException($failure);

        /** @When checking the database */
        $health = DoctrineHealthCheck::from(connection: $connection)->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the detail is neutral */
        self::assertSame('The dependency did not answer its health probe.', $health->detail);

        /** @And the original failure is kept beside the detail */
        self::assertSame($failure, $health->failure());
    }

    public function testCheckWhenSessionWasLostInATransactionThenTransactionIsKept(): void
    {
        /** @Given a database */
        $database = new DatabaseFake();

        /** @And a connection to it */
        $connection = new Connection(params: [], driver: $database);

        /** @And a transaction in progress */
        $connection->beginTransaction();

        /** @And the session was lost since then */
        $database->loseSession(message: 'SSL error: unexpected eof while reading');

        /** @When checking the database */
        $health = DoctrineHealthCheck::from(connection: $connection)->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the transaction is still the one of the application */
        self::assertTrue($connection->isTransactionActive());
    }

    public function testCheckWhenDatabaseStoppedThenFailureIsTheOneOfTheNewConnection(): void
    {
        /** @Given a database */
        $database = new DatabaseFake();

        /** @And a connection to it */
        $connection = new Connection(params: [], driver: $database);

        /** @And the connection opened a session */
        $connection->executeQuery('SELECT 1');

        /** @And the session was lost since then */
        $database->loseSession(message: 'SSL error: unexpected eof while reading');

        /** @And the database refuses new connections */
        $database->stop(message: 'connection refused');

        /** @When checking the database */
        $health = DoctrineHealthCheck::from(connection: $connection)->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the failure tells why the database cannot be reached now */
        self::assertStringContainsString('connection refused', (string)$health->failure()?->getMessage());
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function lostSessionsDataProvider(): array
    {
        return [
            'Loss that the driver recognizes'         => ['message' => 'server closed the connection unexpectedly'],
            'Loss that the driver does not recognize' => ['message' => 'SSL error: unexpected eof while reading']
        ];
    }
}
