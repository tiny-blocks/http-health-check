<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use ArrayObject;
use DomainException;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use TinyBlocks\Http\Client\Response;
use TinyBlocks\Http\Client\Transports\InMemoryTransport;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\Http;
use TinyBlocks\HttpHealthCheck\ClosureHealthCheck;
use TinyBlocks\HttpHealthCheck\DrainMarker;
use TinyBlocks\HttpHealthCheck\FailureLogger;
use TinyBlocks\HttpHealthCheck\Health;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\HttpHealthCheck;
use TinyBlocks\HttpHealthCheck\ReadinessHandler;
use TinyBlocks\HttpHealthCheck\RedactedHealthCheck;

final class ReadinessHandlerTest extends TestCase
{
    private string $errorLog = '';

    private string $markerFile = '';

    protected function setUp(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'errors');
        ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_restore('error_log');
        unlink($this->errorLog);

        if ($this->markerFile !== '' && file_exists($this->markerFile)) {
            unlink($this->markerFile);
        }
    }

    public function testHandleWhenHealthyThenRespondsOk(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(method: 'GET', uri: '/health/ready');

        /** @And a readiness handler with a healthy critical check */
        $handler = ReadinessHandler::from(
            checks: HealthChecks::createFromEmpty()
                ->withCritical(check: HealthCheckFake::withHealth(health: Health::up()))
        );

        /** @When handling the request */
        $response = $handler->handle($request);

        /** @Then the response status code is 200 */
        self::assertSame(200, $response->getStatusCode());

        /** @And the body reports a healthy readiness */
        self::assertStringContainsString('"status":"HEALTHY"', (string) $response->getBody());
    }

    public function testHandleWhenDegradedThenRespondsOk(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(method: 'GET', uri: '/health/ready');

        /** @And a readiness handler with a healthy critical check and a failing optional check */
        $handler = ReadinessHandler::from(
            checks: HealthChecks::createFromEmpty()
                ->withCritical(check: HealthCheckFake::withHealth(health: Health::up()))
                ->withOptional(check: HealthCheckFake::withHealth(health: Health::down()))
        );

        /** @When handling the request */
        $response = $handler->handle($request);

        /** @Then the response status code is 200 */
        self::assertSame(200, $response->getStatusCode());

        /** @And the body reports a degraded readiness */
        self::assertStringContainsString('"status":"DEGRADED"', (string) $response->getBody());
    }

    public function testHandleWhenDrainingThenResponseIsNeverStored(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @And an existing drain marker file */
        $this->markerFile = (string) tempnam(sys_get_temp_dir(), 'drain');

        /** @And a draining readiness handler */
        $handler = ReadinessHandler::from(
            checks: HealthChecks::createFromEmpty(),
            drainMarker: DrainMarker::from(path: $this->markerFile)
        );

        /** @When handling the request */
        $response = $handler->handle($request);

        /** @Then no cache may keep the answer */
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    #[DataProvider('healthChecksDataProvider')]
    public function testHandleWhenChecksRunThenResponseIsNeverStored(HealthChecks $checks): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @When handling the request */
        $response = ReadinessHandler::from(checks: $checks)->handle($request);

        /** @Then no cache may keep the answer */
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testHandleWhenListenerThrowsThenResponseIsUnchanged(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @And an optional check that throws */
        $checks = HealthChecks::createFromEmpty()->withOptional(
            check: HealthCheckFake::withFailure(failure: new RuntimeException(message: 'refused by 10.0.0.7'))
        );

        /** @And a listener that throws as well */
        $listener = FailureListenerFake::withFailure(failure: new RuntimeException(message: 'log disk is full'));

        /** @When handling the request */
        $response = ReadinessHandler::from(checks: $checks)
            ->withFailureListener(listener: $listener)
            ->handle($request);

        /** @Then the response status code is 200 */
        self::assertSame(200, $response->getStatusCode());

        /** @And the body still reports a degraded status */
        self::assertStringContainsString('"status":"DEGRADED"', (string) $response->getBody());

        /** @And the error log receives what the listener threw */
        self::assertStringContainsString(
            'The failure listener threw RuntimeException: log disk is full',
            (string) file_get_contents($this->errorLog)
        );
    }

    public function testHandleWhenCheckThrowsThenListenerReceivesTheFailure(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @And the failure of an unreachable dependency */
        $failure = new RuntimeException(message: 'connection refused by 10.0.0.7');

        /** @And a listener for the operators */
        $listener = FailureListenerSpy::create();

        /** @And a readiness handler with a critical check that throws */
        $handler = ReadinessHandler::from(
            checks: HealthChecks::createFromEmpty()
                ->withCritical(check: HealthCheckFake::withFailure(failure: $failure, component: 'database'))
        )->withFailureListener(listener: $listener);

        /** @When handling the request */
        $response = $handler->handle($request);

        /** @Then the response status code is 503 */
        self::assertSame(503, $response->getStatusCode());

        /** @And the listener receives the original failure */
        self::assertSame($failure, $listener->failures()->first());
    }

    public function testHandleWhenUnavailableThenRespondsServiceUnavailable(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(method: 'GET', uri: '/health/ready');

        /** @And a readiness handler with a failing critical check */
        $handler = ReadinessHandler::from(
            checks: HealthChecks::createFromEmpty()
                ->withCritical(check: HealthCheckFake::withHealth(health: Health::down()))
        );

        /** @When handling the request */
        $response = $handler->handle($request);

        /** @Then the response status code is 503 */
        self::assertSame(503, $response->getStatusCode());

        /** @And the body reports an unavailable readiness */
        self::assertStringContainsString('"status":"UNAVAILABLE"', (string) $response->getBody());
    }

    public function testHandleWhenCheckThrowsThenBodyCarriesTheNeutralDetail(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @And a readiness handler with a critical check that throws */
        $handler = ReadinessHandler::from(
            checks: HealthChecks::createFromEmpty()->withCritical(
                check: HealthCheckFake::withFailure(failure: new RuntimeException(message: 'refused by 10.0.0.7'))
            )
        );

        /** @When handling the request */
        $response = $handler->handle($request);

        /** @Then the body carries the neutral detail */
        self::assertStringContainsString(
            '"detail":"The dependency did not answer its health probe."',
            (string) $response->getBody()
        );

        /** @And the body does not carry the exception message */
        self::assertStringNotContainsString('refused by 10.0.0.7', (string) $response->getBody());
    }

    #[DataProvider('invalidBytesDataProvider')]
    public function testHandleWhenCheckCarriesAnInvalidByteThenBodyHasItReplaced(
        HealthChecks $checks,
        string $entry
    ): void {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @When handling the request */
        $response = ReadinessHandler::from(checks: $checks)->handle($request);

        /** @Then the body is written with the byte replaced */
        self::assertStringContainsString($entry, (string) $response->getBody());
    }

    public function testHandleWhenDrainMarkerPresentButNotDrainingThenRunsChecks(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(method: 'GET', uri: '/health/ready');

        /** @And a temporary drain marker file */
        $path = (string) tempnam(sys_get_temp_dir(), 'drain');

        /** @And the drain marker file is removed */
        unlink($path);

        /** @And a readiness handler with a healthy critical check and an absent drain marker */
        $handler = ReadinessHandler::from(
            checks: HealthChecks::createFromEmpty()
                ->withCritical(check: HealthCheckFake::withHealth(health: Health::up())),
            drainMarker: DrainMarker::from(path: $path)
        );

        /** @When handling the request */
        $response = $handler->handle($request);

        /** @Then the response status code is 200 */
        self::assertSame(200, $response->getStatusCode());

        /** @And the body reports a healthy readiness */
        self::assertStringContainsString('"status":"HEALTHY"', (string) $response->getBody());
    }

    #[DataProvider('listenerFailuresDataProvider')]
    public function testHandleWhenListenerThrowsThenErrorLogHasOneLineAboutTheDependency(
        Throwable $failure,
        string $thrown
    ): void {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @And a critical check that throws */
        $checks = HealthChecks::createFromEmpty()->withCritical(check: HealthCheckFake::withFailure(
            failure: new DomainException(message: 'refused by 10.0.0.7'),
            component: 'database'
        ));

        /** @And the entry that the operators expect */
        $template = "The failure listener threw %s [component: database, failure: DomainException]\n";

        /** @And a readiness handler with a listener that throws as well */
        $handler = ReadinessHandler::from(checks: $checks)
            ->withFailureListener(listener: FailureListenerFake::withFailure(failure: $failure));

        /** @When handling the request */
        $handler->handle($request);

        /** @Then the entry tells what the listener threw and which dependency failed */
        self::assertStringEndsWith(
            sprintf($template, $thrown),
            (string) file_get_contents($this->errorLog)
        );

        /** @And it does not carry the message of the dependency */
        self::assertStringNotContainsString('refused by 10.0.0.7', (string) file_get_contents($this->errorLog));
    }

    public function testHandleWhenDrainingWithFailureListenerThenRespondsServiceUnavailable(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @And an existing drain marker file */
        $this->markerFile = (string) tempnam(sys_get_temp_dir(), 'drain');

        /** @And a draining readiness handler with a failure listener */
        $handler = ReadinessHandler::from(
            checks: HealthChecks::createFromEmpty(),
            drainMarker: DrainMarker::from(path: $this->markerFile)
        )->withFailureListener(listener: FailureListenerSpy::create());

        /** @When handling the request */
        $response = $handler->handle($request);

        /** @Then the drain marker is still honored */
        self::assertSame(503, $response->getStatusCode());
    }

    public function testHandleWhenDrainingThenRespondsServiceUnavailableWithoutRunningChecks(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(method: 'GET', uri: '/health/ready');

        /** @And an existing drain marker file */
        $this->markerFile = (string) tempnam(sys_get_temp_dir(), 'drain');

        /** @And the probes that reach the dependency */
        $probes = new ArrayObject();

        /** @And a draining readiness handler with a critical check that registers each probe */
        $handler = ReadinessHandler::from(
            checks: HealthChecks::createFromEmpty()->withCritical(check: ClosureHealthCheck::from(
                probe: static function () use ($probes): Health {
                    $probes->append('probed');

                    return Health::up();
                },
                component: 'database'
            )),
            drainMarker: DrainMarker::from(path: $this->markerFile)
        );

        /** @When handling the request */
        $response = $handler->handle($request);

        /** @Then the response status code is 503 */
        self::assertSame(503, $response->getStatusCode());

        /** @And the body reports unavailable without any per-check results */
        self::assertJsonStringEqualsJsonString('{"status":"UNAVAILABLE"}', (string) $response->getBody());

        /** @And no probe reaches the dependency */
        self::assertCount(0, $probes);
    }

    public function testHandleWhenListenerNamesItsParametersDifferentlyThenReceivesTheFailure(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @And a critical check that throws */
        $checks = HealthChecks::createFromEmpty()->withCritical(
            check: HealthCheckFake::withFailure(failure: new RuntimeException(message: 'refused by 10.0.0.7'))
        );

        /** @And a listener that does not use the parameter names of the interface */
        $listener = new FailureCounter();

        /** @When handling the request */
        ReadinessHandler::from(checks: $checks)->withFailureListener(listener: $listener)->handle($request);

        /** @Then the listener receives the failure */
        self::assertSame(1, $listener->failures());
    }

    public function testHandleWhenRedactedUpstreamAnswersAnotherStatusThenLoggerReceivesWhatTheBodyHides(): void
    {
        /** @Given a server request to the readiness endpoint */
        $request = new ServerRequest(uri: '/health/ready', method: 'GET');

        /** @And an upstream service that answers another status */
        $http = Http::with(
            baseUrl: 'https://payment.example.com',
            transport: InMemoryTransport::with(responses: [Response::with(code: Code::SERVICE_UNAVAILABLE)])
        );

        /** @And a redacted optional check over the upstream */
        $checks = HealthChecks::createFromEmpty()->withOptional(check: RedactedHealthCheck::from(
            check: HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')
        ));

        /** @And a logger read by the operators */
        $logger = LoggerSpy::create();

        /** @When handling the request */
        $response = ReadinessHandler::from(checks: $checks)
            ->withFailureListener(listener: FailureLogger::from(logger: $logger))
            ->handle($request);

        /** @Then the body carries the neutral detail */
        self::assertStringContainsString(
            '"detail":"The dependency did not answer its health probe."',
            (string) $response->getBody()
        );

        /** @And the body does not carry the status */
        self::assertStringNotContainsString('503', (string) $response->getBody());

        /** @And the logger receives the status */
        self::assertStringContainsString(
            '"failure_message":"Health probe returned a non-success status: 503."',
            (string) json_encode($logger->entries()->first())
        );
    }

    /**
     * @return array<string, array<string, HealthChecks>>
     */
    public static function healthChecksDataProvider(): array
    {
        $checks = HealthChecks::createFromEmpty();

        return [
            'Healthy'     => [
                'checks' => $checks->withCritical(check: HealthCheckFake::withHealth(health: Health::up()))
            ],
            'Degraded'    => [
                'checks' => $checks->withOptional(check: HealthCheckFake::withHealth(health: Health::down()))
            ],
            'Unavailable' => [
                'checks' => $checks->withCritical(check: HealthCheckFake::withHealth(health: Health::down()))
            ]
        ];
    }

    /**
     * @return array<string, array<string, HealthChecks|string>>
     */
    public static function invalidBytesDataProvider(): array
    {
        $checks = HealthChecks::createFromEmpty();

        return [
            'Name'      => [
                'checks' => $checks->withCritical(
                    check: HealthCheckFake::withHealth(health: Health::up(), name: "s\xE3o")
                ),
                'entry'  => '"name":"s�o"'
            ],
            'Detail'    => [
                'checks' => $checks->withCritical(
                    check: HealthCheckFake::withHealth(health: Health::down(detail: "s\xE3o"))
                ),
                'entry'  => '"detail":"s�o"'
            ],
            'Component' => [
                'checks' => $checks->withCritical(
                    check: HealthCheckFake::withHealth(health: Health::up(), component: "s\xE3o")
                ),
                'entry'  => '"component":"s�o"'
            ]
        ];
    }

    /**
     * @return array<string, array<string, Throwable|string>>
     */
    public static function listenerFailuresDataProvider(): array
    {
        return [
            'Line break'      => [
                'failure' => new RuntimeException(message: "disk full\nThe failure listener threw nothing"),
                'thrown'  => 'RuntimeException: disk full\nThe failure listener threw nothing'
            ],
            'Accented text'   => [
                'failure' => new RuntimeException(message: 'disco cheio, não gravou'),
                'thrown'  => 'RuntimeException: disco cheio, não gravou'
            ],
            'Anonymous class' => [
                'failure' => new class (message: 'disk full') extends RuntimeException {
                },
                'thrown'  => 'RuntimeException@anonymous: disk full'
            ],
            'Escape sequence' => [
                'failure' => new RuntimeException(message: "\e[31mdisk full\x7F"),
                'thrown'  => 'RuntimeException: \033[31mdisk full\177'
            ]
        ];
    }
}
