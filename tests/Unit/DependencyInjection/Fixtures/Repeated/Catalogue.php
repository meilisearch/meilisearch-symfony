<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\Repeated;

use Meilisearch\Bundle\Attribute\Index;

#[Index(name: 'catalogues', settings: ['stopWords' => ['the']])]
#[Index(name: 'archive', primaryKey: 'uuid', settings: ['filterableAttributes' => ['year']])]
class Catalogue
{
    public int $id = 1;
}
