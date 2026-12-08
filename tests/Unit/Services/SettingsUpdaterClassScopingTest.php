<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Services\SettingsUpdater;
use Meilisearch\Bundle\SettingsProvider;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What reaches the engine when a class scoped index gets its filterable attributes from a
 * service: the attribute is only a Reference while the container is being built, so the merge
 * happens here, once the provider has answered.
 */
final class SettingsUpdaterClassScopingTest extends TestCase
{
    /**
     * @var list<array{string, array<mixed>}>
     */
    private array $sent = [];

    public function testTheScopingAttributeIsMergedIntoTheListTheProviderReturns(): void
    {
        $this->updater([
            $this->index('scoped', Article::class, '_meilisearch_class', $this->provider(['title', 'publishedAt'])),
        ])->update('app_scoped');

        self::assertSame([
            ['PUT /indexes/app_scoped/settings/filterable-attributes', ['title', 'publishedAt', '_meilisearch_class']],
        ], $this->sent);
    }

    public function testTheAttributeOfASiblingConfigurationOfTheSameIndexIsMergedAsWell(): void
    {
        // The settings update reads the first configuration declaring the index name, which here
        // is the unscoped one. The attribute it has to carry belongs to its scoped sibling - the
        // list is the sibling's, as the extension leaves it.
        $this->updater([
            $this->index('shared', Post::class, null, $this->provider(['title'])),
            $this->index('shared', Article::class, '_meilisearch_class', ['_meilisearch_class']),
        ])->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/filterable-attributes', ['title', '_meilisearch_class']],
        ], $this->sent);
    }

    public function testAProviderThatAlreadyReturnsTheAttributeKeepsItOnce(): void
    {
        $this->updater([
            $this->index('scoped', Article::class, '_meilisearch_class', $this->provider(['title', '_meilisearch_class'])),
        ])->update('app_scoped');

        self::assertSame([
            ['PUT /indexes/app_scoped/settings/filterable-attributes', ['title', '_meilisearch_class']],
        ], $this->sent);
    }

    public function testAnIndexNoConfigurationScopesSendsItsProviderListUntouched(): void
    {
        $this->updater([
            $this->index('plain', Post::class, null, $this->provider(['title', 'publishedAt'])),
        ])->update('app_plain');

        self::assertSame([
            ['PUT /indexes/app_plain/settings/filterable-attributes', ['title', 'publishedAt']],
        ], $this->sent);
    }

    public function testGranularFilterableRulesArePreservedWhenMergingTheScopingAttribute(): void
    {
        $rules = [
            [
                'attributePatterns' => ['title'],
                'features' => ['facetSearch' => false, 'filter' => ['equality' => true, 'comparison' => false]],
            ],
            [
                'attributePatterns' => ['publishedAt'],
                'features' => ['facetSearch' => true, 'filter' => ['equality' => true, 'comparison' => true]],
            ],
        ];

        $this->updater([
            $this->index('scoped', Article::class, '_meilisearch_class', $this->provider($rules)),
            $this->index('scoped', Post::class, '_meilisearch_class', ['_meilisearch_class']),
        ])->update('app_scoped');

        self::assertSame([
            ['PUT /indexes/app_scoped/settings/filterable-attributes', [...$rules, '_meilisearch_class']],
        ], $this->sent);
    }

    /**
     * @param list<string|array<string, mixed>> $attributes
     */
    private function provider(array $attributes): SettingsProvider
    {
        return new class($attributes) implements SettingsProvider {
            /**
             * @param list<string|array<string, mixed>> $attributes
             */
            public function __construct(private readonly array $attributes)
            {
            }

            public function __invoke(): array
            {
                return $this->attributes;
            }
        };
    }

    /**
     * @param non-empty-string                   $name
     * @param class-string                       $class
     * @param non-empty-string|null              $classAttribute
     * @param SettingsProvider|list<string>|null $filterable     a provider, a literal list, or no settings at all
     *
     * @return array<string, mixed>
     */
    private function index(string $name, string $class, ?string $classAttribute, SettingsProvider|array|null $filterable = null): array
    {
        $settings = match (true) {
            null === $filterable => [],
            $filterable instanceof SettingsProvider => ['filterableAttributes' => ['_service' => $filterable]],
            default => ['filterableAttributes' => $filterable],
        };

        return [
            'name' => $name,
            'prefixed_name' => 'app_'.$name,
            'class' => $class,
            'class_scoping_attribute' => $classAttribute,
            'settings' => $settings,
        ];
    }

    /**
     * @param list<array<string, mixed>> $indices
     */
    private function updater(array $indices): SettingsUpdater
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

        $searchManager = $this->createStub(SearchManagerInterface::class);
        $searchManager->method('getConfiguration')->willReturn(new Collection(['indices' => $indices]));

        return new SettingsUpdater(
            $searchManager,
            new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient)),
            $this->createStub(EventDispatcherInterface::class),
        );
    }
}
