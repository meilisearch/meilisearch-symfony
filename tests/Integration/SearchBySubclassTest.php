<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\ContentItem;
use Meilisearch\Bundle\Tests\Entity\Podcast;

final class SearchBySubclassTest extends BaseKernelTestCase
{
    public function testSearchingBySubclassResolvesToTheConfiguredIndexOfItsParent(): void
    {
        $this->entityManager->persist(new Article('A searchable article'));
        $this->entityManager->persist(new Podcast('A searchable podcast'));
        $this->entityManager->flush();

        $this->waitForAllTasks();

        // Only the abstract parent is configured as an index, so both the parent and either
        // subclass have to resolve to it rather than raise NotSearchableException.
        foreach ([ContentItem::class, Article::class, Podcast::class] as $className) {
            $this->searchManager->search($className, 'searchable');
        }

        $this->expectNotToPerformAssertions();
    }

    public function testSearchingByParentReturnsEveryClassSharingItsIndex(): void
    {
        $this->entityManager->persist(new Article('A searchable article'));
        $this->entityManager->persist(new Podcast('A searchable podcast'));
        $this->entityManager->flush();

        $this->waitForAllTasks();

        $hits = $this->searchManager->search(ContentItem::class, 'searchable')->getHits();

        self::assertCount(2, $hits);
        self::assertContainsOnlyInstancesOf(ContentItem::class, $hits);
    }

    public function testSearchingBySubclassReturnsOnlyThatSubclass(): void
    {
        $this->entityManager->persist(new Article('A searchable article'));
        $this->entityManager->persist(new Podcast('A searchable podcast'));
        $this->entityManager->flush();

        $this->waitForAllTasks();

        // Both entities share the index configured for ContentItem and both match the query,
        // so the engine returns two hits for either subclass. Only the requested one is kept.
        $articles = $this->searchManager->search(Article::class, 'searchable')->getHits();

        self::assertCount(1, $articles);
        self::assertContainsOnlyInstancesOf(Article::class, $articles);
        self::assertSame('A searchable article', $articles[0]->getTitle());

        $podcasts = $this->searchManager->search(Podcast::class, 'searchable')->getHits();

        self::assertCount(1, $podcasts);
        self::assertContainsOnlyInstancesOf(Podcast::class, $podcasts);
        self::assertSame('A searchable podcast', $podcasts[0]->getTitle());
    }
}
