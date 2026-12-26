<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\Code;
use TinyBlocks\HttpHealthCheck\Internal\HealthResponse;

/**
 * PSR-15 handler for the liveness endpoint. Responds 200 as long as the process can serve the request.
 *
 * <p>The response carries <code>Cache-Control: no-store</code>, so no cache answers in place of the process.</p>
 */
final readonly class LivenessHandler implements RequestHandlerInterface
{
    private function __construct()
    {
    }

    /**
     * Creates a LivenessHandler.
     *
     * @return LivenessHandler The handler.
     */
    public static function create(): LivenessHandler
    {
        return new LivenessHandler();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return HealthResponse::from(body: ['status' => Status::UP->value], code: Code::OK);
    }
}
