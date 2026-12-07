<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Exception\NotSearchableException;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Meilisearch\Bundle\Tests\Entity\Comment;
use Meilisearch\Bundle\Tests\Entity\Movie;
use Meilisearch\Client;
use Meilisearch\Contracts\FacetSearchQuery;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class MeilisearchManagerFacetSearchTest extends TestCase
{
    /**
     * @var list<non-empty-string>
     */
    private array $sentRequests = [];

    /**
     * @var list<array<mixed>>
     */
    private array $sentBodies = [];

    public function testTheClassNamesTheIndexTheFacetIsSearchedIn(): void
    {
        $this->createManager()->facetSearch(Movie::class, (new FacetSearchQuery())->setFacetName('genre'));

        self::assertSame(['POST /indexes/app_movies/facet-search'], $this->sentRequests);
    }

    public function testTheQueryIsSentAsTheClientBuildsIt(): void
    {
        $this->createManager()->facetSearch(Movie::class, (new FacetSearchQuery())
            ->setFacetName('genre')
            ->setFacetQuery('rom')
            ->setQuery('prince')
            ->setFilter(['genre != horror'])
            ->setMatchingStrategy('all')
            ->setAttributesToSearchOn(['title'])
            ->setExhaustiveFacetsCount(true));

        self::assertSame([
            'facetName' => 'genre',
            'facetQuery' => 'rom',
            'q' => 'prince',
            'filter' => ['genre != horror'],
            'matchingStrategy' => 'all',
            'attributesToSearchOn' => ['title'],
            'exhaustiveFacetsCount' => true,
        ], $this->sentBodies[0]);
    }

    public function testTheClientResultIsReturnedAsItIs(): void
    {
        $result = $this->createManager()->facetSearch(Movie::class, (new FacetSearchQuery())->setFacetName('genre'));

        // Every field the engine answered with, not just the hits: the bundle adds no layer here.
        self::assertSame([
            'facetHits' => [['value' => 'romance', 'count' => 3]],
            'facetQuery' => 'rom',
            'processingTimeMs' => 1,
        ], $result->toArray());
    }

    public function testAClassWithNoIndexIsRefusedBeforeAnyRequest(): void
    {
        $this->expectException(NotSearchableException::class);

        try {
            $this->createManager()->facetSearch(Comment::class, (new FacetSearchQuery())->setFacetName('genre'));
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
                'facetHits' => [['value' => 'romance', 'count' => 3]],
                'facetQuery' => 'rom',
                'processingTimeMs' => 1,
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        return new MeilisearchManager(
            $this->createStub(NormalizerInterface::class),
            new Engine(new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient))),
            $this->createStub(PropertyAccessorInterface::class),
            $this->createStub(DataProviderRegistryInterface::class),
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
}
