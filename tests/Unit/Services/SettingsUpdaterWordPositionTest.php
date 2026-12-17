<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\DependencyInjection\Configuration;
use Meilisearch\Bundle\Event\SettingsUpdatedEvent;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Services\SettingsUpdater;
use Meilisearch\Bundle\SettingsProvider;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Bundle\Tests\Unit\WordPositionSupport;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What reaches the engine when an index configures the word position setting, which only a
 * client able to update it lets the configuration declare.
 */
final class SettingsUpdaterWordPositionTest extends TestCase
{
    use WordPositionSupport;

    /**
     * @var list<array{string, array<mixed>}>
     */
    private array $sent = [];

    /**
     * @var list<array{class-string, non-empty-string, non-empty-string}>
     */
    private array $events = [];

    public function testAConfiguredWordPositionIsPatchedToTheIndex(): void
    {
        self::skipUnlessTheClientCanUpdateWordPosition();

        $this->updater(self::processedSettings(['wordPosition' => ['enabled' => false]]))->update('app_posts');

        self::assertSame([
            ['PATCH /indexes/app_posts/settings/word-position', ['enabled' => false]],
        ], $this->sent);
        self::assertSame([
            [Post::class, 'app_posts', 'wordPosition'],
        ], $this->events);
    }

    public function testAWordPositionReturnedByASettingsProviderIsPatchedToTheIndex(): void
    {
        self::skipUnlessTheClientCanUpdateWordPosition();

        $provider = new class implements SettingsProvider {
            public function __invoke(): array
            {
                return ['enabled' => false];
            }
        };

        $this->updater(['wordPosition' => ['_service' => $provider]])->update('app_posts');

        self::assertSame([
            ['PATCH /indexes/app_posts/settings/word-position', ['enabled' => false]],
        ], $this->sent);
        self::assertSame([
            [Post::class, 'app_posts', 'wordPosition'],
        ], $this->events);
    }

    /**
     * The settings of one index as the bundle configuration hands them to SettingsUpdater.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private static function processedSettings(array $settings): array
    {
        $processed = (new Processor())->processConfiguration(new Configuration(), [
            'meilisearch' => ['indices' => [['name' => 'posts', 'class' => Post::class, 'settings' => $settings]]],
        ]);

        return $processed['indices'][0]['settings'];
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function updater(array $settings): SettingsUpdater
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ('GET' !== $method) {
                $this->sent[] = [$method.' '.parse_url($url, \PHP_URL_PATH), json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR)];
            }

            return new MockResponse(json_encode([
                'taskUid' => 1,
                'uid' => 1,
                'indexUid' => 'app_posts',
                'status' => 'succeeded',
                'type' => 'settingsUpdate',
                'enqueuedAt' => '2026-01-01T00:00:00Z',
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $searchManager = $this->createStub(SearchManagerInterface::class);
        $searchManager->method('getConfiguration')->willReturn(new Collection(['indices' => [[
            'name' => 'posts',
            'prefixed_name' => 'app_posts',
            'class' => Post::class,
            'class_scoping_attribute' => null,
            'settings' => $settings,
        ]]]));

        $eventDispatcher = $this->createStub(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            if ($event instanceof SettingsUpdatedEvent) {
                $this->events[] = [$event->getClass(), $event->getIndex(), $event->getSetting()];
            }

            return $event;
        });

        return new SettingsUpdater(
            $searchManager,
            new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient)),
            $eventDispatcher,
        );
    }
}
