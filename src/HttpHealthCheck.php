<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use TinyBlocks\Http\Client\Request;
use TinyBlocks\Http\Http;
use TinyBlocks\HttpHealthCheck\Exceptions\HealthProbeUnsuccessful;
use TinyBlocks\HttpHealthCheck\Internal\Attempt;

/**
 * {@see HealthCheck} that verifies an upstream service by sending a GET request to its health endpoint.
 *
 * <p>Any 2xx status is UP. Any other status is DOWN, with a detail that carries the status code and
 * nothing from the response body, and reaches the {@see FailureListener} as
 * {@see HealthProbeUnsuccessful}.</p>
 *
 * <p>Configure the client behind the {@see Http} facade with a short timeout, because the check waits for as
 * long as the client does. Point it at the liveness endpoint of the upstream and register it as optional, so
 * one unavailable service does not take down the services that call it.</p>
 */
final readonly class HttpHealthCheck implements HealthCheck
{
    private function __construct(
        private Http $http,
        private ?string $name,
        private string $path,
        private string $component
    ) {
    }

    /**
     * Creates an HttpHealthCheck probing a path of the given upstream.
     *
     * @param Http $http The facade configured with the base URL of the upstream and a short timeout.
     * @param string $path The path of the health endpoint, relative to the base URL.
     * @param string $component The generic category exposed in the report (for example "payment").
     * @return HttpHealthCheck The check.
     */
    public static function from(Http $http, string $path, string $component): HttpHealthCheck
    {
        return new HttpHealthCheck(http: $http, name: null, path: $path, component: $component);
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function check(): Health
    {
        return Attempt::of(probe: function (): Health {
            $response = $this->http->send(request: Request::get(url: $this->path));

            if ($response->isSuccess()) {
                return Health::up();
            }

            $statusCode = $response->statusCode();
            $template = 'The dependency answered its health probe with status %d.';

            return Health::failedWithDetail(
                detail: sprintf($template, $statusCode),
                failure: HealthProbeUnsuccessful::fromStatusCode(statusCode: $statusCode)
            );
        })->health();
    }

    /**
     * Returns a copy of the HttpHealthCheck with the discriminator name set.
     *
     * @param string $name The discriminator distinguishing this check in the report.
     * @return HttpHealthCheck A new check carrying the given name.
     */
    public function withName(string $name): HttpHealthCheck
    {
        return new HttpHealthCheck(http: $this->http, name: $name, path: $this->path, component: $this->component);
    }

    public function component(): string
    {
        return $this->component;
    }
}
