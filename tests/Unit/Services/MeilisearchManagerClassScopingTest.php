<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\Contracts\SearchQuery;
use Meilisearch\Bundle\DataProvider\DataProviderInterface;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Exception\LogicException;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\ContentAggregator;
use Meilisearch\Bundle\Tests\Entity\ContentItem;
use Meilisearch\Bundle\Tests\Entity\Podcast;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Bundle\Tests\Entity\Publishable;
use Meilisearch\Client;
use Meilisearch\Contracts\FacetSearchQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * What a class scoped manager asks the engine for, read off the wire.
 */
final class MeilisearchManagerClassScopingTest extends TestCase
{
    private const ARTICLE_FILTER = '_meilisearch_class = "Meilisearch\\\\Bundle\\\\Tests\\\\Entity\\\\Article"';

    /**
     * @var list<non-empty-string>
     */
    private array $sentRequests = [];

    /**
     * @var list<array<mixed>>
     */
    private array $sentBodies = [];

    public function testAFullyQualifiedClassNameReachesTheEngineWithItsBackslashesEscaped(): void
    {
        $this->createManager()->search(Article::class, 'anything');

        // A filter value is a quoted string, so every backslash of the FQCN - and there is one
        // per namespace separator - has to arrive doubled or the engine rejects the filter.
        self::assertSame(
            '_meilisearch_class = "Meilisearch\\\\Bundle\\\\Tests\\\\Entity\\\\Article"',
            $this->sentBodies[0]['filter'],
        );
        self::assertStringNotContainsString('\\\\\\\\', $this->sentBodies[0]['filter']);
    }

    public function testAnUnscopedIndexIsAskedForNoFilterAtAll(): void
    {
        $this->createManager()->search(Post::class, 'anything');

        self::assertArrayNotHasKey('filter', $this->sentBodies[0]);
    }

    /**
     * @param array<mixed> $searchParams
     */
    #[DataProvider('provideCallerFilters')]
    public function testTheFilterOfTheCallerIsNarrowedRatherThanReplaced(array $searchParams, string|array $expected): void
    {
        $this->createManager()->search(Article::class, 'anything', $searchParams);

        self::assertSame($expected, $this->sentBodies[0]['filter']);
    }

    /**
     * @return iterable<string, array{array<mixed>, string|array<mixed>}>
     */
    public static function provideCallerFilters(): iterable
    {
        yield 'no filter' => [[], self::ARTICLE_FILTER];
        yield 'null filter' => [['filter' => null], self::ARTICLE_FILTER];
        yield 'empty string filter' => [['filter' => ''], self::ARTICLE_FILTER];
        yield 'empty array filter' => [['filter' => []], self::ARTICLE_FILTER];

        // Parenthesised, so that an OR in the caller's filter keeps binding tighter than the AND.
        yield 'string filter' => [
            ['filter' => 'genre = pop OR genre = rock'],
            '(genre = pop OR genre = rock) AND '.self::ARTICLE_FILTER,
        ];

        // Meilisearch reads the outer array as a conjunction, so appending to it is the AND.
        yield 'array filter' => [
            ['filter' => ['genre = pop', ['a = 1', 'b = 2']]],
            ['genre = pop', ['a = 1', 'b = 2'], self::ARTICLE_FILTER],
        ];
    }

    public function testRawSearchAndCountAreScopedAsWell(): void
    {
        $manager = $this->createManager();

        $manager->rawSearch(Article::class, 'anything');
        $manager->count(Article::class, 'anything');

        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[0]['filter']);
        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[1]['filter']);
    }

    public function testFacetSearchIsScopedAndLeavesUnscopedIndexUntouched(): void
    {
        $manager = $this->createManager();

        $manager->facetSearch(Article::class, (new FacetSearchQuery())->setFacetName('title'));
        $manager->facetSearch(Post::class, (new FacetSearchQuery())->setFacetName('title'));

        self::assertSame([self::ARTICLE_FILTER], $this->sentBodies[0]['filter']);
        self::assertArrayNotHasKey('filter', $this->sentBodies[1]);
    }

    /**
     * @param list<non-empty-string|list<non-empty-string>>|null $callerFilter
     * @param list<non-empty-string|list<non-empty-string>>      $expected
     */
    #[DataProvider('provideCallerFacetFilters')]
    public function testFacetSearchPreservesCallerFiltersWithoutMutatingTheQuery(?array $callerFilter, array $expected): void
    {
        $query = (new FacetSearchQuery())->setFacetName('title');

        if (null !== $callerFilter) {
            $query->setFilter($callerFilter);
        }

        $before = $query->toArray();

        $this->createManager()->facetSearch(Article::class, $query);

        self::assertSame($expected, $this->sentBodies[0]['filter']);
        self::assertSame($before, $query->toArray());
    }

    /**
     * @return iterable<string, array{list<non-empty-string|list<non-empty-string>>|null, list<non-empty-string|list<non-empty-string>>}>
     */
    public static function provideCallerFacetFilters(): iterable
    {
        yield 'no filter' => [null, [self::ARTICLE_FILTER]];
        yield 'empty filter' => [[], [self::ARTICLE_FILTER]];

        // Meilisearch reads the outer array as a conjunction, so appending to it narrows the OR group.
        yield 'existing filter with nested OR' => [
            ['genre = pop', ['a = 1', 'b = 2']],
            ['genre = pop', ['a = 1', 'b = 2'], self::ARTICLE_FILTER],
        ];
    }

    public function testEveryMultiSearchQueryIsScopedByItsOwnClass(): void
    {
        $this->createManager()->multiSearch([
            new SearchQuery(Article::class, 'first'),
            new SearchQuery(Podcast::class, 'second'),
            new SearchQuery(Post::class, 'third'),
        ]);

        $queries = $this->sentBodies[0]['queries'];

        self::assertSame(self::ARTICLE_FILTER, $queries[0]['filter']);
        self::assertSame('_meilisearch_class = "Meilisearch\\\\Bundle\\\\Tests\\\\Entity\\\\Podcast"', $queries[1]['filter']);
        self::assertArrayNotHasKey('filter', $queries[2]);
    }

    public function testClearingAScopedClassDeletesItsDocumentsInsteadOfEmptyingTheIndex(): void
    {
        $this->createManager()->clear(Article::class);

        self::assertSame(['POST /indexes/app_content/documents/delete'], $this->sentRequests);
        self::assertSame(['filter' => self::ARTICLE_FILTER], $this->sentBodies[0]);
    }

    public function testClearingTheClassAnIndexWasConfiguredForStillEmptiesIt(): void
    {
        // Every document of the index carries ContentItem in its hierarchy, so a filter would
        // match them all: emptying the index is the same answer and one request cheaper.
        $this->createManager()->clear(ContentItem::class);

        self::assertSame(['DELETE /indexes/app_content/documents'], $this->sentRequests);
    }

    public function testClearingAnUnscopedClassStillEmptiesTheWholeIndex(): void
    {
        $this->createManager()->clear(Post::class);

        self::assertSame(['DELETE /indexes/app_posts/documents'], $this->sentRequests);
    }

    /**
     * The one that matters: leaving the filter out edits EVERY document of the index, measured
     * against the engine, so on a shared index the class filter has to be ADDED rather than
     * left out - the opposite of removeBy(), where a filter is always given.
     */
    public function testUpdateByFunctionNarrowsAnAbsentFilterToTheClass(): void
    {
        $this->createManager()->updateByFunction(Article::class, 'doc.views = doc.views + 1');

        self::assertSame(['POST /indexes/app_content/documents/edit'], $this->sentRequests);
        self::assertSame('doc.views = doc.views + 1', $this->sentBodies[0]['function']);
        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[0]['filter'] ?? null);
    }

    /**
     * `filter: null` edits every document exactly as leaving the key out does, so it is narrowed
     * rather than read as a filter the caller already gave.
     */
    public function testUpdateByFunctionNarrowsANullFilterToo(): void
    {
        $this->createManager()->updateByFunction(Article::class, 'doc.a = 1', ['filter' => null]);

        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[0]['filter'] ?? null);
    }

    public function testUpdateByFunctionNarrowsTheCallersFilterRatherThanReplacingIt(): void
    {
        $this->createManager()->updateByFunction(Article::class, 'doc.a = 1', ['filter' => 'title = "x"']);

        self::assertSame('(title = "x") AND '.self::ARTICLE_FILTER, $this->sentBodies[0]['filter'] ?? null);
    }

    public function testUpdateByFunctionAppendsToAnArrayFilter(): void
    {
        $this->createManager()->updateByFunction(Article::class, 'doc.a = 1', ['filter' => ['title = "x"']]);

        self::assertSame(['title = "x"', self::ARTICLE_FILTER], $this->sentBodies[0]['filter'] ?? null);
    }

    /**
     * A blank filter is refused by the engine, scoped index or not. Narrowing it would turn the
     * mistake into an edit of every document of the class, so it is passed through as it is.
     */
    public function testUpdateByFunctionLeavesABlankFilterForTheEngineToRefuse(): void
    {
        $this->createManager()->updateByFunction(Article::class, 'doc.a = 1', ['filter' => '']);

        self::assertSame('', $this->sentBodies[0]['filter'] ?? null);
    }

    public function testUpdateByFunctionKeepsTheContextWhileNarrowingTheFilter(): void
    {
        $this->createManager()->updateByFunction(Article::class, 'doc.a = context.v', ['context' => ['v' => 2]]);

        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[0]['filter'] ?? null);
        self::assertSame(['v' => 2], $this->sentBodies[0]['context'] ?? null);
    }

    /**
     * The configured class owns every document of its index, so there is nothing to narrow - and
     * unlike a filter, no filter also reaches documents indexed before scoping was turned on.
     */
    public function testUpdateByFunctionOnTheClassTheIndexWasConfiguredForIsNotNarrowed(): void
    {
        $this->createManager()->updateByFunction(ContentItem::class, 'doc.a = 1');

        self::assertSame(['POST /indexes/app_content/documents/edit'], $this->sentRequests);
        self::assertArrayNotHasKey('filter', $this->sentBodies[0]);
    }

    public function testUpdateByFunctionOnAnUnscopedIndexIsUntouched(): void
    {
        $this->createManager()->updateByFunction(Post::class, 'doc.a = 1');

        self::assertSame(['POST /indexes/app_posts/documents/edit'], $this->sentRequests);
        self::assertArrayNotHasKey('filter', $this->sentBodies[0]);
    }

    public function testDeletingAnIndexSharedWithSiblingsIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot delete the index of "'.Article::class.'"');

        $this->createManager()->delete(Article::class);
    }

    public function testDeletingTheIndexOfTheClassItWasConfiguredForIsAllowed(): void
    {
        $this->createManager()->delete(ContentItem::class);

        self::assertSame(['DELETE /indexes/app_content'], $this->sentRequests);
    }

    public function testDeletingByASubclassOfAnUnscopedIndexIsUntouched(): void
    {
        // Post is the only class of its index, but the guard is the scope and not the hierarchy:
        // an index that opted out keeps answering delete() the way it does today.
        $this->createManager()->delete(Post::class);

        self::assertSame(['DELETE /indexes/app_posts'], $this->sentRequests);
    }

    public function testAnAggregatorHandedOverAlreadyBuiltIsScopedByTheEntityInsideIt(): void
    {
        $manager = $this->createManager([$this->index('aggregated', ContentAggregator::class, '_meilisearch_class')]);

        $manager->index(new ContentAggregator(new Post('A post'), ['id' => 7], 'id'));

        // Not the wrapper's own hierarchy: classFilter() asks an aggregator index for the
        // classes it aggregates, so a document carrying ContentAggregator matches nothing.
        self::assertSame(
            [Post::class, Publishable::class],
            $this->sentBodies[0][0]['_meilisearch_class'] ?? null,
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function sharedIndexInputOrders(): iterable
    {
        yield 'the unscoped entity first' => [false];
        yield 'the scoped entity first' => [true];
    }

    #[DataProvider('sharedIndexInputOrders')]
    public function testTwoConfigurationsSharingAnIndexNameKeepTheirOwnScoping(bool $scopedFirst): void
    {
        // Whichever entity arrives first decides the configuration the batch carries, so the
        // scoping is read off each document and the answer is the same from either end.
        $manager = $this->createManager([
            $this->index('shared', Post::class, null),
            $this->index('shared', Article::class, '_meilisearch_class'),
        ]);

        $post = new Post('A post');
        $article = new Article('An article');

        $manager->index($scopedFirst ? [$article, $post] : [$post, $article]);

        $documents = [];
        foreach ($this->sentBodies as $body) {
            foreach (array_is_list($body) ? $body : [] as $document) {
                $documents[$document['id']] = $document;
            }
        }

        ksort($documents);

        self::assertSame([1, 2], array_keys($documents), 'one document each, under its own identifier');
        self::assertArrayNotHasKey('_meilisearch_class', $documents[1]);
        self::assertSame([Article::class, ContentItem::class], $documents[2]['_meilisearch_class'] ?? null);
    }

    public function testAnIndexConfiguredForAnInterfaceMatchesTheDocumentsImplementingIt(): void
    {
        // getIndicesForEntity() accepts a Post for an index configured for an interface it
        // implements, so the filter asks for that interface: a hierarchy of classes alone
        // names nothing the filter can match, and the search returns none of them.
        $manager = $this->createManager([$this->index('publishable', Publishable::class, '_meilisearch_class')]);

        $manager->index(new Post('A post'));
        $manager->search(Publishable::class, 'anything');

        self::assertSame([Post::class, Publishable::class], $this->sentBodies[0][0]['_meilisearch_class'] ?? null);
        self::assertSame(
            '_meilisearch_class = "Meilisearch\\\\Bundle\\\\Tests\\\\Entity\\\\Publishable"',
            $this->sentBodies[1]['filter'],
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function sharedIndexConfigurationOrders(): iterable
    {
        yield 'the scoped configuration first' => [true];
        yield 'the unscoped configuration first' => [false];
    }

    #[DataProvider('sharedIndexConfigurationOrders')]
    public function testADocumentMatchedByTwoConfigurationsOfOneIndexIsWrittenOnceAndKeepsItsClass(bool $scopedFirst): void
    {
        // An Article matches both: ContentItem's configuration scopes the shared index, and
        // Article's own opts out. addDocuments() replaces the whole document, so a second
        // write strips the class the first one stored, and the order of "indices" decides it.
        $scoped = $this->index('shared', ContentItem::class, '_meilisearch_class');
        $unscoped = $this->index('shared', Article::class, null);

        $manager = $this->createManager($scopedFirst ? [$scoped, $unscoped] : [$unscoped, $scoped]);

        $manager->index(new Article('An article'));

        self::assertSame(['POST /indexes/app_shared/documents'], $this->sentRequests);

        $documents = $this->sentBodies[array_key_last($this->sentBodies)];

        self::assertCount(1, $documents, 'one document, not one per configuration');
        self::assertSame([Article::class, ContentItem::class], $documents[0]['_meilisearch_class'] ?? null);
    }

    #[DataProvider('sharedIndexConfigurationOrders')]
    public function testAnAggregatorWritingTheDocumentOfAScopedEntityCarriesItsClassToo(bool $scopedFirst): void
    {
        // A Post reaches the shared index twice: as itself, and wrapped in the aggregator that
        // lists it. Both writes carry the identifier of the same Post, so they are one document,
        // and a batch size of one splits them into two requests - the last of which decides what
        // the document is left holding.
        $scoped = $this->index('shared', Post::class, '_meilisearch_class');
        $unscoped = $this->index('shared', ContentAggregator::class, null);

        $manager = $this->createManager($scopedFirst ? [$scoped, $unscoped] : [$unscoped, $scoped], 1);

        $manager->index(new Post('A post'));

        self::assertSame(
            ['POST /indexes/app_shared/documents', 'POST /indexes/app_shared/documents'],
            $this->sentRequests,
        );

        $written = array_merge(...$this->sentBodies);

        self::assertSame(
            ['1', '1'],
            array_map(static fn (array $document): string => (string) $document['id'], $written),
            'both writes address one document',
        );

        foreach ($written as $position => $document) {
            self::assertSame(
                [Post::class, Publishable::class],
                $document['_meilisearch_class'] ?? null,
                \sprintf('write %d', $position + 1),
            );
        }
    }

    public function testALeadingNamespaceSeparatorIsNotPartOfAFilterValue(): void
    {
        // PHP reads "\Foo\Bar" and "Foo\Bar" as one class, so both reach the filter - but the
        // hierarchy stored on a document never carries the leading separator, and a value that
        // does matches nothing.
        $this->createManager()->rawSearch('\\'.Article::class, 'anything');

        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[0]['filter']);
    }

    /**
     * @param non-empty-string|non-empty-list<non-empty-string|non-empty-list<non-empty-string>> $filter
     * @param non-empty-list<non-empty-string|non-empty-list<non-empty-string>>                  $expected
     */
    #[DataProvider('provideRemoveByScopedFilters')]
    public function testRemovingByFilterOnAScopedClassScopesTheFilterToThatClass(string|array $filter, array $expected): void
    {
        $this->createManager()->removeBy(Article::class, $filter);

        self::assertSame(['POST /indexes/app_content/documents/delete'], $this->sentRequests);
        self::assertSame(['filter' => $expected], $this->sentBodies[0]);
    }

    /**
     * @return iterable<string, array{non-empty-string|non-empty-list<non-empty-string|non-empty-list<non-empty-string>>, non-empty-list<non-empty-string|non-empty-list<non-empty-string>>}>
     */
    public static function provideRemoveByScopedFilters(): iterable
    {
        yield 'string filter' => [
            'title = "a"',
            [self::ARTICLE_FILTER, 'title = "a"'],
        ];

        yield 'array filter' => [
            ['title = "a"', ['b = 1', 'c = 2']],
            [self::ARTICLE_FILTER, 'title = "a"', ['b = 1', 'c = 2']],
        ];

        yield 'array filter with blank and non-blank operands' => [
            ['   ', 'title = "a"'],
            [self::ARTICLE_FILTER, '   ', 'title = "a"'],
        ];

        yield 'string filter containing unicode whitespace' => [
            "title = \"\u{00A0}\"",
            [self::ARTICLE_FILTER, "title = \"\u{00A0}\""],
        ];
    }

    /**
     * @param string|array<mixed> $filter
     */
    #[DataProvider('provideEmptyRemoveByFilters')]
    public function testRemovingByAnEmptyFilterOnAScopedClassDoesNotPrependTheClassFilter(string|array $filter): void
    {
        $this->createManager()->removeBy(Article::class, $filter);

        self::assertSame(['filter' => $filter], $this->sentBodies[0]);
    }

    /**
     * @return iterable<string, array{string|array<mixed>}>
     */
    public static function provideEmptyRemoveByFilters(): iterable
    {
        yield 'empty array' => [[]];
        yield 'empty string' => [''];
        yield 'whitespace string' => ['   '];
        yield 'whitespace array' => [['   ']];
        yield 'nested blank array' => [[['   '], '']];
        yield 'nested empty and whitespace array' => [[[], ' ']];
        yield 'unicode whitespace string' => ["\u{00A0}"];
        yield 'unicode whitespace array' => [["\u{00A0}"]];
        yield 'nested unicode blank array' => [[["\u{00A0}"], '']];
    }

    public function testRemovingByFilterOnTheClassAnIndexWasConfiguredForLeavesTheFilterUntouched(): void
    {
        $this->createManager()->removeBy(ContentItem::class, 'title = "a"');

        self::assertSame(['POST /indexes/app_content/documents/delete'], $this->sentRequests);
        self::assertSame(['filter' => 'title = "a"'], $this->sentBodies[0]);
    }

    public function testRemovingByFilterOnAnUnscopedClassLeavesTheFilterUntouched(): void
    {
        $this->createManager()->removeBy(Post::class, 'title = "a"');

        self::assertSame(['POST /indexes/app_posts/documents/delete'], $this->sentRequests);
        self::assertSame(['filter' => 'title = "a"'], $this->sentBodies[0]);
    }

    /**
     * @param list<array<string, mixed>>|null $indices
     */
    private function createManager(?array $indices = null, int $batchSize = 100): MeilisearchManager
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $this->sentRequests[] = $method.' '.$path;
            $body = $options['body'];
            $this->sentBodies[] = '' === $body ? [] : json_decode($body, true, 512, \JSON_THROW_ON_ERROR);

            $payload = match (true) {
                str_ends_with($path, '/multi-search') => ['results' => array_map(
                    static fn (array $query): array => self::searchResponse($query['indexUid'], $query),
                    $this->sentBodies[array_key_last($this->sentBodies)]['queries'],
                )],
                str_ends_with($path, '/facet-search') => [
                    'facetHits' => [],
                    'facetQuery' => null,
                    'processingTimeMs' => 1,
                ],
                str_ends_with($path, '/search') => self::searchResponse('app_content', $this->sentBodies[array_key_last($this->sentBodies)]),
                default => [
                    'taskUid' => 1,
                    'indexUid' => 'app_content',
                    'status' => 'enqueued',
                    'type' => 'indexDeletion',
                    'enqueuedAt' => '2026-01-01T00:00:00Z',
                ],
            };

            return new MockResponse(json_encode($payload, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $provider = $this->createStub(DataProviderInterface::class);
        $provider->method('getIdentifierValues')->willReturnCallback(
            static fn (object $object): array => ['id' => $object instanceof Post ? 1 : 2]
        );
        $provider->method('normalizeIdentifiers')->willReturnCallback(
            static fn (array $identifiers): int => $identifiers['id']
        );

        $registry = $this->createStub(DataProviderRegistryInterface::class);
        $registry->method('getDataProvider')->willReturn($provider);

        $normalizer = $this->createStub(NormalizerInterface::class);
        $normalizer->method('normalize')->willReturn(['title' => 'A document']);

        return new MeilisearchManager(
            $normalizer,
            new Engine(new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient))),
            $this->createStub(PropertyAccessorInterface::class),
            $registry,
            [
                'prefix' => 'app_',
                'batchSize' => $batchSize,
                'nbResults' => 20,
                'indices' => $indices ?? [
                    $this->index('content', ContentItem::class, '_meilisearch_class'),
                    $this->index('posts', Post::class, null),
                ],
            ],
        );
    }

    /**
     * Meilisearch answers a search carrying `page` or `hitsPerPage` with `totalHits`, and an
     * offset/limit search with `estimatedTotalHits`; `Engine::count()` asks for `hitsPerPage => 0`.
     *
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private static function searchResponse(string $indexUid, array $query = []): array
    {
        $response = [
            'indexUid' => $indexUid,
            'hits' => [],
            'query' => '',
            'processingTimeMs' => 1,
        ];

        if (isset($query['page']) || isset($query['hitsPerPage'])) {
            return $response + [
                'page' => $query['page'] ?? 1,
                'hitsPerPage' => $query['hitsPerPage'] ?? 20,
                'totalHits' => 0,
                'totalPages' => 0,
            ];
        }

        return $response + [
            'limit' => 20,
            'offset' => 0,
            'estimatedTotalHits' => 0,
        ];
    }

    /**
     * @param class-string          $class
     * @param non-empty-string|null $classAttribute
     *
     * @return array<string, mixed>
     */
    private function index(string $name, string $class, ?string $classAttribute): array
    {
        return [
            'name' => $name,
            'prefixed_name' => 'app_'.$name,
            'class' => $class,
            'index_if' => null,
            'enable_serializer_groups' => false,
            'serializer_groups' => [],
            'primary_key' => 'id',
            'class_scoping_attribute' => $classAttribute,
        ];
    }
}
