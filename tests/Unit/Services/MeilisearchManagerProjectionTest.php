<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\Contracts\SearchQuery;
use Meilisearch\Bundle\DataProvider\DataProviderInterface;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * hydrate() identifies a hit by the configured primary key, so a projection that leaves the key
 * out returns hits nothing can match - and they are dropped without an error. The key is put
 * back for the paths that hydrate, and left exactly as written for the paths that do not.
 */
final class MeilisearchManagerProjectionTest extends TestCase
{
    private const DOCUMENT_ID = 7;

    /**
     * @var list<array<string, mixed>>
     */
    private array $sentBodies = [];

    public function testAProjectionThatOmitsThePrimaryKeyStillReturnsItsHits(): void
    {
        $results = $this->createManager()->search(Post::class, 'anything', ['attributesToRetrieve' => ['title']]);

        self::assertCount(1, $results->getHits());
        self::assertContainsOnlyInstancesOf(Post::class, $results->getHits());
    }

    public function testThePrimaryKeyIsAddedToAProjectionThatOmitsIt(): void
    {
        $this->createManager()->search(Post::class, 'anything', ['attributesToRetrieve' => ['title']]);

        self::assertSame(['title', 'id'], $this->sentBodies[0]['attributesToRetrieve']);
    }

    public function testAProjectionThatAlreadyNamesThePrimaryKeyIsSentUnchanged(): void
    {
        $results = $this->createManager()->search(Post::class, 'anything', ['attributesToRetrieve' => ['id', 'title']]);

        self::assertSame(['id', 'title'], $this->sentBodies[0]['attributesToRetrieve']);
        self::assertCount(1, $results->getHits());
    }

    public function testASearchWithoutAProjectionSendsNone(): void
    {
        $this->createManager()->search(Post::class, 'anything');

        self::assertArrayNotHasKey('attributesToRetrieve', $this->sentBodies[0]);
    }

    /**
     * `*` already asks for every attribute, so adding the key would narrow nothing and only
     * make the dispatched projection disagree with what the caller wrote.
     */
    public function testAProjectionOfEverythingIsSentUnchanged(): void
    {
        $this->createManager()->search(Post::class, 'anything', ['attributesToRetrieve' => ['*']]);

        self::assertSame(['*'], $this->sentBodies[0]['attributesToRetrieve']);
    }

    public function testMultiSearchAddsTheKeyToEachQueryThatOmitsIt(): void
    {
        $results = $this->createManager()->multiSearch([
            new SearchQuery(Post::class, 'anything', ['attributesToRetrieve' => ['title']]),
        ]);

        self::assertSame(['title', 'id'], $this->sentBodies[0]['queries'][0]['attributesToRetrieve']);
        self::assertCount(1, $results[0]->getHits());
    }

    /**
     * rawSearch() hands back the engine's own response, so the projection is the caller's
     * contract rather than an input to hydration - adding to it would return a field they
     * deliberately projected away.
     */
    public function testRawSearchSendsTheProjectionTheCallerWrote(): void
    {
        $this->createManager()->rawSearch(Post::class, 'anything', ['attributesToRetrieve' => ['title']]);

        self::assertSame(['title'], $this->sentBodies[0]['attributesToRetrieve']);
    }

    /**
     * The one place a caller can tell: getRaw() hands back the engine's own response, and we
     * changed what was asked of it. Stripping the key again would make getRaw() disagree with
     * the request that produced it, which is worse than the extra field.
     */
    public function testTheAddedKeyIsVisibleInTheRawResponse(): void
    {
        $results = $this->createManager()->search(Post::class, 'anything', ['attributesToRetrieve' => ['title']]);

        // Not the key order - that is the engine's own, and here the fixture's.
        self::assertArrayHasKey('id', $results->getRaw()['hits'][0]);
    }

    /**
     * The count disagreeing with the hits was the symptom that made the drop read as a stale
     * index. After the fix a projection can no longer cause it - but a document whose entity is
     * gone still can, and there the disagreement is honest: the index really is behind.
     */
    public function testAHitWhoseEntityIsGoneIsStillDroppedAndStillDisagreesWithTheCount(): void
    {
        $results = $this->createManager(loadable: false)->search(Post::class, 'anything', ['attributesToRetrieve' => ['title']]);

        self::assertSame(['title', 'id'], $this->sentBodies[0]['attributesToRetrieve']);
        self::assertCount(0, $results->getHits());
        self::assertSame(1, $results->getEstimatedTotalHits());
    }

    private function createManager(bool $loadable = true): MeilisearchManager
    {
        $post = new Post();

        $dataProvider = $this->createStub(DataProviderInterface::class);
        $dataProvider->method('loadByIdentifiers')->willReturn($loadable ? [$post] : []);
        $dataProvider->method('getIdentifierValues')->willReturn(['id' => self::DOCUMENT_ID]);
        $dataProvider->method('normalizeIdentifiers')->willReturn(self::DOCUMENT_ID);

        $registry = $this->createStub(DataProviderRegistryInterface::class);
        $registry->method('getDataProvider')->willReturn($dataProvider);

        return new MeilisearchManager(
            $this->createStub(NormalizerInterface::class),
            $this->createEngine(),
            $this->createStub(PropertyAccessorInterface::class),
            $registry,
            [
                'prefix' => 'sf_',
                'nbResults' => 20,
                'batchSize' => 100,
                'indices' => [
                    [
                        'name' => 'posts',
                        'class' => Post::class,
                        'enable_serializer_groups' => false,
                        'serializer_groups' => [],
                        'primary_key' => 'id',
                    ],
                ],
            ],
        );
    }

    private function createEngine(): Engine
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            /** @var array<string, mixed> $body */
            $body = json_decode($options['body'] ?? '[]', true, 512, \JSON_THROW_ON_ERROR);
            $this->sentBodies[] = $body;

            $projections = \is_array($body['queries'] ?? null)
                ? array_map(static fn (array $q): mixed => $q['attributesToRetrieve'] ?? null, $body['queries'])
                : [$body['attributesToRetrieve'] ?? null];

            $results = array_map(fn (mixed $projection): array => $this->responseFor($projection), $projections);

            $payload = \is_array($body['queries'] ?? null) ? ['results' => $results] : $results[0];

            return new MockResponse(json_encode($payload, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        return new Engine(new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient)));
    }

    /**
     * @return array<string, mixed>
     */
    private function responseFor(mixed $projection): array
    {
        $hit = ['id' => self::DOCUMENT_ID, 'title' => 'A post'];

        if (\is_array($projection) && !\in_array('*', $projection, true)) {
            $hit = array_intersect_key($hit, array_flip(array_filter($projection, 'is_string')));
        }

        return [
            'hits' => [$hit],
            'query' => 'anything',
            'processingTimeMs' => 1,
            'limit' => 20,
            'offset' => 0,
            'estimatedTotalHits' => 1,
        ];
    }
}
