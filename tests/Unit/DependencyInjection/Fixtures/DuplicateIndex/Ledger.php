<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\DuplicateIndex;

use Meilisearch\Bundle\Attribute\Index;

#[Index(settings: ['stopWords' => ['the']])]
#[Index(name: 'ledger', settings: ['filterableAttributes' => ['year']])]
class Ledger
{
    public int $id = 1;
}
