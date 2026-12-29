<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\HttpHealthCheck\Health;
use TinyBlocks\HttpHealthCheck\Status;

final class HealthTest extends TestCase
{
    public function testUpWhenDetailGivenThenCarriesDetail(): void
    {
        /** @When building a health with the status UP and a detail */
        $health = Health::up(detail: 'all good');

        /** @Then it carries the detail */
        self::assertSame('all good', $health->detail);
    }

    public function testDownWhenDetailGivenThenCarriesDetail(): void
    {
        /** @When building a DOWN health with a detail */
        $health = Health::down(detail: 'connection refused');

        /** @Then it carries the detail */
        self::assertSame('connection refused', $health->detail);
    }

    public function testUpWhenNoDetailThenStatusIsUpWithoutDetail(): void
    {
        /** @When building a health with the status UP and no detail */
        $health = Health::up();

        /** @Then the status is UP */
        self::assertSame(Status::UP, $health->status);

        /** @And there is no detail */
        self::assertNull($health->detail);

        /** @And the outcome reports up */
        self::assertTrue($health->isUp());

        /** @And the outcome does not report down */
        self::assertFalse($health->isDown());

        /** @And no failure is kept */
        self::assertNull($health->failure());
    }

    public function testDownWhenNoDetailThenStatusIsDownWithoutDetail(): void
    {
        /** @When building a DOWN health without a detail */
        $health = Health::down();

        /** @Then the status is DOWN */
        self::assertSame(Status::DOWN, $health->status);

        /** @And there is no detail */
        self::assertNull($health->detail);

        /** @And the outcome reports down */
        self::assertTrue($health->isDown());

        /** @And the outcome does not report up */
        self::assertFalse($health->isUp());

        /** @And no failure is kept */
        self::assertNull($health->failure());
    }

    public function testFailedWhenFailureGivenThenStatusIsDownWithNeutralDetail(): void
    {
        /** @Given the failure of an unreachable dependency */
        $failure = new RuntimeException(message: 'connection refused by 10.0.0.7');

        /** @When building a health from the failure */
        $health = Health::failed(failure: $failure);

        /** @Then the outcome reports down */
        self::assertTrue($health->isDown());

        /** @And the detail is neutral */
        self::assertSame('The dependency did not answer its health probe.', $health->detail);

        /** @And the given failure is kept beside the detail */
        self::assertSame($failure, $health->failure());
    }

    public function testFailedWithDetailWhenBothGivenThenStatusIsDownWithTheGivenDetail(): void
    {
        /** @Given the failure of a dependency that refuses connections */
        $failure = new RuntimeException(message: 'connection refused by 10.0.0.7');

        /** @When building a health from the failure and a detail safe to expose */
        $health = Health::failedWithDetail(detail: 'The cache is read-only.', failure: $failure);

        /** @Then the outcome reports down */
        self::assertTrue($health->isDown());

        /** @And the detail is the given one */
        self::assertSame('The cache is read-only.', $health->detail);

        /** @And the given failure is kept beside the detail */
        self::assertSame($failure, $health->failure());

        /** @And the JSON form carries nothing from the failure */
        self::assertStringNotContainsString('10.0.0.7', (string) json_encode($health));
    }
}
