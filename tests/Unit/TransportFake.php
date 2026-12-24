<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Throwable;
use TinyBlocks\Http\Client\Request;
use TinyBlocks\Http\Client\Response;
use TinyBlocks\Http\Client\Transport;

final readonly class TransportFake implements Transport
{
    private function __construct(private Throwable $failure)
    {
    }

    public static function withFailure(Throwable $failure): TransportFake
    {
        return new TransportFake(failure: $failure);
    }

    public function send(Request $request): Response
    {
        throw $this->failure;
    }
}
