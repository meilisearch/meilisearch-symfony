<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Entity\Attribute;

use Meilisearch\Bundle\Attribute\Index;

#[Index(name: 'periodicals', primaryKey: 'uuid', indexIf: 'isPublished')]
class Magazine
{
    public int $id = 1;
}
