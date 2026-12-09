<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration\Fixtures;

use Meilisearch\Bundle\Event\SettingsUpdatedEvent;

final class SettingsUpdatedListener
{
    /**
     * @var list<string>
     */
    public array $settings = [];

    public function __invoke(SettingsUpdatedEvent $event): void
    {
        $this->settings[] = $event->getSetting();
    }
}
