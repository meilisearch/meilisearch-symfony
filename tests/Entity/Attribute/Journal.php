<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Entity\Attribute;

use Meilisearch\Bundle\Attribute\Index;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Bundle\Tests\Entity\RelatedTo;

/**
 * A class constant in an attribute ABOVE the declaration, which is where the hazard is: the
 * constant emits a `T_CLASS` token of its own, so a scan taking the first one reads whatever
 * `T_STRING` follows - here the name of the next attribute - instead of this class's name.
 */
#[RelatedTo(Post::class)]
#[Index(settings: ['stopWords' => ['a']], name: 'journals')]
class Journal
{
    public int $id = 1;
}
