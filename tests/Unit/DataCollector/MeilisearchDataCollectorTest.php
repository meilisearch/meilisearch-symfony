<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DataCollector;

use Meilisearch\Bundle\DataCollector\MeilisearchDataCollector;
use Meilisearch\Bundle\Debug\TraceableMeilisearchManager;
use Meilisearch\Bundle\Model\SearchResults;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Tests\Entity\Movie;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class MeilisearchDataCollectorTest extends TestCase
{
    public function testItCollectsEveryCallAndTheirTotalTime(): void
    {
        $collector = new MeilisearchDataCollector($this->managerThatSearches(2));

        $collector->collect(new Request(), new Response());

        self::assertSame(2, $collector->getCallCount());
        self::assertGreaterThan(0.0, $collector->getDuration());
        self::assertSame('movies', $collector->getCalls()[0]['indexes'][0]);
        self::assertSame('tron', $collector->getCalls()[0]['query']);
    }

    public function testTheSearchParametersAreCloned(): void
    {
        $collector = new MeilisearchDataCollector($this->managerThatSearches(1));

        $collector->collect(new Request(), new Response());

        // The panel dumps them with profiler_dump, which only takes a cloned Data.
        self::assertSame(10, $collector->getCalls()[0]['params']->seek('limit')?->getValue());
    }

    public function testThePanelIsEmptyUntilTheRequestEnds(): void
    {
        $collector = new MeilisearchDataCollector($this->managerThatSearches(1));

        self::assertSame(0, $collector->getCallCount());
        self::assertSame(0.0, $collector->getDuration());
        self::assertSame([], $collector->getCalls());
    }

    public function testResetEmptiesTheCollectedData(): void
    {
        $collector = new MeilisearchDataCollector($this->managerThatSearches(1));
        $collector->collect(new Request(), new Response());

        $collector->reset();

        self::assertSame(0, $collector->getCallCount());
        self::assertSame([], $collector->getCalls());

        $collector->collect(new Request(), new Response());

        self::assertSame(0, $collector->getCallCount());
        self::assertSame([], $collector->getCalls());
    }

    public function testItIsNamedAfterTheProfilerPanelItFills(): void
    {
        $collector = new MeilisearchDataCollector($this->managerThatSearches(0));

        // The profiler stores a panel under this name, and the ProfilerPass tags the collector
        // with the same one.
        self::assertSame('meilisearch', $collector->getName());
    }

    private function managerThatSearches(int $times): TraceableMeilisearchManager
    {
        $inner = $this->createMock(SearchManagerInterface::class);
        $inner->method('isSearchable')->willReturn(true);
        $inner->method('searchableAs')->willReturn('movies');
        $inner->method('search')->willReturn(new SearchResults([new Movie('Tron')], 'tron', 3));

        $manager = new TraceableMeilisearchManager($inner);

        for ($i = 0; $i < $times; ++$i) {
            $manager->search(Movie::class, 'tron', ['limit' => 10]);
        }

        return $manager;
    }
}
