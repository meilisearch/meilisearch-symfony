<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\ServiceSetting;

use Meilisearch\Bundle\Attribute\Index;

#[Index(settings: [
    'stopWords' => ['the'],
    'filterableAttributes' => ['_service' => 'app.provider'],
])]
class Escaped
{
    public int $id = 1;
}
