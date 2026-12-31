<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use Psr\Http\Message\ResponseInterface;
use TinyBlocks\Http\CacheControl;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ResponseCacheDirectives;
use TinyBlocks\Http\Server\Response;
use TinyBlocks\HttpHealthCheck\HealthReport;

final readonly class HealthResponse
{
    public static function from(array $body, Code $code): ResponseInterface
    {
        return Response::from(
            $body,
            $code,
            CacheControl::fromResponseDirectives(ResponseCacheDirectives::noStore())
        );
    }

    public static function reporting(HealthReport $report): ResponseInterface
    {
        return HealthResponse::from(
            body: $report->toArray(),
            code: $report->readiness()->isUnavailable() ? Code::SERVICE_UNAVAILABLE : Code::OK
        );
    }
}
