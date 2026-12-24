<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use Closure;
use Throwable;
use TinyBlocks\HttpHealthCheck\Health;

final readonly class Attempt
{
    /**
     * @param Closure(): Health $probe
     */
    private function __construct(private Closure $probe)
    {
    }

    /**
     * @param Closure(): Health $probe
     */
    public static function of(Closure $probe): Attempt
    {
        return new Attempt(probe: $probe);
    }

    public function health(): Health
    {
        try {
            return ($this->probe)();
        } catch (Throwable $exception) {
            return Health::failed(failure: $exception);
        }
    }
}
