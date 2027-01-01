<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Debug;

use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\Persistence\ObjectManager;
use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Contracts\SearchQuery;
use Meilisearch\Bundle\Debug\TraceableMeilisearchManager;
use Meilisearch\Bundle\EventListener\DoctrineEventSubscriber;
use Meilisearch\Bundle\Model\SearchResults;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Tests\Entity\Image;
use Meilisearch\Bundle\Tests\Entity\Movie;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Contracts\FacetSearchQuery;
use Meilisearch\Contracts\Task;
use Meilisearch\Search\FacetSearchResult;
use PHPUnit\Framework\TestCase;

final class TraceableMeilisearchManagerTest extends TestCase
{
    public function testItRecordsEachCallWithItsIndexQueryAndTiming(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('search')->willReturn(new SearchResults([new Movie('Tron'), new Movie('Tron: Legacy')], 'tron', 3));

        $manager = new TraceableMeilisearchManager($inner);
        $manager->search(Movie::class, 'tron', ['limit' => 10]);

        $calls = $manager->getCalls();

        self::assertCount(1, $calls);
        self::assertSame('search', $calls[0]['method']);
        self::assertSame(['movies'], $calls[0]['indexes']);
        self::assertSame('tron', $calls[0]['query']);
        self::assertSame(['limit' => 10], $calls[0]['params']);
        self::assertSame('2 hit(s)', $calls[0]['result']);
        self::assertGreaterThan(0.0, $calls[0]['duration']);
    }

    public function testEachCallIsRecordedSeparately(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('search')->willReturn(new SearchResults([], '', 1));
        $inner->method('count')->willReturn(42);

        $manager = new TraceableMeilisearchManager($inner);
        $manager->search(Movie::class);
        $manager->search(Movie::class);
        $manager->count(Movie::class);

        // Keyed by method name an earlier call would be overwritten by the next one of its kind,
        // and a page searching two indexes would report one of them.
        self::assertSame(['search', 'search', 'count'], array_column($manager->getCalls(), 'method'));
        self::assertSame('42', $manager->getCalls()[2]['result']);
    }

    public function testACallThatThrewIsRecordedAndTheExceptionReachesTheCaller(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('delete')->willThrowException(new \RuntimeException('index is gone'));

        $manager = new TraceableMeilisearchManager($inner);

        try {
            $manager->delete(Movie::class);
            self::fail('The decorator swallowed the exception.');
        } catch (\RuntimeException $e) {
            self::assertSame('index is gone', $e->getMessage());
        }

        self::assertSame('threw RuntimeException', $manager->getCalls()[0]['result']);
    }

    public function testTheCallsThatNeverReachMeilisearchAreNotRecorded(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');

        $manager = new TraceableMeilisearchManager($inner);
        $manager->isSearchable(Movie::class);
        $manager->searchableAs(Movie::class);

        self::assertSame([], $manager->getCalls());
    }

    public function testTheConfigurationIsReadWithoutReachingTheEngine(): void
    {
        $configuration = new Collection(['prefix' => 'sf_']);

        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('getConfiguration')->willReturn($configuration);

        $manager = new TraceableMeilisearchManager($inner);

        self::assertSame($configuration, $manager->getConfiguration());
        self::assertSame([], $manager->getCalls());
    }

    public function testAWriteIsRecordedByTheIndexItTouches(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('index')->willReturn([['movies' => $this->task()]]);
        $inner->method('remove')->willReturn(['movies' => [$this->task()]]);

        $manager = new TraceableMeilisearchManager($inner);
        $manager->index(new Movie('Tron'));
        $manager->remove([new Movie('Tron'), new Movie('Tron: Legacy')]);

        $calls = $manager->getCalls();

        self::assertSame(['index', 'remove'], array_column($calls, 'method'));
        self::assertSame(['movies'], $calls[0]['indexes']);
        self::assertSame(['movies'], $calls[1]['indexes']);
        self::assertNull($calls[0]['query']);
        self::assertSame('1 item(s)', $calls[0]['result']);
    }

    public function testAnUpdateStillAsksForTheRemovalOfAnUnindexableEntity(): void
    {
        $movie = new Movie('Tron');

        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->expects(self::once())
            ->method('index')
            ->with($movie, true)
            ->willReturn([['movies' => $this->task()]]);

        // Through the listener, which is what passes the argument the interface does not declare.
        (new DoctrineEventSubscriber(new TraceableMeilisearchManager($inner)))
            ->postUpdate(new LifecycleEventArgs($movie, $this->createMock(ObjectManager::class)));
    }

    public function testIndexingAloneDoesNotAskForARemoval(): void
    {
        $movie = new Movie('Tron');

        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->expects(self::once())
            ->method('index')
            ->willReturnCallback(static function () use ($movie): array {
                self::assertSame($movie, func_get_arg(0));
                self::assertFalse(2 <= \func_num_args() && (bool) func_get_arg(1));

                return [];
            });

        (new TraceableMeilisearchManager($inner))->index($movie);
    }

    public function testATaskIsDescribedByItsNumberAndStatus(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('clear')->willReturn($this->task(7, 'enqueued'));
        $inner->method('deleteByIndexName')->willReturn($this->task(8));

        $manager = new TraceableMeilisearchManager($inner);
        $manager->clear(Movie::class);
        $manager->deleteByIndexName('movies');

        $calls = $manager->getCalls();

        self::assertSame(['clear', 'deleteByIndexName'], array_column($calls, 'method'));
        self::assertSame('task #7, enqueued', $calls[0]['result']);
        // An index name is already what Meilisearch calls it, so it is reported as given.
        self::assertSame(['movies'], $calls[1]['indexes']);
        self::assertSame('task #8, succeeded', $calls[1]['result']);
    }

    public function testAMultiSearchIsRecordedWithEveryIndexItQueried(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturnMap([
            [Movie::class, 'movies'],
            [Post::class, 'posts'],
        ]);
        $inner->method('multiSearch')->willReturn([new SearchResults([], 'tron', 1), new SearchResults([], 'tron', 1)]);

        $manager = new TraceableMeilisearchManager($inner);
        $manager->multiSearch([new SearchQuery(Movie::class, 'tron'), new SearchQuery(Post::class, 'tron')]);

        $calls = $manager->getCalls();

        self::assertSame(['movies', 'posts'], $calls[0]['indexes']);
        self::assertSame('2 item(s)', $calls[0]['result']);
    }

    public function testARawSearchIsDescribedByItsHitCount(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('rawSearch')->willReturn([
            'hits' => [['id' => 1], ['id' => 2]],
            'query' => 'tron',
            'estimatedTotalHits' => 2,
            'processingTimeMs' => 1,
        ]);

        $manager = new TraceableMeilisearchManager($inner);
        $manager->rawSearch(Movie::class, 'tron', ['limit' => 10]);

        $calls = $manager->getCalls();

        self::assertSame('rawSearch', $calls[0]['method']);
        self::assertSame('tron', $calls[0]['query']);
        self::assertSame(['limit' => 10], $calls[0]['params']);
        // Counting the keys of the response body would report its shape, not what it matched.
        self::assertSame('2 hit(s)', $calls[0]['result']);
    }

    public function testAFacetSearchIsRecordedByTheValuesItMatched(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('facetSearch')->willReturn(new FacetSearchResult([
            'facetHits' => [['value' => 'romance', 'count' => 3], ['value' => 'romantic comedy', 'count' => 1]],
            'facetQuery' => 'rom',
            'processingTimeMs' => 1,
        ]));

        $manager = new TraceableMeilisearchManager($inner);
        $manager->facetSearch(Movie::class, (new FacetSearchQuery())->setFacetName('genre')->setFacetQuery('rom'));

        $calls = $manager->getCalls();

        self::assertSame('facetSearch', $calls[0]['method']);
        self::assertSame(['movies'], $calls[0]['indexes']);
        self::assertSame('rom', $calls[0]['query']);
        self::assertSame(['facetName' => 'genre'], $calls[0]['params']);
        self::assertSame('2 facet hit(s)', $calls[0]['result']);
    }

    public function testAnEntityThatIsNotIndexedIsNotNamed(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturnMap([
            [Movie::class, true],
            [Image::class, false],
        ]);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('index')->willReturn([['movies' => $this->task()]]);

        $manager = new TraceableMeilisearchManager($inner);
        $manager->index([new Movie('Tron'), new Image()]);

        self::assertSame(['movies'], $manager->getCalls()[0]['indexes']);
    }

    public function testResetClearsTheRecordedCalls(): void
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('search')->willReturn(new SearchResults([], '', 0));

        $manager = new TraceableMeilisearchManager($inner);
        $manager->search(Movie::class);

        self::assertCount(1, $manager->getCalls());

        $manager->reset();

        self::assertSame([], $manager->getCalls());
    }

    private function task(int $uid = 42, string $status = 'succeeded'): Task
    {
        return Task::fromArray([
            'uid' => $uid,
            'indexUid' => 'movies',
            'status' => $status,
            'type' => 'documentAdditionOrUpdate',
            'enqueuedAt' => '2026-01-01T00:00:00Z',
        ]);
    }

    public function testItRecordsARemoveByCallAndPassesTheFilterThrough(): void
    {
        $task = Task::fromArray([
            'taskUid' => 1,
            'status' => 'enqueued',
            'type' => 'documentDeletion',
            'enqueuedAt' => '2026-12-10T00:00:00Z',
        ]);

        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->expects(self::once())
            ->method('removeBy')
            ->with(Movie::class, ['genre = horror', ['year = 1982', 'year = 2010']])
            ->willReturn($task);

        $manager = new TraceableMeilisearchManager($inner);
        $manager->removeBy(Movie::class, ['genre = horror', ['year = 1982', 'year = 2010']]);

        $calls = $manager->getCalls();

        self::assertCount(1, $calls);
        self::assertSame('removeBy', $calls[0]['method']);
        self::assertSame(['movies'], $calls[0]['indexes']);
    }
}
