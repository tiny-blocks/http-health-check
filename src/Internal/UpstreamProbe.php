<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use TinyBlocks\Http\Client\Request;
use TinyBlocks\Http\Http;
use TinyBlocks\HttpHealthCheck\Exceptions\HealthProbeUnsuccessful;
use TinyBlocks\HttpHealthCheck\Health;

final readonly class UpstreamProbe
{
    private function __construct(private Http $http, private string $path)
    {
    }

    public static function from(Http $http, string $path): UpstreamProbe
    {
        return new UpstreamProbe(http: $http, path: $path);
    }

    public function health(): Health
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
}
