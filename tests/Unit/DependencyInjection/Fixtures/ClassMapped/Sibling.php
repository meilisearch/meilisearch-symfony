<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\ClassMapped;

use Meilisearch\Bundle\Attribute\Index;

/**
 * Two names in one file, the second of which cannot load.
 *
 * Only `Sibling` matches this filename, so PSR-4 resolves `Orphan` to nothing and never includes
 * the file twice. A CLASSMAP resolves both names here, which is the autoloader this fixture needs
 * and why the test registers one.
 */
class Sibling
{
}

#[Index]
class Orphan extends AbsentBase
{
}
