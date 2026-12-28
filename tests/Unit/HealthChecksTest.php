<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Generator;
use PHPUnit\Framework\TestCase;
use TinyBlocks\Http\Client\Transports\InMemoryTransport;
use TinyBlocks\Http\Http;
use TinyBlocks\HttpHealthCheck\Dependency;
use TinyBlocks\HttpHealthCheck\Health;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\HttpHealthCheck;
use TinyBlocks\HttpHealthCheck\Readiness;

final class HealthChecksTest extends TestCase
{
    public function testReportWhenNoChecksThenReadinessIsHealthy(): void
    {
        /** @Given an empty set of health checks */
        $checks = HealthChecks::createFromEmpty();

        /** @When reporting the aggregate health */
        $readiness = $checks->report()->readiness();

        /** @Then the readiness is healthy */
        self::assertSame(Readiness::HEALTHY, $readiness);
    }

    public function testToJsonWhenClientHoldsCredentialsThenOmitsThem(): void
    {
        /** @Given an upstream service reached with credentials */
        $http = Http::with(
            baseUrl: 'https://root:secret@payment.example.com',
            transport: InMemoryTransport::with(responses: [])
        );

        /** @And a set registering a check over it */
        $checks = HealthChecks::createFromEmpty()
            ->withCritical(check: HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment'));

        /** @When serializing the set */
        $json = $checks->toJson();

        /** @Then only the criticality describes the check */
        self::assertSame('[true]', $json);
    }

    public function testWithCriticalWhenRegisteringThenNewSetHasOneCheck(): void
    {
        /** @Given an empty set of health checks */
        $checks = HealthChecks::createFromEmpty();

        /** @When registering a critical check */
        $updated = $checks->withCritical(check: HealthCheckFake::withHealth(health: Health::up()));

        /** @Then the new set has one registration */
        self::assertCount(1, $updated);
    }

    public function testWithOptionalWhenRegisteringThenNewSetHasOneCheck(): void
    {
        /** @Given an empty set of health checks */
        $checks = HealthChecks::createFromEmpty();

        /** @When registering an optional check */
        $updated = $checks->withOptional(check: HealthCheckFake::withHealth(health: Health::up()));

        /** @Then the new set has one registration */
        self::assertCount(1, $updated);
    }

    public function testWithCriticalWhenRegisteringThenReceiverStaysEmpty(): void
    {
        /** @Given an empty set of health checks */
        $checks = HealthChecks::createFromEmpty();

        /** @When registering a critical check */
        $checks->withCritical(check: HealthCheckFake::withHealth(health: Health::up()));

        /** @Then the original set remains empty */
        self::assertTrue($checks->isEmpty());
    }

    public function testWithOptionalWhenRegisteringThenReceiverStaysEmpty(): void
    {
        /** @Given an empty set of health checks */
        $checks = HealthChecks::createFromEmpty();

        /** @When registering an optional check */
        $checks->withOptional(check: HealthCheckFake::withHealth(health: Health::up()));

        /** @Then the original set remains empty */
        self::assertTrue($checks->isEmpty());
    }

    public function testReportWhenOptionalCheckIsDownThenReadinessIsDegraded(): void
    {
        /** @Given a set registering a failing optional check */
        $checks = HealthChecks::createFromEmpty()
            ->withOptional(check: HealthCheckFake::withHealth(health: Health::down()));

        /** @When reporting the aggregate health */
        $readiness = $checks->report()->readiness();

        /** @Then the readiness is degraded */
        self::assertSame(Readiness::DEGRADED, $readiness);
    }

    public function testReportWhenTwoChecksShareAKeyThenReadinessIsUnavailable(): void
    {
        /** @Given a failing critical dependency */
        $critical = Dependency::critical(check: HealthCheckFake::withHealth(health: Health::down()));

        /** @And a healthy optional dependency */
        $optional = Dependency::optional(check: HealthCheckFake::withHealth(health: Health::up()));

        /** @And a set that registers both under the same key */
        $checks = HealthChecks::createLazyFromClosure(
            factory: static function () use ($critical, $optional): Generator {
                yield from [$critical];
                yield from [$optional];
            }
        );

        /** @When reporting the aggregate health */
        $readiness = $checks->report()->readiness();

        /** @Then the critical failure counts */
        self::assertSame(Readiness::UNAVAILABLE, $readiness);
    }

    public function testReportWhenCriticalCheckIsDownThenReadinessIsUnavailable(): void
    {
        /** @Given a set registering a failing critical check */
        $checks = HealthChecks::createFromEmpty()
            ->withCritical(check: HealthCheckFake::withHealth(health: Health::down()));

        /** @When reporting the aggregate health */
        $readiness = $checks->report()->readiness();

        /** @Then the readiness is unavailable */
        self::assertSame(Readiness::UNAVAILABLE, $readiness);
    }
}
