<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Post;

final class CountTest extends BaseKernelTestCase
{
    public function testCountIsNotCappedByTheEngineDefaultPageSize(): void
    {
        for ($i = 0; $i < 25; ++$i) {
            $this->entityManager->persist(new Post('Countable probe post '.$i));
        }
        $this->entityManager->flush();
        $this->waitForAllTasks();

        // 25 documents are in the index, which rawSearch confirms once it may page past 20.
        self::assertCount(25, $this->searchManager->rawSearch(Post::class, 'probe', ['limit' => 100])['hits']);
        self::assertSame(25, $this->searchManager->count(Post::class, 'probe'));
    }

    public function testTheCallersPagingParametersDoNotCapTheCount(): void
    {
        for ($i = 0; $i < 25; ++$i) {
            $this->entityManager->persist(new Post('Countable probe post '.$i));
        }
        $this->entityManager->flush();
        $this->waitForAllTasks();

        // A limit says how many hits to return, which is not what a count asks for.
        self::assertSame(25, $this->searchManager->count(Post::class, 'probe', ['limit' => 5]));
    }

    public function testACountStillHonoursTheOtherSearchParameters(): void
    {
        for ($i = 0; $i < 25; ++$i) {
            $this->entityManager->persist(new Post('Countable probe post '.$i));
        }
        $this->entityManager->persist(new Post('Something else entirely'));
        $this->entityManager->flush();
        $this->waitForAllTasks();

        self::assertSame(26, $this->searchManager->count(Post::class, ''));
        self::assertSame(25, $this->searchManager->count(Post::class, 'probe'));
    }
}
