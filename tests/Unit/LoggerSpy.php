<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Psr\Log\AbstractLogger;
use Stringable;
use TinyBlocks\Collection\Collection;

final class LoggerSpy extends AbstractLogger
{
    /**
     * @param Collection<array<string, mixed>> $entries
     */
    private function __construct(private Collection $entries)
    {
    }

    public static function create(): LoggerSpy
    {
        return new LoggerSpy(entries: Collection::createFromEmpty());
    }

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->entries = $this->entries->add(['level' => $level, 'message' => $message, 'context' => $context]);
    }

    /**
     * @return Collection<array<string, mixed>>
     */
    public function entries(): Collection
    {
        return $this->entries;
    }
}
