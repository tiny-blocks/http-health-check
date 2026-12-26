<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use Psr\Http\Message\ResponseInterface;
use TinyBlocks\Http\CacheControl;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ResponseCacheDirectives;
use TinyBlocks\Http\Server\Response;

final readonly class HealthResponse
{
    /**
     * @param array<string, mixed> $body
     */
    public static function from(array $body, Code $code): ResponseInterface
    {
        return Response::from(
            $body,
            $code,
            CacheControl::fromResponseDirectives(ResponseCacheDirectives::noStore())
        );
    }
}
