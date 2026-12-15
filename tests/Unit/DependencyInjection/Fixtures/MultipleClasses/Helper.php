<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\MultipleClasses;

use Meilisearch\Bundle\Attribute\Index;

class Helper
{
}

#[Index]
class Product
{
    public int $id = 1;
}
