<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Throwable;
use TinyBlocks\Collection\Collection;
use TinyBlocks\HttpHealthCheck\DependencyHealth;
use TinyBlocks\HttpHealthCheck\DependencyHealths;
use TinyBlocks\HttpHealthCheck\FailureListener;

final class FailureListenerSpy implements FailureListener
{
    /**
     * @param Collection<Throwable> $failures
     */
    private function __construct(private Collection $failures, private DependencyHealths $dependencies)
    {
    }

    public static function create(): FailureListenerSpy
    {
        return new FailureListenerSpy(
            failures: Collection::createFromEmpty(),
            dependencies: DependencyHealths::createFromEmpty()
        );
    }

    /**
     * @return Collection<Throwable>
     */
    public function failures(): Collection
    {
        return $this->failures;
    }

    public function dependencies(): DependencyHealths
    {
        return $this->dependencies;
    }

    public function dependencyFailed(Throwable $failure, DependencyHealth $dependency): void
    {
        $this->failures = $this->failures->add($failure);
        $this->dependencies = $this->dependencies->add($dependency);
    }
}
