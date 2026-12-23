<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Meilisearch\Bundle\Contracts\SearchQuery;
use Meilisearch\Bundle\Exception\LogicException;
use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\ClassScopingKernel;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\ContentItem;
use Meilisearch\Bundle\Tests\Entity\Podcast;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Contracts\FacetSearchQuery;
use Meilisearch\Exceptions\ApiException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The scoped half of SearchBySubclassTest: the same ContentItem hierarchy in the same kind of
 * shared index, with class scoping turned on.
 */
final class ClassScopingTest extends BaseKernelTestCase
{
    protected static function getKernelClass(): string
    {
        return ClassScopingKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The filter needs the attribute to be filterable, which only applying the settings does.
        $command = (new Application(self::createKernel()))->find('meilisearch:create');
        (new CommandTester($command))->execute([]);
    }

    public function testTheClassAttributeIsFilterableOnAScopedIndexOnly(): void
    {
        [$scoped, $unscoped] = $this->searchManager->getConfiguration()->get('indices');

        self::assertSame('_meilisearch_class', $scoped['class_scoping_attribute']);
        self::assertSame(['title', '_meilisearch_class'], $scoped['settings']['filterableAttributes']);

        self::assertNull($unscoped['class_scoping_attribute']);
        self::assertSame(['title'], $unscoped['settings']['filterableAttributes']);
    }

    public function testEachDocumentCarriesItsClassHierarchy(): void
    {
        $this->indexOneOfEach();

        $hits = $this->searchManager->rawSearch(Article::class, 'searchable')['hits'];

        self::assertCount(1, $hits);
        self::assertSame([Article::class, ContentItem::class], $hits[0]['_meilisearch_class']);
    }

    public function testSearchingBySubclassReturnsOnlyThatSubclassAndCountsOnlyThatSubclass(): void
    {
        $this->indexOneOfEach();

        $articles = $this->searchManager->search(Article::class, 'searchable');

        self::assertCount(1, $articles->getHits());
        self::assertContainsOnlyInstancesOf(Article::class, $articles->getHits());

        // What the unscoped index cannot do: the engine counted one, not both documents.
        self::assertSame(1, $articles->getEstimatedTotalHits());
        self::assertSame(1, $this->searchManager->count(Article::class, 'searchable'));
    }

    public function testSearchingByTheParentStillReturnsEveryClassSharingItsIndex(): void
    {
        $this->indexOneOfEach();

        $items = $this->searchManager->search(ContentItem::class, 'searchable');

        self::assertCount(2, $items->getHits());
        self::assertSame(2, $items->getEstimatedTotalHits());
        self::assertSame(2, $this->searchManager->count(ContentItem::class, 'searchable'));
    }

    public function testRawSearchIsScopedToo(): void
    {
        $this->indexOneOfEach();

        self::assertCount(1, $this->searchManager->rawSearch(Podcast::class, 'searchable')['hits']);
        self::assertCount(2, $this->searchManager->rawSearch(ContentItem::class, 'searchable')['hits']);
    }

    public function testFacetSearchIsScopedToo(): void
    {
        $this->indexOneOfEach();

        $articles = $this->searchManager->facetSearch(Article::class, (new FacetSearchQuery())->setFacetName('title'));

        self::assertSame([['value' => 'A searchable article', 'count' => 1]], $articles->getFacetHits());

        $items = $this->searchManager->facetSearch(ContentItem::class, (new FacetSearchQuery())->setFacetName('title'));
        $hits = $items->getFacetHits();
        usort($hits, static fn (array $a, array $b): int => $a['value'] <=> $b['value']);

        self::assertSame([
            ['value' => 'A searchable article', 'count' => 1],
            ['value' => 'A searchable podcast', 'count' => 1],
        ], $hits);

        $contradictory = $this->searchManager->facetSearch(
            Article::class,
            (new FacetSearchQuery())
                ->setFacetName('title')
                ->setFilter(['title = "A searchable podcast"']),
        );

        self::assertSame([], $contradictory->getFacetHits());
    }

    public function testMultiSearchScopesEveryQueryByItsOwnClass(): void
    {
        $this->indexOneOfEach();

        [$articles, $podcasts] = $this->searchManager->multiSearch([
            new SearchQuery(Article::class, 'searchable'),
            new SearchQuery(Podcast::class, 'searchable'),
        ]);

        self::assertContainsOnlyInstancesOf(Article::class, $articles->getHits());
        self::assertSame(1, $articles->getEstimatedTotalHits());

        self::assertContainsOnlyInstancesOf(Podcast::class, $podcasts->getHits());
        self::assertSame(1, $podcasts->getEstimatedTotalHits());
    }

    public function testAFilterOfTheCallerIsNarrowedRatherThanReplaced(): void
    {
        $this->indexOneOfEach();

        foreach ([
            'string' => 'title = "A searchable podcast"',
            'array' => ['title = "A searchable podcast"'],
        ] as $shape => $filter) {
            // The caller asks for the podcast, the scope asks for an article: nothing matches both.
            self::assertCount(
                0,
                $this->searchManager->search(Article::class, '', ['filter' => $filter])->getHits(),
                \sprintf('a %s filter must be kept, not replaced by the class scope', $shape),
            );

            self::assertCount(1, $this->searchManager->search(Podcast::class, '', ['filter' => $filter])->getHits());
        }
    }

    public function testClearRemovesOnlyTheDocumentsOfItsOwnClass(): void
    {
        $this->indexOneOfEach();

        $this->searchManager->clear(Article::class);
        $this->waitForAllTasks();

        self::assertSame(0, $this->searchManager->count(Article::class, 'searchable'));
        self::assertSame(1, $this->searchManager->count(Podcast::class, 'searchable'));
    }

    public function testClearingTheClassTheIndexWasConfiguredForEmptiesItWhole(): void
    {
        $this->indexOneOfEach();

        $this->searchManager->clear(ContentItem::class);
        $this->waitForAllTasks();

        self::assertSame(0, $this->searchManager->count(ContentItem::class, 'searchable'));
    }

    public function testDeletingAnIndexSharedWithSiblingsIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('it is shared with the other subclasses of');

        $this->searchManager->delete(Article::class);
    }

    public function testDeletingTheIndexOfTheClassItWasConfiguredForIsAllowed(): void
    {
        $this->indexOneOfEach();

        $this->searchManager->delete(ContentItem::class);
        $this->waitForAllTasks();

        // Asking for the index by name rather than scanning getIndexes(), which answers one
        // page of twenty: an index listed after that page would read as deleted.
        try {
            $this->client->getRawIndex($this->getPrefix().'scoped_content');
            self::fail('the index was not deleted');
        } catch (ApiException $e) {
            self::assertSame('index_not_found', $e->errorCode);
        }
    }

    /**
     * End to end on a real shared index: the edit carries no filter of its own, and still only
     * the article is rewritten. Without the class filter the function would reach every document
     * in the index, the podcast included.
     *
     * A context is passed because the task is waited on - see `UpdateByFunctionTest` for why a
     * contextless edit cannot be read back with the current client.
     */
    public function testUpdateByFunctionEditsOnlyItsOwnClassOfASharedIndex(): void
    {
        $this->enableExperimentalFeature('editDocumentsByFunction');
        $this->indexOneOfEach();

        $this->searchManager->updateByFunction(
            Article::class,
            'doc.title = context.title',
            ['context' => ['title' => 'edited in place']],
        )->wait();

        self::assertSame(
            ['edited in place'],
            array_column($this->searchManager->rawSearch(Article::class, '')['hits'], 'title'),
        );
        self::assertSame(
            ['A searchable podcast'],
            array_column($this->searchManager->rawSearch(Podcast::class, '')['hits'], 'title'),
        );
    }

    public function testAnIndexThatOptedOutBehavesExactlyAsItDoesToday(): void
    {
        $this->entityManager->persist(new Post('A searchable post'));
        $this->entityManager->flush();
        $this->waitForAllTasks();

        $hits = $this->searchManager->rawSearch(Post::class, 'searchable')['hits'];

        self::assertCount(1, $hits);
        self::assertArrayNotHasKey('_meilisearch_class', $hits[0]);
    }

    private function indexOneOfEach(): void
    {
        $this->entityManager->persist(new Article('A searchable article'));
        $this->entityManager->persist(new Podcast('A searchable podcast'));
        $this->entityManager->flush();

        $this->waitForAllTasks();
    }
}
