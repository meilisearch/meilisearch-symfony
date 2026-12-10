<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\Unloadable;

use Meilisearch\Bundle\Attribute\Index;

#[Index]
class Orphan extends AbsentBase
{
}
