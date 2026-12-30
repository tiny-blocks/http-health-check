<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use ArrayIterator;
use Generator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\HttpHealthCheck\ClosureHealthCheck;
use TinyBlocks\HttpHealthCheck\Dependency;
use TinyBlocks\HttpHealthCheck\DependencyHealth;
use TinyBlocks\HttpHealthCheck\DependencyHealths;
use TinyBlocks\HttpHealthCheck\Health;
use TinyBlocks\HttpHealthCheck\HealthReport;
use TinyBlocks\HttpHealthCheck\Readiness;

final class HealthReportTest extends TestCase
{
    public function testToArrayThenReturnsStatusAndPerCheckResults(): void
    {
        /** @Given a healthy critical dependency result */
        $first = new DependencyHealth(
            name: 'primary',
            health: Health::up(),
            critical: true,
            component: 'database',
            durationInMilliseconds: 5.0
        );

        /** @And a failing optional dependency result */
        $second = new DependencyHealth(
            name: null,
            health: Health::down(detail: 'unreachable'),
            critical: false,
            component: 'cache',
            durationInMilliseconds: 2.5
        );

        /** @And a report built from both results */
        $report = HealthReport::from(dependencies: DependencyHealths::createFrom(elements: [$first, $second]));

        /** @When converting the report to an array */
        $result = $report->toArray();

        /** @Then it exposes the per-check results and the overall status */
        self::assertSame([
            'checks' => [
                [
                    'name'                     => 'primary',
                    'status'                   => 'UP',
                    'critical'                 => true,
                    'component'                => 'database',
                    'duration_in_milliseconds' => 5.0
                ],
                [
                    'detail'                   => 'unreachable',
                    'status'                   => 'DOWN',
                    'critical'                 => false,
                    'component'                => 'cache',
                    'duration_in_milliseconds' => 2.5
                ]
            ],
            'status' => 'DEGRADED'
        ], $result);
    }

    public function testToArrayWhenResultsHaveKeysThenChecksIsAList(): void
    {
        /** @Given a healthy critical dependency result */
        $first = new DependencyHealth(
            name: null,
            health: Health::up(),
            critical: true,
            component: 'database',
            durationInMilliseconds: 5.0
        );

        /** @And a healthy optional dependency result */
        $second = new DependencyHealth(
            name: null,
            health: Health::up(),
            critical: false,
            component: 'cache',
            durationInMilliseconds: 2.5
        );

        /** @And a report built from both results, each with a key */
        $report = HealthReport::from(
            dependencies: DependencyHealths::createFrom(elements: ['primary' => $first, 'sessions' => $second])
        );

        /** @When converting the report to an array */
        $result = $report->toArray();

        /** @Then the keys are not in the per-check results */
        self::assertSame([
            'checks' => [
                [
                    'status'                   => 'UP',
                    'critical'                 => true,
                    'component'                => 'database',
                    'duration_in_milliseconds' => 5.0
                ],
                [
                    'status'                   => 'UP',
                    'critical'                 => false,
                    'component'                => 'cache',
                    'duration_in_milliseconds' => 2.5
                ]
            ],
            'status' => 'HEALTHY'
        ], $result);
    }

    public function testNotifyWhenDependencyFailedThenListenerReceivesIt(): void
    {
        /** @Given the failure of an unreachable dependency */
        $failure = new RuntimeException(message: 'connection refused by 10.0.0.7');

        /** @And a dependency down because of it */
        $failed = new DependencyHealth(
            name: 'primary',
            health: Health::failed(failure: $failure),
            critical: true,
            component: 'database',
            durationInMilliseconds: 5.0
        );

        /** @And a dependency down without an exception */
        $unavailable = new DependencyHealth(
            name: null,
            health: Health::down(),
            critical: false,
            component: 'cache',
            durationInMilliseconds: 2.5
        );

        /** @And a listener for the operators */
        $listener = FailureListenerSpy::create();

        /** @When notifying the listener of the report built from both dependencies */
        HealthReport::from(dependencies: DependencyHealths::createFrom(elements: [$failed, $unavailable]))
            ->notify(listener: $listener);

        /** @Then the listener is notified once */
        self::assertCount(1, $listener->failures());

        /** @And it receives the original failure */
        self::assertSame($failure, $listener->failures()->first());

        /** @And it receives the dependency that failed with it */
        self::assertSame($failed, $listener->dependencies()->first());
    }

    public function testToArrayWhenTwoResultsShareAKeyThenBothAreReported(): void
    {
        /** @Given a failing critical dependency result */
        $critical = new DependencyHealth(
            name: null,
            health: Health::down(),
            critical: true,
            component: 'database',
            durationInMilliseconds: 5.0
        );

        /** @And a healthy optional dependency result */
        $optional = new DependencyHealth(
            name: null,
            health: Health::up(),
            critical: false,
            component: 'cache',
            durationInMilliseconds: 2.5
        );

        /** @And a report built from both results under the same key */
        $report = HealthReport::from(
            dependencies: DependencyHealths::createLazyFromClosure(factory: static function () use (
                $critical,
                $optional
            ): Generator {
                yield 'primary' => $critical;
                yield 'primary' => $optional;
            })
        );

        /** @When converting the report to an array */
        $result = $report->toArray();

        /** @Then both results are there, and the critical failure counts */
        self::assertSame([
            'checks' => [
                [
                    'status'                   => 'DOWN',
                    'critical'                 => true,
                    'component'                => 'database',
                    'duration_in_milliseconds' => 5.0
                ],
                [
                    'status'                   => 'UP',
                    'critical'                 => false,
                    'component'                => 'cache',
                    'duration_in_milliseconds' => 2.5
                ]
            ],
            'status' => 'UNAVAILABLE'
        ], $result);
    }

    public function testSerializeWhenResultsAreLazyThenTheCopyReportsTheSame(): void
    {
        /** @Given a clock reporting a fixed elapsed time */
        $clock = MonotonicClockFake::withElapsedInNanoseconds(nanoseconds: 5_000_000);

        /** @And a failing critical dependency */
        $dependency = Dependency::critical(
            check: ClosureHealthCheck::from(probe: static fn(): Health => Health::down(), component: 'database')
        );

        /** @And a report built from results that are measured when they are read */
        $report = HealthReport::from(dependencies: DependencyHealths::createLazyFromClosure(
            factory: static fn(): array => [$dependency->measure(clock: $clock)]
        ));

        /** @When serializing and restoring the report, as a cache does */
        $restored = unserialize(serialize($report));

        /** @Then the copy reports the same */
        self::assertEquals($report, $restored);
    }

    public function testReadinessWhenCriticalIsDownThenDelegatesToUnavailable(): void
    {
        /** @Given a failing critical dependency result */
        $critical = new DependencyHealth(
            name: null,
            health: Health::down(),
            critical: true,
            component: 'database',
            durationInMilliseconds: 0.0
        );

        /** @And a report built from it */
        $report = HealthReport::from(dependencies: DependencyHealths::createFrom(elements: [$critical]));

        /** @When asking for the overall readiness */
        $readiness = $report->readiness();

        /** @Then the readiness is unavailable */
        self::assertSame(Readiness::UNAVAILABLE, $readiness);
    }

    public function testToArrayWhenResultsAreLazyThenTheReportAgreesWithItself(): void
    {
        /** @Given a clock reporting a fixed elapsed time */
        $clock = MonotonicClockFake::withElapsedInNanoseconds(nanoseconds: 5_000_000);

        /** @And the outcomes of a dependency that recovers after its first probe */
        $outcomes = new ArrayIterator([Health::down(), Health::up(), Health::up(), Health::up()]);

        /** @And a critical dependency that reports the next outcome on each probe */
        $dependency = Dependency::critical(check: ClosureHealthCheck::from(
            probe: static function () use ($outcomes): Health {
                $health = $outcomes->current();
                $outcomes->next();

                return $health;
            },
            component: 'database'
        ));

        /** @And a report built from results that are measured when they are read */
        $report = HealthReport::from(dependencies: DependencyHealths::createLazyFromClosure(
            factory: static fn(): array => [$dependency->measure(clock: $clock)]
        ));

        /** @When converting the report to an array */
        $result = $report->toArray();

        /** @Then the result and the overall status come from the same probe */
        self::assertSame([
            'checks' => [
                [
                    'status'                   => 'DOWN',
                    'critical'                 => true,
                    'component'                => 'database',
                    'duration_in_milliseconds' => 5.0
                ]
            ],
            'status' => 'UNAVAILABLE'
        ], $result);

        /** @And the dependency was probed once */
        self::assertSame(1, $outcomes->key());
    }

    public function testNotifyWhenListenerNamesItsParametersDifferentlyThenReceivesTheFailure(): void
    {
        /** @Given a dependency down because of an exception */
        $dependency = new DependencyHealth(
            name: null,
            health: Health::failed(failure: new RuntimeException(message: 'connection refused by 10.0.0.7')),
            critical: true,
            component: 'database',
            durationInMilliseconds: 5.0
        );

        /** @And a listener that does not use the parameter names of the interface */
        $listener = new FailureCounter();

        /** @When notifying the listener of the report */
        HealthReport::from(dependencies: DependencyHealths::createFrom(elements: [$dependency]))
            ->notify(listener: $listener);

        /** @Then the listener receives the failure */
        self::assertSame(1, $listener->failures());
    }
}
