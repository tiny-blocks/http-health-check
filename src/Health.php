<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Throwable;
use TinyBlocks\Mapper\Transient;

/**
 * Outcome of a single {@see HealthCheck} execution, pairing a {@see Status} with an optional detail.
 *
 * <p>The detail is published in the readiness payload, so it never carries the message of an exception.
 * The failure that caused a DOWN outcome is kept beside it for the {@see FailureListener}, outside the payload
 * and outside the array and JSON forms of the outcome.</p>
 */
final readonly class Health
{
    private const string UNANSWERED = 'The dependency did not answer its health probe.';

    private function __construct(
        public ?string $detail,
        public Status $status,
        #[Transient] private ?Throwable $failure
    ) {
    }

    /**
     * Builds a Health with UP status.
     *
     * @param string|null $detail An optional detail describing the healthy state, safe to expose.
     * @return Health The UP outcome.
     */
    public static function up(?string $detail = null): Health
    {
        return new Health(detail: $detail, status: Status::UP, failure: null);
    }

    /**
     * Builds a Health with DOWN status.
     *
     * <p>The outcome carries no failure, so it is not delivered to the {@see FailureListener}.</p>
     *
     * @param string|null $detail An optional detail describing the failure, safe to expose.
     * @return Health The DOWN outcome.
     */
    public static function down(?string $detail = null): Health
    {
        return new Health(detail: $detail, status: Status::DOWN, failure: null);
    }

    /**
     * Builds a Health with DOWN status, a neutral detail, and the failure that caused it.
     *
     * @param Throwable $failure The failure caught while checking the dependency, never exposed in the payload.
     * @return Health The DOWN outcome.
     */
    public static function failed(Throwable $failure): Health
    {
        return new Health(detail: self::UNANSWERED, status: Status::DOWN, failure: $failure);
    }

    /**
     * Builds a Health with DOWN status, a detail, and the failure that caused it.
     *
     * <p>Use it when the check can tell more than the neutral detail of {@see failed()}. The detail is
     * published as given, so write a fixed text there, never the message of an exception.</p>
     *
     * @param string $detail The detail describing the failure, safe to expose.
     * @param Throwable $failure The failure that caused the outcome, never exposed in the payload.
     * @return Health The DOWN outcome.
     */
    public static function failedWithDetail(string $detail, Throwable $failure): Health
    {
        return new Health(detail: $detail, status: Status::DOWN, failure: $failure);
    }

    /**
     * Tells whether the outcome reported UP.
     *
     * @return bool True when the status is UP, false otherwise.
     */
    public function isUp(): bool
    {
        return $this->status->isUp();
    }

    /**
     * Tells whether the outcome reported DOWN.
     *
     * @return bool True when the status is DOWN, false otherwise.
     */
    public function isDown(): bool
    {
        return $this->status->isDown();
    }

    /**
     * Returns the failure that caused the outcome.
     *
     * @return Throwable|null The failure, or null when the outcome carries none. Never expose its message.
     */
    public function failure(): ?Throwable
    {
        return $this->failure;
    }

    /**
     * Returns a copy of the Health with the detail redacted.
     *
     * @return Health The same status and failure, with no detail when UP and a neutral one when DOWN.
     */
    public function redacted(): Health
    {
        if ($this->isUp()) {
            return Health::up();
        }

        return new Health(detail: self::UNANSWERED, status: $this->status, failure: $this->failure);
    }
}
