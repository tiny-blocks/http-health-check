<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Exceptions;

use InvalidArgumentException;

/**
 * Raised when <code>HealthChecks</code> receives an element that is not a <code>Dependency</code>, such as a check
 * without its criticality.
 */
final class DependencyIsInvalid extends InvalidArgumentException
{
    private function __construct(string $type)
    {
        $template = 'Expected a Dependency, got %s. Register a check with withCritical or withOptional.';

        parent::__construct(message: sprintf($template, $type));
    }

    /**
     * Creates a DependencyIsInvalid from the type of the refused element.
     *
     * @param string $type The type of the refused element.
     * @return DependencyIsInvalid The created exception.
     */
    public static function fromType(string $type): DependencyIsInvalid
    {
        return new DependencyIsInvalid(type: $type);
    }
}
