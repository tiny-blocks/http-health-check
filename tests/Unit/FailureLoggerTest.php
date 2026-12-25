<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\HttpHealthCheck\DependencyHealth;
use TinyBlocks\HttpHealthCheck\FailureLogger;
use TinyBlocks\HttpHealthCheck\Health;

final class FailureLoggerTest extends TestCase
{
    public function testDependencyFailedWhenOptionalWithoutNameThenLogsWarning(): void
    {
        /** @Given the failure of an unreachable dependency */
        $failure = new RuntimeException(message: 'connection refused by 10.0.0.7');

        /** @And an optional dependency without a name, down because of it */
        $dependency = new DependencyHealth(
            name: null,
            health: Health::failed(failure: $failure),
            critical: false,
            component: 'cache',
            durationInMilliseconds: 2.5
        );

        /** @And a logger read by the operators */
        $logger = LoggerSpy::create();

        /** @When the failure is delivered */
        FailureLogger::from(logger: $logger)->dependencyFailed(failure: $failure, dependency: $dependency);

        /** @Then a single entry is written */
        self::assertCount(1, $logger->entries());

        /** @And it is a warning that identifies the dependency by its component only */
        self::assertSame([
            'level'   => 'warning',
            'message' => 'Health check failed.',
            'context' => [
                'component'       => 'cache',
                'failure_class'   => 'RuntimeException',
                'failure_message' => 'connection refused by 10.0.0.7',
                'exception'       => $failure
            ]
        ], $logger->entries()->first());
    }

    public function testDependencyFailedWhenCriticalWithNameThenLogsErrorWithTheName(): void
    {
        /** @Given the failure of an unreachable dependency */
        $failure = new RuntimeException(message: 'connection refused by 10.0.0.7');

        /** @And a named critical dependency, down because of it */
        $dependency = new DependencyHealth(
            name: 'primary',
            health: Health::failed(failure: $failure),
            critical: true,
            component: 'database',
            durationInMilliseconds: 5.0
        );

        /** @And a logger read by the operators */
        $logger = LoggerSpy::create();

        /** @When the failure is delivered */
        FailureLogger::from(logger: $logger)->dependencyFailed(failure: $failure, dependency: $dependency);

        /** @Then a single entry is written */
        self::assertCount(1, $logger->entries());

        /** @And it is an error that identifies the dependency by its name and component */
        self::assertSame([
            'level'   => 'error',
            'message' => 'Health check failed.',
            'context' => [
                'name'            => 'primary',
                'component'       => 'database',
                'failure_class'   => 'RuntimeException',
                'failure_message' => 'connection refused by 10.0.0.7',
                'exception'       => $failure
            ]
        ], $logger->entries()->first());
    }
}
