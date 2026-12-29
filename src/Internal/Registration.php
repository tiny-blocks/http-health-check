<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use TinyBlocks\HttpHealthCheck\Dependency;
use TinyBlocks\HttpHealthCheck\Exceptions\DependencyIsInvalid;

final readonly class Registration
{
    private function __construct(private mixed $element)
    {
    }

    public static function of(mixed $element): Registration
    {
        return new Registration(element: $element);
    }

    public function dependency(): Dependency
    {
        return $this->element instanceof Dependency
            ? $this->element
            : throw DependencyIsInvalid::fromType(type: get_debug_type($this->element));
    }
}
