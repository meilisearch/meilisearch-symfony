<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Entity;

/**
 * Carries a class constant, so a fixture can put one in an attribute above a declaration.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class RelatedTo
{
    /**
     * @param class-string $class
     */
    public function __construct(public string $class)
    {
    }
}
