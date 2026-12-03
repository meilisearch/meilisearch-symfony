<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\ContentAggregator;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Bundle\Tests\Entity\Tag;

final class AggregatorSearchTest extends BaseKernelTestCase
{
    public function testSearchOnAnAggregatorIndexReturnsTheEntityEachDocumentStandsFor(): void
    {
        $this->entityManager->persist(new Post('Aggregated probe post'));
        $this->entityManager->flush();
        $this->waitForAllTasks();

        self::assertSame(1, $this->searchManager->count(ContentAggregator::class, 'probe'));
        self::assertCount(1, $this->searchManager->rawSearch(ContentAggregator::class, 'probe')['hits']);

        $hits = $this->searchManager->search(ContentAggregator::class, 'probe')->getHits();

        self::assertCount(1, $hits);
        self::assertInstanceOf(Post::class, $hits[0]);
        self::assertSame('Aggregated probe post', $hits[0]->getTitle());
    }

    /**
     * The engine ranks every class an aggregator wraps in one list, so hydrating a hit through
     * the provider of its own class has to leave that order alone.
     */
    public function testSearchOnAnAggregatorIndexHydratesEveryClassItWrapsInRelevanceOrder(): void
    {
        // Every document scores the same, so the engine returns them in the order they were
        // written. Alternating the two classes here is what makes the order assertion below
        // able to fail: hydrating class by class would reorder these hits.
        // A tag's id is its own and cannot collide with the posts'.
        $this->entityManager->persist(new Post('Test post one'));
        $this->entityManager->persist(new Tag(91, 'Test tag one'));
        $this->entityManager->persist(new Post('Test post two'));
        $this->entityManager->persist(new Tag(92, 'Test tag two'));
        $this->entityManager->flush();
        $this->waitForAllTasks();

        $raw = $this->searchManager->rawSearch(ContentAggregator::class, 'test');
        $hits = $this->searchManager->search(ContentAggregator::class, 'test')->getHits();

        self::assertCount(4, $raw['hits']);
        self::assertCount(4, $hits);

        self::assertEqualsCanonicalizing(
            [Post::class, Post::class, Tag::class, Tag::class],
            array_map(static fn (Post|Tag $hit): string => $hit::class, $hits),
        );

        self::assertSame(
            array_map(static fn (array $hit): string => (string) $hit['objectID'], $raw['hits']),
            array_map(static fn (Post|Tag $hit): string => (string) $hit->getId(), $hits),
        );
    }
}
