<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\DataProvider\DataProviderInterface;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\ContentAggregator;
use Meilisearch\Bundle\Tests\Entity\ContentItem;
use Meilisearch\Bundle\Tests\Entity\Podcast;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Which hits survive hydration, for an index whose documents are not all of one class.
 */
final class MeilisearchManagerHydrationTest extends TestCase
{
    /**
     * A document says one class and the identifier now loads another. The engine's filter cannot
     * know that, so without the type check a Podcast would be handed back as an Article.
     */
    public function testAStaleDocumentOfAnotherClassIsDroppedFromAScopedIndex(): void
    {
        $manager = $this->createManager(ContentItem::class, '_meilisearch_class', new Podcast());

        $results = $manager->search(Article::class, 'anything');

        self::assertSame([], $results->getHits());
    }

    /**
     * The same check must not throw away an aggregator's own results: such an index hydrates the
     * entities it wraps, so the searched class is the wrapper and never the object's type.
     */
    public function testAnAggregatorResultSurvivesTheTypeCheck(): void
    {
        $manager = $this->createManager(ContentAggregator::class, '_meilisearch_class', new Post());

        $results = $manager->search(ContentAggregator::class, 'anything');

        // The count is the whole assertion, and identity is deliberately not asserted beside it:
        // SearchResults<ContentAggregator> declares hits of the aggregator type while an
        // aggregator index hydrates the entities it wraps, so naming the entity here is a claim
        // static analysis rejects on the generic - which is the same mismatch this check exists
        // to tolerate. Without the aggregator arm this count is 0.
        self::assertCount(1, $results->getHits());
    }

    /**
     * And the control: an object of the searched class is kept, so the two assertions above are
     * not passing on a manager that drops everything.
     */
    public function testAnObjectOfTheSearchedClassIsKept(): void
    {
        $article = new Article();
        $manager = $this->createManager(ContentItem::class, '_meilisearch_class', $article);

        $results = $manager->search(Article::class, 'anything');

        self::assertCount(1, $results->getHits());
        self::assertSame($article, $results->getHits()[0]);
    }

    /**
     * @param class-string          $configuredClass
     * @param non-empty-string|null $classAttribute
     */
    private function createManager(string $configuredClass, ?string $classAttribute, object $loaded): MeilisearchManager
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')->willReturn(new Response(
            200,
            ['Content-Type' => 'application/json'],
            json_encode([
                'indexUid' => 'app_content',
                'hits' => [['id' => 1]],
                'query' => '',
                'processingTimeMs' => 1,
                'limit' => 20,
                'offset' => 0,
                'estimatedTotalHits' => 1,
            ], \JSON_THROW_ON_ERROR),
        ));

        $dataProvider = $this->createStub(DataProviderInterface::class);
        $dataProvider->method('loadByIdentifiers')->willReturn([$loaded]);
        $dataProvider->method('getIdentifierValues')->willReturn(['id' => 1]);
        $dataProvider->method('normalizeIdentifiers')->willReturn('1');

        $registry = $this->createStub(DataProviderRegistryInterface::class);
        $registry->method('getDataProvider')->willReturn($dataProvider);

        $factory = new Psr17Factory();

        return new MeilisearchManager(
            $this->createStub(NormalizerInterface::class),
            new Engine(new Client('http://meilisearch.test', 'masterKey', $httpClient, $factory, [], $factory)),
            $this->createStub(PropertyAccessorInterface::class),
            $registry,
            [
                'prefix' => 'app_',
                'batchSize' => 100,
                'nbResults' => 20,
                'indices' => [[
                    'name' => 'content',
                    'class' => $configuredClass,
                    'enable_serializer_groups' => false,
                    'serializer_groups' => ['searchable'],
                    'index_if' => null,
                    'primary_key' => 'id',
                    'settings' => [],
                    'class_scoping_attribute' => $classAttribute,
                ]],
            ],
        );
    }
}
