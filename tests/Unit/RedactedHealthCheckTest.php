<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\HttpHealthCheck\Health;
use TinyBlocks\HttpHealthCheck\RedactedHealthCheck;

final class RedactedHealthCheckTest extends TestCase
{
    public function testNameWhenDecoratedCheckHasNameThenKeepsIt(): void
    {
        /** @Given a named check */
        $check = HealthCheckFake::withHealth(health: Health::up(), name: 'primary');

        /** @When redacting the check */
        $name = RedactedHealthCheck::from(check: $check)->name();

        /** @Then the name is the one of the decorated check */
        self::assertSame('primary', $name);
    }

    public function testCheckWhenDecoratedCheckIsUpThenDetailIsRemoved(): void
    {
        /** @Given a healthy check that writes its own detail */
        $check = HealthCheckFake::withHealth(health: Health::up(detail: 'connected to 10.0.0.7'));

        /** @When checking the dependency through the redacted check */
        $health = RedactedHealthCheck::from(check: $check)->check();

        /** @Then the health is up */
        self::assertTrue($health->isUp());

        /** @And there is no detail */
        self::assertNull($health->detail);
    }

    public function testCheckWhenDecoratedCheckIsDownThenDetailIsNeutral(): void
    {
        /** @Given a failing check that writes its own detail */
        $check = HealthCheckFake::withHealth(health: Health::down(detail: 'access denied for user root'));

        /** @When checking the dependency through the redacted check */
        $health = RedactedHealthCheck::from(check: $check)->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the detail is neutral */
        self::assertSame('The dependency did not answer its health probe.', $health->detail);

        /** @And no failure is attributed to the check */
        self::assertNull($health->failure());
    }

    public function testComponentWhenDecoratedCheckHasComponentThenKeepsIt(): void
    {
        /** @Given a check for the cache component */
        $check = HealthCheckFake::withHealth(health: Health::up(), component: 'cache');

        /** @When redacting the check */
        $component = RedactedHealthCheck::from(check: $check)->component();

        /** @Then the component is the one of the decorated check */
        self::assertSame('cache', $component);
    }

    public function testCheckWhenDecoratedCheckThrowsThenHealthIsDownWithNeutralDetail(): void
    {
        /** @Given the failure of an unreachable dependency */
        $failure = new RuntimeException(message: 'connection refused by 10.0.0.7');

        /** @And a check that throws it */
        $check = HealthCheckFake::withFailure(failure: $failure);

        /** @When checking the dependency through the redacted check */
        $health = RedactedHealthCheck::from(check: $check)->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the detail is neutral */
        self::assertSame('The dependency did not answer its health probe.', $health->detail);

        /** @And the original failure is kept beside the detail */
        self::assertSame($failure, $health->failure());
    }

    public function testCheckWhenDecoratedCheckFailsWithDetailThenKeepsTheFailureWithNeutralDetail(): void
    {
        /** @Given the failure of a dependency that refuses connections */
        $failure = new RuntimeException(message: 'connection refused by 10.0.0.7');

        /** @And a check that reports it with its own detail */
        $check = HealthCheckFake::withHealth(
            health: Health::failedWithDetail(detail: 'access denied for user root', failure: $failure)
        );

        /** @When checking the dependency through the redacted check */
        $health = RedactedHealthCheck::from(check: $check)->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the detail is neutral */
        self::assertSame('The dependency did not answer its health probe.', $health->detail);

        /** @And the original failure is kept beside the detail */
        self::assertSame($failure, $health->failure());
    }
}
