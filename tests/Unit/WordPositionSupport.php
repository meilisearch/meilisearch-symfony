<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit;

use Meilisearch\Endpoints\Index;

/**
 * Only a client with `updateWordPosition()` lets the configuration declare the setting, so a test
 * of either side of that line skips on the other.
 */
trait WordPositionSupport
{
    private static function skipUnlessTheClientCanUpdateWordPosition(): void
    {
        if (!self::clientCanUpdateWordPosition()) {
            self::markTestSkipped('The installed client cannot update the wordPosition setting.');
        }
    }

    private static function skipIfTheClientCanUpdateWordPosition(): void
    {
        if (self::clientCanUpdateWordPosition()) {
            self::markTestSkipped('The installed client can update the wordPosition setting.');
        }
    }

    private static function clientCanUpdateWordPosition(): bool
    {
        return class_exists(Index::class) && (new \ReflectionClass(Index::class))->hasMethod('updateWordPosition');
    }
}
