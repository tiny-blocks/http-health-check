<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use TinyBlocks\HttpHealthCheck\Internal\Attempt;

/**
 * {@see HealthCheck} that hides the detail written by the check it decorates.
 *
 * <p>Wrap a check whose detail is not safe to expose. The UP outcome loses its detail, and the DOWN
 * outcome carries a fixed neutral one, also when the decorated check throws. The failure behind a DOWN
 * outcome, when there is one, still reaches the {@see FailureListener}.</p>
 */
final readonly class RedactedHealthCheck implements HealthCheck
{
    private function __construct(private HealthCheck $check)
    {
    }

    /**
     * Creates a RedactedHealthCheck from the check it decorates.
     *
     * @param HealthCheck $check The check whose detail is hidden.
     * @return RedactedHealthCheck The redacting check.
     */
    public static function from(HealthCheck $check): RedactedHealthCheck
    {
        return new RedactedHealthCheck(check: $check);
    }

    public function name(): ?string
    {
        return $this->check->name();
    }

    public function check(): Health
    {
        return Attempt::of(probe: $this->check->check(...))->health()->redacted();
    }

    public function component(): string
    {
        return $this->check->component();
    }
}
