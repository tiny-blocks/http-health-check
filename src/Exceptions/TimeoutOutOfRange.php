<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Exceptions;

use InvalidArgumentException;

/**
 * Raised when a timeout is not a finite number of seconds, or is below one millisecond, which would limit nothing.
 */
final class TimeoutOutOfRange extends InvalidArgumentException
{
    private function __construct(float $seconds)
    {
        $template = 'A timeout must be a finite number of seconds of at least 0.001, got %s.';

        parent::__construct(message: sprintf($template, var_export($seconds, true)));
    }

    /**
     * Creates a TimeoutOutOfRange from the refused number of seconds.
     *
     * @param float $seconds The refused number of seconds.
     * @return TimeoutOutOfRange The created exception.
     */
    public static function fromSeconds(float $seconds): TimeoutOutOfRange
    {
        return new TimeoutOutOfRange(seconds: $seconds);
    }
}
