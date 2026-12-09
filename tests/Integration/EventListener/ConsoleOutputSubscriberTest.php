<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration\EventListener;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Integration\Fixtures\SettingsUpdatedListener;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class ConsoleOutputSubscriberTest extends BaseKernelTestCase
{
    /**
     * Symfony 8.2 deprecates adding a subscriber to the application's dispatcher.
     */
    #[TestWith(['meilisearch:create'])]
    #[TestWith(['meilisearch:import'])]
    #[TestWith(['meilisearch:update-settings'])]
    public function testCommandDoesNotModifyTheApplicationDispatcher(string $command): void
    {
        $commandTester = new CommandTester((new Application(self::$kernel))->find($command));

        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            if (str_starts_with($message, 'Since symfony/event-dispatcher ')) {
                $deprecations[] = $message;
            }

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $commandTester->execute(['--indices' => 'posts']);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);
        self::assertStringContainsString('Setting "stopWords" updated of "sf_phpunit__posts".', $commandTester->getDisplay());
    }

    #[TestWith(['meilisearch:create'])]
    #[TestWith(['meilisearch:import'])]
    #[TestWith(['meilisearch:update-settings'])]
    public function testApplicationListenersAreCalledOncePerSetting(string $command): void
    {
        (new CommandTester((new Application(self::$kernel))->find($command)))->execute(['--indices' => 'posts']);

        $listener = $this->get(SettingsUpdatedListener::class);

        self::assertInstanceOf(SettingsUpdatedListener::class, $listener);
        self::assertSame(['stopWords', 'filterableAttributes', 'searchCutoffMs', 'typoTolerance'], $listener->settings);
    }
}
