<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration\DataProvider;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Actor;
use Meilisearch\Bundle\Tests\Integration\Fixtures\ActorDataProvider;

final class CustomDataProviderTest extends BaseKernelTestCase
{
    /**
     * An index of `type: custom` is hydrated through its own data provider, so a search is the
     * only thing that calls loadByIdentifiers() with what the documents actually carry: a flat
     * list of normalized primary keys. Nothing else in the suite reaches that method.
     */
    public function testSearchHydratesThroughTheCustomDataProvider(): void
    {
        $provider = $this->get(ActorDataProvider::class);
        self::assertInstanceOf(ActorDataProvider::class, $provider);

        $this->searchManager->index($provider->provide(25, 0));
        $this->waitForAllTasks();

        self::assertCount(
            1,
            $this->searchManager->rawSearch(Actor::class, 'Nicholson')['hits'],
            'the engine must hold the document before this test can say anything about hydration',
        );

        $results = $this->searchManager->search(Actor::class, 'Nicholson');

        self::assertCount(1, $results);
        self::assertSame('Jack Nicholson', $results[0]->name);
    }
}
