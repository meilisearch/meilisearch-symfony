<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Entity\Attribute;

use Meilisearch\Bundle\Attribute\Index;

#[Index(settings: ['stopWords' => ['the']])]
class Book
{
    public int $id = 1;
}
