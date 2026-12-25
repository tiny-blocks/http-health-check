<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Exceptions;

use RuntimeException;

/**
 * Failure of an upstream that answered the probe of <code>HttpHealthCheck</code> with a status outside the 2xx range.
 *
 * <p>Never thrown to the caller of the check. It reaches the <code>FailureListener</code> as the reason the
 * dependency is DOWN. The message carries the status and nothing else: no body, header, or URL.</p>
 */
final class HealthProbeUnsuccessful extends RuntimeException
{
    private function __construct(private readonly int $statusCode)
    {
        $template = 'Health probe returned a non-success status: %d.';

        parent::__construct(message: sprintf($template, $statusCode));
    }

    /**
     * Creates a HealthProbeUnsuccessful from the status the upstream answered with.
     *
     * @param int $statusCode The status outside the 2xx range, with or without a standardized name.
     * @return HealthProbeUnsuccessful The created exception.
     */
    public static function fromStatusCode(int $statusCode): HealthProbeUnsuccessful
    {
        return new HealthProbeUnsuccessful(statusCode: $statusCode);
    }

    /**
     * Returns the status code.
     *
     * @return int The status the upstream answered with.
     */
    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
