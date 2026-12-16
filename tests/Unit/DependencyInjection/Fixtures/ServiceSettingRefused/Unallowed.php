<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\ServiceSettingRefused;

use Meilisearch\Bundle\Attribute\Index;

#[Index(settings: ['typoTolerance' => ['disableOnAttributes' => ['_service' => '@app.provider']]])]
class Unallowed
{
    public int $id = 1;
}
