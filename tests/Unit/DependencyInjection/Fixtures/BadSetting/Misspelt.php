<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\BadSetting;

use Meilisearch\Bundle\Attribute\Index;

#[Index(settings: ['stopWordz' => ['the']])]
class Misspelt
{
    public int $id = 1;
}
