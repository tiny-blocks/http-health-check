<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\Ssm\Exception\SsmException;
use Aws\Ssm\SsmClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TinyBlocks\HttpHealthCheck\Exceptions\TimeoutOutOfRange;
use TinyBlocks\HttpHealthCheck\SsmHealthCheck;

final class SsmHealthCheckTest extends TestCase
{
    private MockHandler $handler;
    private SsmClient $client;

    protected function setUp(): void
    {
        $this->handler = new MockHandler();
        $this->client = new SsmClient([
            'region'      => 'us-east-1',
            'version'     => 'latest',
            'retries'     => 0,
            'handler'     => $this->handler,
            'credentials' => ['key' => 'key', 'secret' => 'secret']
        ]);
    }

    public function testFromThenNameIsNull(): void
    {
        /** @When building the check from the client */
        $name = SsmHealthCheck::from(client: $this->client)->name();

        /** @Then the name is null */
        self::assertNull($name);
    }

    public function testFromThenComponentIsSsm(): void
    {
        /** @When building the check from the client */
        $component = SsmHealthCheck::from(client: $this->client)->component();

        /** @Then the component is ssm */
        self::assertSame('ssm', $component);
    }

    public function testWithNameThenReflectsGivenName(): void
    {
        /** @When setting a discriminator name */
        $name = SsmHealthCheck::from(client: $this->client)->withName('primary')->name();

        /** @Then the name reflects the given value */
        self::assertSame('primary', $name);
    }

    public function testCheckWhenDescribeSucceedsThenHealthIsUp(): void
    {
        /** @Given the SSM client returns a successful describe result */
        $this->handler->append(new Result());

        /** @When checking the SSM dependency */
        $health = SsmHealthCheck::from(client: $this->client)->check();

        /** @Then the health is up */
        self::assertTrue($health->isUp());
    }

    #[DataProvider('acceptedTimeoutsDataProvider')]
    public function testCheckWhenThereIsATimeoutThenItLimitsTheCall(float $seconds): void
    {
        /** @Given the SSM client returns a successful describe result */
        $this->handler->append(new Result());

        /** @And a check with a timeout and then a name */
        $check = SsmHealthCheck::from(client: $this->client)
            ->withTimeout(seconds: $seconds)
            ->withName(name: 'primary');

        /** @When checking the SSM dependency */
        $check->check();

        /** @Then the call is limited */
        self::assertSame(
            ['timeout' => $seconds, 'connect_timeout' => $seconds],
            $this->handler->getLastCommand()['@http']
        );

        /** @And it is never repeated */
        self::assertSame(0, $this->handler->getLastCommand()['@retries']);
    }

    #[DataProvider('refusedTimeoutsDataProvider')]
    public function testWithTimeoutWhenItLimitsNothingThenIsRefused(float $seconds): void
    {
        /** @Given a check over the SSM client */
        $check = SsmHealthCheck::from(client: $this->client);

        /** @Then the timeout is refused */
        $this->expectException(TimeoutOutOfRange::class);
        $this->expectExceptionMessage('A timeout must be a finite number of seconds of at least 0.001, got');

        /** @When giving a timeout that would limit nothing */
        $check->withTimeout(seconds: $seconds);
    }

    public function testWithTimeoutWhenSetThenTheOtherAttributesAreKept(): void
    {
        /** @Given the SSM client returns a successful describe result */
        $this->handler->append(new Result());

        /** @And a check named before and after the timeout is set */
        $check = SsmHealthCheck::from(client: $this->client)
            ->withName(name: 'primary')
            ->withTimeout(seconds: 0.3);

        /** @When checking the SSM dependency */
        $health = $check->check();

        /** @Then the health is up */
        self::assertTrue($health->isUp());

        /** @And the name is kept */
        self::assertSame('primary', $check->name());
    }

    public function testCheckWhenThereIsNoTimeoutThenTheClientLimitsTheCall(): void
    {
        /** @Given the SSM client returns a successful describe result */
        $this->handler->append(new Result());

        /** @When checking the SSM dependency */
        SsmHealthCheck::from(client: $this->client)->check();

        /** @Then the call has no limit of its own */
        self::assertSame([], $this->handler->getLastCommand()['@http']);

        /** @And the client decides whether to repeat it */
        self::assertNull($this->handler->getLastCommand()['@retries']);
    }

    public function testCheckWhenDescribeSucceedsThenProbesWithBoundedRequest(): void
    {
        /** @Given the SSM client returns a successful describe result */
        $this->handler->append(new Result());

        /** @When checking the SSM dependency */
        SsmHealthCheck::from(client: $this->client)->check();

        /** @Then the probe requests a single parameter */
        self::assertSame(1, $this->handler->getLastCommand()['MaxResults']);
    }

    public function testCheckWhenDescribeFailsThenHealthIsDownWithNeutralDetail(): void
    {
        /** @Given the SSM client rejects the describe call */
        $this->handler->append(static function (CommandInterface $command): AwsException {
            return new AwsException(message: 'user arn:aws:iam::123456789012:root is denied', command: $command);
        });

        /** @When checking the SSM dependency */
        $health = SsmHealthCheck::from(client: $this->client)->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the detail is neutral */
        self::assertSame('The dependency did not answer its health probe.', $health->detail);

        /** @And the original failure is kept beside the detail */
        self::assertInstanceOf(AwsException::class, $health->failure());
    }

    #[DataProvider('throttlingCodesDataProvider')]
    public function testCheckWhenSsmAnswersThatTheCallIsThrottledThenHealthIsUp(string $code): void
    {
        /** @Given SSM answers only that the describe call was throttled */
        $this->handler->append(static function (CommandInterface $command) use ($code): SsmException {
            return new SsmException(message: 'Rate exceeded', command: $command, context: ['code' => $code]);
        });

        /** @When checking the SSM dependency */
        $health = SsmHealthCheck::from(client: $this->client)->check();

        /** @Then the health is up, because the service answered */
        self::assertTrue($health->isUp());
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('failuresDataProvider')]
    public function testCheckWhenTheFailureIsNotAThrottledAnswerThenHealthIsDown(array $context): void
    {
        /** @Given the describe call fails for a reason other than throttling */
        $this->handler->append(static function (CommandInterface $command) use ($context): SsmException {
            return new SsmException(message: 'The call failed', command: $command, context: $context);
        });

        /** @When checking the SSM dependency */
        $health = SsmHealthCheck::from(client: $this->client)->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the failure is kept */
        self::assertInstanceOf(SsmException::class, $health->failure());
    }

    public function testCheckWhenAnotherServiceThrottlesTheCredentialsThenHealthIsDown(): void
    {
        /** @Given the service of the credentials throttles its own call, so SSM is never reached */
        $this->handler->append(static function (CommandInterface $command): AwsException {
            return new AwsException(message: 'Rate exceeded', command: $command, context: ['code' => 'Throttling']);
        });

        /** @When checking the SSM dependency */
        $health = SsmHealthCheck::from(client: $this->client)->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function failuresDataProvider(): array
    {
        return [
            'Access denied'       => ['context' => ['code' => 'AccessDeniedException']],
            'Server error'        => ['context' => ['code' => 'InternalServerError']],
            'Request timed out'   => ['context' => ['code' => 'RequestTimeout']],
            'No answer to a call' => ['context' => ['connection_error' => true]]
        ];
    }

    /**
     * @return array<string, array<string, float>>
     */
    public static function refusedTimeoutsDataProvider(): array
    {
        return [
            'Zero'                       => ['seconds' => 0.0],
            'Negative'                   => ['seconds' => -1.0],
            'Infinite'                   => ['seconds' => INF],
            'Not a number'               => ['seconds' => NAN],
            'Shorter than a millisecond' => ['seconds' => 0.0009]
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function throttlingCodesDataProvider(): array
    {
        return [
            'SlowDown'                               => ['code' => 'SlowDown'],
            'Throttling'                             => ['code' => 'Throttling'],
            'RequestThrottled'                       => ['code' => 'RequestThrottled'],
            'ThrottledException'                     => ['code' => 'ThrottledException'],
            'ThrottlingException'                    => ['code' => 'ThrottlingException'],
            'RequestLimitExceeded'                   => ['code' => 'RequestLimitExceeded'],
            'EC2ThrottledException'                  => ['code' => 'EC2ThrottledException'],
            'BandwidthLimitExceeded'                 => ['code' => 'BandwidthLimitExceeded'],
            'LimitExceededException'                 => ['code' => 'LimitExceededException'],
            'PriorRequestNotComplete'                => ['code' => 'PriorRequestNotComplete'],
            'TooManyRequestsException'               => ['code' => 'TooManyRequestsException'],
            'RequestThrottledException'              => ['code' => 'RequestThrottledException'],
            'TransactionInProgressException'         => ['code' => 'TransactionInProgressException'],
            'ProvisionedThroughputExceededException' => ['code' => 'ProvisionedThroughputExceededException']
        ];
    }

    /**
     * @return array<string, array<string, float>>
     */
    public static function acceptedTimeoutsDataProvider(): array
    {
        return [
            'One second'             => ['seconds' => 1.0],
            'One millisecond'        => ['seconds' => 0.001],
            'A fraction of a second' => ['seconds' => 0.3]
        ];
    }
}
