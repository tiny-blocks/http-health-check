<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use GuzzleHttp\Psr7\Response as PsrResponse;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\Http\Client\Response;
use TinyBlocks\Http\Client\Transports\InMemoryTransport;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\Http;
use TinyBlocks\Http\Method;
use TinyBlocks\HttpHealthCheck\Exceptions\HealthProbeUnsuccessful;
use TinyBlocks\HttpHealthCheck\HttpHealthCheck;

final class HttpHealthCheckTest extends TestCase
{
    public function testFromThenNameIsNull(): void
    {
        /** @Given an upstream service */
        $http = Http::with(baseUrl: 'https://payment.example.com', transport: InMemoryTransport::with(responses: []));

        /** @When building the check from the upstream */
        $name = HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')->name();

        /** @Then the name is null */
        self::assertNull($name);
    }

    public function testFromThenComponentIsTheGivenOne(): void
    {
        /** @Given an upstream service */
        $http = Http::with(baseUrl: 'https://payment.example.com', transport: InMemoryTransport::with(responses: []));

        /** @When building the check from the upstream */
        $component = HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')->component();

        /** @Then the component is the given one */
        self::assertSame('payment', $component);
    }

    public function testWithNameThenKeepsEveryOtherSetting(): void
    {
        /** @Given a transport where the upstream answers */
        $transport = InMemoryTransport::with(responses: [Response::with(code: Code::OK)]);

        /** @And the upstream service reached through it */
        $http = Http::with(baseUrl: 'https://payment.example.com', transport: $transport);

        /** @And a check carrying a discriminator name */
        $check = HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')
            ->withName(name: 'primary');

        /** @When checking the upstream */
        $health = $check->check();

        /** @Then the health is up */
        self::assertTrue($health->isUp());

        /** @And the name reflects the given value */
        self::assertSame('primary', $check->name());

        /** @And the component is preserved */
        self::assertSame('payment', $check->component());

        /** @And the path is preserved */
        self::assertSame('https://payment.example.com/health/live', $transport->lastReceivedRequest()?->url());
    }

    public function testCheckWhenUpstreamAnswersThenSendsGetToThePath(): void
    {
        /** @Given a transport where the upstream answers */
        $transport = InMemoryTransport::with(responses: [Response::with(code: Code::OK)]);

        /** @And the upstream service reached through it */
        $http = Http::with(baseUrl: 'https://payment.example.com', transport: $transport);

        /** @When checking the upstream */
        HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')->check();

        /** @Then the request targets the configured path */
        self::assertSame('https://payment.example.com/health/live', $transport->lastReceivedRequest()?->url());

        /** @And the request uses the GET method */
        self::assertSame(Method::GET, $transport->lastReceivedRequest()->method());
    }

    public function testCheckWhenUpstreamAnswersSuccessThenHealthIsUpWithoutDetail(): void
    {
        /** @Given an upstream service that answers without content */
        $http = Http::with(
            baseUrl: 'https://payment.example.com',
            transport: InMemoryTransport::with(responses: [Response::with(code: Code::NO_CONTENT)])
        );

        /** @When checking the upstream */
        $health = HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')->check();

        /** @Then the health is up */
        self::assertTrue($health->isUp());

        /** @And there is no detail */
        self::assertNull($health->detail);
    }

    #[TestWith(['The dependency answered its health probe with status 302.', 302])]
    #[TestWith(['The dependency answered its health probe with status 503.', 503])]
    #[TestWith(['The dependency answered its health probe with status 520.', 520])]
    public function testCheckWhenUpstreamAnswersAnotherStatusThenDetailCarriesTheCode(string $detail, int $status): void
    {
        /** @Given an upstream service that answers a status outside the 2xx range with a revealing body */
        $http = Http::with(
            baseUrl: 'https://payment.example.com',
            transport: InMemoryTransport::with(responses: [
                Response::from(response: new PsrResponse(body: '{"error":"access denied for root"}', status: $status))
            ])
        );

        /** @When checking the upstream */
        $health = HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the detail carries only the status code */
        self::assertSame($detail, $health->detail);
    }

    public function testCheckWhenUpstreamIsUnreachableThenHealthIsDownWithNeutralDetail(): void
    {
        /** @Given the failure of an unreachable upstream */
        $failure = new RuntimeException(message: 'could not resolve payment.internal');

        /** @And an upstream service that fails with it */
        $http = Http::with(
            baseUrl: 'https://payment.example.com',
            transport: TransportFake::withFailure(failure: $failure)
        );

        /** @When checking the upstream */
        $health = HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the detail is neutral */
        self::assertSame('The dependency did not answer its health probe.', $health->detail);

        /** @And the original failure is kept beside the detail */
        self::assertSame($failure, $health->failure());
    }

    #[TestWith([302, 'Health probe returned a non-success status: 302.'])]
    #[TestWith([503, 'Health probe returned a non-success status: 503.'])]
    #[TestWith([520, 'Health probe returned a non-success status: 520.'])]
    public function testCheckWhenUpstreamAnswersAnotherStatusThenFailureCarriesOnlyTheStatus(
        int $status,
        string $message
    ): void {
        /** @Given an upstream reached with credentials that answers another status with a revealing body and header */
        $http = Http::with(
            baseUrl: 'https://root:secret@payment.example.com',
            transport: InMemoryTransport::with(responses: [
                Response::from(response: new PsrResponse(
                    body: '{"error":"access denied for root"}',
                    status: $status,
                    headers: ['Location' => 'https://payment.internal']
                ))
            ])
        );

        /** @When checking the upstream */
        $failure = HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')->check()->failure();

        /** @Then the failure is the one of an unsuccessful probe */
        self::assertInstanceOf(HealthProbeUnsuccessful::class, $failure);

        /** @And it carries the status */
        self::assertSame($status, $failure->statusCode());

        /** @And its message has the status and nothing from the response or the URL */
        self::assertSame($message, $failure->getMessage());
    }
}
