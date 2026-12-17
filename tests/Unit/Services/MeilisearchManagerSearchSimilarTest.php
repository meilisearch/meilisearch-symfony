<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\DataProvider\DataProviderInterface;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Exception\NotSearchableException;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Meilisearch\Bundle\Tests\Entity\Comment;
use Meilisearch\Bundle\Tests\Entity\Movie;
use Meilisearch\Client;
use Meilisearch\Contracts\SimilarDocumentsQuery;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class MeilisearchManagerSearchSimilarTest extends TestCase
{
    /**
     * @var list<non-empty-string>
     */
    private array $sentRequests = [];

    /**
     * @var list<array<mixed>>
     */
    private array $sentBodies = [];

    public function testTheClassNamesTheIndexTheNeighboursAreLookedForIn(): void
    {
        $this->createManager()->searchSimilar(Movie::class, new SimilarDocumentsQuery(1, 'manual'));

        self::assertSame(['POST /indexes/app_movies/similar'], $this->sentRequests);
    }

    public function testTheQueryIsSentAsTheClientBuildsIt(): void
    {
        $this->createManager()->searchSimilar(Movie::class, (new SimilarDocumentsQuery('42', 'manual'))
            ->setLimit(5)
            ->setOffset(2)
            ->setFilter(['genre != horror'])
            ->setRetrieveVectors(true)
            ->setRankingScoreThreshold(0.5));

        self::assertSame([
            'id' => '42',
            'embedder' => 'manual',
            'offset' => 2,
            'limit' => 5,
            'filter' => ['genre != horror'],
            'retrieveVectors' => true,
            'rankingScoreThreshold' => 0.5,
        ], $this->sentBodies[0]);
    }

    /**
     * The hits come back as entities, in the order the engine ranked them - not in the order the
     * data provider happened to load them.
     */
    public function testTheHitsAreTheEntitiesTheDocumentsStandFor(): void
    {
        $results = $this->createManager()->searchSimilar(Movie::class, new SimilarDocumentsQuery(1, 'manual'));

        self::assertSame([3, 2], array_map(static fn (Movie $movie): ?int => $movie->getId(), $results->getHits()));
        self::assertSame(2, $results->getHitsCount());
    }

    /**
     * A similar-documents response has no query string of its own, and names the document the
     * neighbours are of instead. SearchResults has a field for the first and not the second, so
     * the id stays reachable through the raw response rather than being dropped.
     */
    public function testTheResponseIsCarriedOverWithTheDocumentIdKeptInTheRaw(): void
    {
        $results = $this->createManager()->searchSimilar(Movie::class, new SimilarDocumentsQuery(1, 'manual'));

        self::assertSame('', $results->getQuery());
        self::assertSame(20, $results->getLimit());
        self::assertSame(0, $results->getOffset());
        self::assertSame(2, $results->getEstimatedTotalHits());
        self::assertSame('1', $results->getRaw()['id']);
    }

    public function testAClassWithNoIndexIsRefusedBeforeAnyRequest(): void
    {
        $this->expectException(NotSearchableException::class);

        try {
            $this->createManager()->searchSimilar(Comment::class, new SimilarDocumentsQuery(1, 'manual'));
        } finally {
            self::assertSame([], $this->sentRequests);
        }
    }

    private function createManager(): MeilisearchManager
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sentRequests[] = $method.' '.parse_url($url, \PHP_URL_PATH);
            $this->sentBodies[] = json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR);

            return new MockResponse(json_encode([
                'hits' => [['id' => 3], ['id' => 2]],
                'id' => '1',
                'processingTimeMs' => 1,
                'limit' => 20,
                'offset' => 0,
                'estimatedTotalHits' => 2,
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        // Loaded out of the engine's order on purpose: the order of the hits has to come from the
        // response, not from the provider.
        $movies = [self::movie(2), self::movie(3)];

        $dataProvider = $this->createStub(DataProviderInterface::class);
        $dataProvider->method('loadByIdentifiers')->willReturn($movies);
        $dataProvider->method('getIdentifierValues')->willReturnCallback(
            static fn (Movie $movie): array => ['id' => $movie->getId()],
        );
        $dataProvider->method('normalizeIdentifiers')->willReturnCallback(
            static fn (array $identifiers): string => (string) $identifiers['id'],
        );

        $registry = $this->createStub(DataProviderRegistryInterface::class);
        $registry->method('getDataProvider')->willReturn($dataProvider);

        return new MeilisearchManager(
            $this->createStub(NormalizerInterface::class),
            new Engine(new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient))),
            $this->createStub(PropertyAccessorInterface::class),
            $registry,
            [
                'prefix' => 'app_',
                'batchSize' => 100,
                'nbResults' => 20,
                'indices' => [
                    [
                        'name' => 'movies',
                        'prefixed_name' => 'app_movies',
                        'class' => Movie::class,
                        'enable_serializer_groups' => false,
                        'serializer_groups' => [],
                        'primary_key' => 'id',
                    ],
                ],
            ],
        );
    }

    private static function movie(int $id): Movie
    {
        $movie = new Movie('a title');

        (new \ReflectionProperty(Movie::class, 'id'))->setValue($movie, $id);

        return $movie;
    }
}
