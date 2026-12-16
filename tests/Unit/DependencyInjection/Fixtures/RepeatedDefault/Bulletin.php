<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\RepeatedDefault;

use Meilisearch\Bundle\Attribute\Index;

#[Index(name: 'bulletins', settings: ['stopWords' => ['the']])]
#[Index(settings: ['filterableAttributes' => ['year']])]
class Bulletin
{
    public int $id = 1;
}
