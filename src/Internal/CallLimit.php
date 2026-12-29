<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use TinyBlocks\HttpHealthCheck\Exceptions\TimeoutOutOfRange;

final readonly class CallLimit
{
    private const float SHORTEST_TIMEOUT = 0.001;

    /**
     * @param array{'@http'?: array<string, float>, '@retries'?: int} $options
     */
    private function __construct(public array $options)
    {
    }

    public static function ofClient(): CallLimit
    {
        return new CallLimit(options: []);
    }

    public static function ofSeconds(float $seconds): CallLimit
    {
        if (!is_finite($seconds) || $seconds < self::SHORTEST_TIMEOUT) {
            throw TimeoutOutOfRange::fromSeconds(seconds: $seconds);
        }

        return new CallLimit(options: [
            '@http'    => ['timeout' => $seconds, 'connect_timeout' => $seconds],
            '@retries' => 0
        ]);
    }
}
