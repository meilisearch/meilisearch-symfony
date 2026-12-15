<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Persistence\ManagerRegistry;
use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\DependencyInjection\MeilisearchExtension;
use Meilisearch\Bundle\Event\SettingsUpdatedEvent;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Services\SettingsUpdater;
use Meilisearch\Bundle\SettingsProvider;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The settings of a physical index declared by several configurations.
 *
 * `update()` resolved the index with `firstWhere('prefixed_name', ...)`, so only the first
 * declaration's settings were ever sent and every other one was dropped without a word.
 */
final class SettingsUpdaterSharedIndexTest extends TestCase
{
    /**
     * @var list<array{string, array<mixed>}>
     */
    private array $sent = [];

    /**
     * @var list<array{class-string, non-empty-string, non-empty-string}>
     */
    private array $events = [];

    public function testASettingOnlyALaterConfigurationDeclaresReachesTheIndex(): void
    {
        $this->updater([
            $this->index('shared', Post::class, ['searchableAttributes' => ['title']]),
            $this->index('shared', Article::class, ['stopWords' => ['the']]),
        ])->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/searchable-attributes', ['title']],
            ['PUT /indexes/app_shared/settings/stop-words', ['the']],
        ], $this->sent);
        self::assertSame([
            [Post::class, 'app_shared', 'searchableAttributes'],
            [Article::class, 'app_shared', 'stopWords'],
        ], $this->events);
    }

    public function testTheEarlierDeclarationWinsOnASettingBothCarry(): void
    {
        $this->updater([
            $this->index('shared', Post::class, ['stopWords' => ['the']]),
            $this->index('shared', Article::class, ['stopWords' => ['a']]),
        ])->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/stop-words', ['the']],
        ], $this->sent);
        self::assertSame([
            [Post::class, 'app_shared', 'stopWords'],
        ], $this->events);
    }

    public function testAConfigurationWithNoSettingsContributesNothingAndBlocksNothing(): void
    {
        $this->updater([
            $this->index('shared', Post::class, []),
            $this->index('shared', Article::class, ['stopWords' => ['the']]),
        ])->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/stop-words', ['the']],
        ], $this->sent);
        self::assertSame([
            [Article::class, 'app_shared', 'stopWords'],
        ], $this->events);
    }

    public function testAnIndexDeclaredOnceIsUnaffected(): void
    {
        $this->updater([
            $this->index('solo', Post::class, ['stopWords' => ['the']]),
            $this->index('other', Article::class, ['stopWords' => ['a']]),
        ])->update('app_solo');

        self::assertSame([
            ['PUT /indexes/app_solo/settings/stop-words', ['the']],
        ], $this->sent);
        self::assertSame([
            [Post::class, 'app_solo', 'stopWords'],
        ], $this->events);
    }

    public function testClassScopedSharedIndexWithEmptyFirstEntryAndLiteralFilterableAttributesOnSecond(): void
    {
        $updater = $this->compiledUpdater([
            ['name' => 'shared', 'class' => Post::class, 'class_scoping' => false],
            ['name' => 'shared', 'class' => Article::class, 'settings' => ['filterableAttributes' => ['title']]],
        ]);

        $updater->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/filterable-attributes', ['title', '_meilisearch_class']],
        ], $this->sent);
        self::assertSame([
            [Article::class, 'app_shared', 'filterableAttributes'],
        ], $this->events);
    }

    public function testClassScopedSharedIndexWithEmptyFirstEntryAndServiceFilterableAttributesOnSecond(): void
    {
        $provider = new class implements SettingsProvider {
            public function __invoke(): array
            {
                return ['title', 'publishedAt'];
            }
        };

        $updater = $this->compiledUpdater(
            [
                ['name' => 'shared', 'class' => Post::class, 'class_scoping' => false],
                ['name' => 'shared', 'class' => Article::class, 'settings' => ['filterableAttributes' => ['_service' => '@app.filterable_attributes']]],
            ],
            ['app.filterable_attributes' => $provider],
        );

        $updater->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/filterable-attributes', ['title', 'publishedAt', '_meilisearch_class']],
        ], $this->sent);
        self::assertSame([
            [Article::class, 'app_shared', 'filterableAttributes'],
        ], $this->events);
    }

    public function testClassScopedSharedIndexWithNoFilterableAttributesStillMakesScopingAttributeFilterable(): void
    {
        $updater = $this->compiledUpdater([
            ['name' => 'shared', 'class' => Post::class, 'class_scoping' => false],
            ['name' => 'shared', 'class' => Article::class],
        ]);

        $updater->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/filterable-attributes', ['_meilisearch_class']],
        ], $this->sent);
        self::assertSame([
            [Article::class, 'app_shared', 'filterableAttributes'],
        ], $this->events);
    }

    public function testCompiledConfigurationPreservesEarlierDeclarationOnDuplicateSettingsWhileAcceptingDistinctLaterSettings(): void
    {
        $updater = $this->compiledUpdater([
            [
                'name' => 'shared',
                'class' => Post::class,
                'settings' => [
                    'filterableAttributes' => ['title'],
                    'stopWords' => ['the'],
                ],
            ],
            [
                'name' => 'shared',
                'class' => Article::class,
                'settings' => [
                    'filterableAttributes' => ['author'],
                    'searchableAttributes' => ['title', 'body'],
                ],
            ],
        ]);

        $updater->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/filterable-attributes', ['title', '_meilisearch_class']],
            ['PUT /indexes/app_shared/settings/stop-words', ['the']],
            ['PUT /indexes/app_shared/settings/searchable-attributes', ['title', 'body']],
        ], $this->sent);
        self::assertSame([
            [Post::class, 'app_shared', 'filterableAttributes'],
            [Post::class, 'app_shared', 'stopWords'],
            [Article::class, 'app_shared', 'searchableAttributes'],
        ], $this->events);
    }

    /**
     * @param non-empty-string     $name
     * @param class-string         $class
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private function index(string $name, string $class, array $settings): array
    {
        return [
            'name' => $name,
            'prefixed_name' => 'app_'.$name,
            'class' => $class,
            'class_scoping_attribute' => null,
            'settings' => $settings,
        ];
    }

    /**
     * @param list<array<string, mixed>> $indices
     */
    private function updater(array $indices): SettingsUpdater
    {
        $searchManager = $this->createStub(SearchManagerInterface::class);
        $searchManager->method('getConfiguration')->willReturn(new Collection(['indices' => $indices]));

        return new SettingsUpdater(
            $searchManager,
            new Client('http://meilisearch.test', 'masterKey', $this->mockPsr18Client()),
            $this->recordingEventDispatcher(),
        );
    }

    /**
     * @param list<array<string, mixed>>      $indices
     * @param array<string, SettingsProvider> $providers
     */
    private function compiledUpdater(array $indices, array $providers = []): SettingsUpdater
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['DoctrineBundle' => DoctrineBundle::class]);
        $container->setParameter('kernel.environment', 'test');

        $container->setDefinition('doctrine', (new Definition(ManagerRegistry::class))->setSynthetic(true));
        $container->setDefinition('serializer', (new Definition(NormalizerInterface::class))->setSynthetic(true));
        $container->setDefinition('property_accessor', (new Definition(PropertyAccessorInterface::class))->setSynthetic(true));
        $container->setDefinition('event_dispatcher', (new Definition(EventDispatcherInterface::class))->setSynthetic(true));
        $container->setDefinition('psr18.http_client', (new Definition(Psr18Client::class))->setSynthetic(true));

        foreach ($providers as $id => $provider) {
            $container->setDefinition($id, (new Definition($provider::class))->setSynthetic(true)->setPublic(true));
        }

        (new MeilisearchExtension())->load([[
            'url' => 'http://meilisearch.test',
            'api_key' => 'masterKey',
            'prefix' => 'app_',
            'class_scoping' => ['enabled' => true],
            'indices' => $indices,
        ]], $container);

        $container->setDefinition('meilisearch.data_provider.registry', (new Definition(DataProviderRegistryInterface::class))->setSynthetic(true));
        $container->getDefinition('meilisearch.settings_updater')->setPublic(true);
        $container->compile();

        $container->set('doctrine', $this->createStub(ManagerRegistry::class));
        $container->set('serializer', $this->createStub(NormalizerInterface::class));
        $container->set('property_accessor', $this->createStub(PropertyAccessorInterface::class));
        $container->set('event_dispatcher', $this->recordingEventDispatcher());
        $container->set('psr18.http_client', $this->mockPsr18Client());
        $container->set('meilisearch.data_provider.registry', $this->createStub(DataProviderRegistryInterface::class));

        foreach ($providers as $id => $provider) {
            $container->set($id, $provider);
        }

        /** @var SettingsUpdater */
        return $container->get('meilisearch.settings_updater');
    }

    private function mockPsr18Client(): Psr18Client
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ('PUT' === $method) {
                $this->sent[] = [$method.' '.parse_url($url, \PHP_URL_PATH), json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR)];
            }

            return new MockResponse(json_encode([
                'taskUid' => 1,
                'uid' => 1,
                'indexUid' => 'app_shared',
                'status' => 'succeeded',
                'type' => 'settingsUpdate',
                'enqueuedAt' => '2026-01-01T00:00:00Z',
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        return new Psr18Client($httpClient);
    }

    private function recordingEventDispatcher(): EventDispatcherInterface
    {
        $eventDispatcher = $this->createStub(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            if ($event instanceof SettingsUpdatedEvent) {
                $this->events[] = [$event->getClass(), $event->getIndex(), $event->getSetting()];
            }

            return $event;
        });

        return $eventDispatcher;
    }
}
