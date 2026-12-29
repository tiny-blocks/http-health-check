<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TinyBlocks\Http\Client\Transports\InMemoryTransport;
use TinyBlocks\Http\Http;
use TinyBlocks\HttpHealthCheck\Dependency;
use TinyBlocks\HttpHealthCheck\Exceptions\DependencyIsInvalid;
use TinyBlocks\HttpHealthCheck\Health;
use TinyBlocks\HttpHealthCheck\HealthCheck;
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

    #[DataProvider('invalidElementsDataProvider')]
    public function testAddWhenElementIsNotADependencyThenIsRefused(mixed $element, string $type): void
    {
        /** @Given elements whose last one is not a dependency */
        $elements = HealthChecks::createFromEmpty()
            ->withCritical(check: HealthCheckFake::withHealth(health: Health::up()))
            ->withOptional(check: HealthCheckFake::withHealth(health: Health::up()))
            ->map(static fn(Dependency $dependency, int $key): mixed => $key === 0 ? $dependency : $element);

        /** @Then the element is refused with the way to register a check */
        $this->expectException(DependencyIsInvalid::class);
        $this->expectExceptionMessage(
            sprintf('Expected a Dependency, got %s. Register a check with withCritical or withOptional.', $type)
        );

        /** @When adding them to a set */
        HealthChecks::createFromEmpty()->add(...$elements->elements());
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

    #[DataProvider('invalidElementsDataProvider')]
    public function testCreateFromWhenElementIsNotADependencyThenIsRefused(mixed $element, string $type): void
    {
        /** @Given elements whose last one is not a dependency */
        $elements = HealthChecks::createFromEmpty()
            ->withCritical(check: HealthCheckFake::withHealth(health: Health::up()))
            ->withOptional(check: HealthCheckFake::withHealth(health: Health::up()))
            ->map(static fn(Dependency $dependency, int $key): mixed => $key === 0 ? $dependency : $element);

        /** @Then the element is refused with its type */
        $this->expectException(DependencyIsInvalid::class);
        $this->expectExceptionMessage(sprintf('Expected a Dependency, got %s.', $type));

        /** @When creating a set from them */
        HealthChecks::createFrom(elements: $elements);
    }

    public function testMergeWhenElementIsNotADependencyThenReportRefusesIt(): void
    {
        /** @Given a set whose element lost its criticality */
        $elements = HealthChecks::createFromEmpty()
            ->withCritical(check: HealthCheckFake::withHealth(health: Health::up()))
            ->map(static fn(): HealthCheck => HealthCheckFake::withHealth(health: Health::up()));

        /** @And a set that merges it */
        $checks = HealthChecks::createFromEmpty()->merge(other: $elements);

        /** @Then the element is refused */
        $this->expectException(DependencyIsInvalid::class);

        /** @When reporting the aggregate health */
        $checks->report();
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

    public function testCreateFromClosureWhenElementIsNotADependencyThenIsRefused(): void
    {
        /** @Given a set whose element lost its criticality */
        $elements = HealthChecks::createFromEmpty()
            ->withCritical(check: HealthCheckFake::withHealth(health: Health::up()))
            ->map(static fn(): HealthCheck => HealthCheckFake::withHealth(health: Health::up()));

        /** @Then the element is refused */
        $this->expectException(DependencyIsInvalid::class);

        /** @When creating a set from a closure that returns it */
        HealthChecks::createFromClosure(factory: static fn(): HealthChecks => $elements);
    }

    public function testCreateFromWhenElementsComeFromAGeneratorThenEveryCheckIsKept(): void
    {
        /** @Given a generator, which can be read only once, that registers two checks */
        $elements = (static function (): Generator {
            yield 'primary' => Dependency::critical(check: HealthCheckFake::withHealth(health: Health::up()));
            yield 'replica' => Dependency::optional(check: HealthCheckFake::withHealth(health: Health::up()));
        })();

        /** @When creating a set from the generator */
        $checks = HealthChecks::createFrom(elements: $elements);

        /** @Then every check is registered under its key */
        self::assertSame(['primary' => true, 'replica' => false], $checks->toArray());
    }

    public function testCreateLazyFromWhenElementIsNotADependencyThenReportRefusesIt(): void
    {
        /** @Given a set whose element lost its criticality */
        $elements = HealthChecks::createFromEmpty()
            ->withCritical(check: HealthCheckFake::withHealth(health: Health::up()))
            ->map(static fn(): HealthCheck => HealthCheckFake::withHealth(health: Health::up()));

        /** @And a lazy set over it, which is not read before the report */
        $checks = HealthChecks::createLazyFrom(elements: $elements);

        /** @Then the element is refused */
        $this->expectException(DependencyIsInvalid::class);

        /** @When reporting the aggregate health */
        $checks->report();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function invalidElementsDataProvider(): array
    {
        return [
            'Null'                          => ['element' => null, 'type' => 'null'],
            'Text'                          => ['element' => 'database', 'type' => 'string'],
            'Check without its criticality' => [
                'element' => HealthCheckFake::withHealth(health: Health::up()),
                'type'    => HealthCheckFake::class
            ]
        ];
    }
}
