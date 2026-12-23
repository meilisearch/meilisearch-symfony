<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Doctrine\ORM\Events;
use Meilisearch\Bundle\EventListener\DoctrineEventSubscriber;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Post;

/**
 * What the flush hands to the search manager, rather than what reaches Meilisearch: the point of
 * the change is the number of calls and how the entities are grouped into them.
 *
 * @phpstan-type Call array{entities: list<object>, removeUnindexable: bool}
 */
final class BatchedIndexingTest extends BaseKernelTestCase
{
    /**
     * @var list<Call>
     */
    private array $calls = [];

    public function testAFlushIndexesEveryPersistedEntityInOneCall(): void
    {
        $this->listen();

        for ($i = 0; $i < 5; ++$i) {
            $this->entityManager->persist(new Post());
        }

        $this->entityManager->flush();

        self::assertCount(1, $this->calls, 'five entities, one call');
        self::assertCount(5, $this->calls[0]['entities']);
        self::assertFalse($this->calls[0]['removeUnindexable']);
    }

    public function testPersistsAndUpdatesAreHandedOverSeparately(): void
    {
        $this->entityManager->persist($existing = new Post());
        $this->entityManager->flush();

        $this->listen();

        $existing->setTitle('Changed');
        $this->entityManager->persist(new Post());
        $this->entityManager->flush();

        // Only an update can take an entity that has stopped qualifying back out of its index, so
        // the two cannot be merged into one call: the persisted entity would be searched for in an
        // index it was never in.
        self::assertCount(2, $this->calls);

        $persists = array_values(array_filter($this->calls, static fn (array $call): bool => !$call['removeUnindexable']));
        $updates = array_values(array_filter($this->calls, static fn (array $call): bool => $call['removeUnindexable']));

        self::assertCount(1, $persists);
        self::assertCount(1, $updates);
        self::assertSame([$existing], $updates[0]['entities']);
    }

    public function testNothingIsIndexedWhenTheFlushChangedNothing(): void
    {
        $this->listen();

        $this->entityManager->flush();

        self::assertSame([], $this->calls);
    }

    public function testASecondFlushDoesNotIndexTheFirstOnesEntitiesAgain(): void
    {
        $this->listen();

        $this->entityManager->persist(new Post());
        $this->entityManager->flush();
        $this->entityManager->flush();

        self::assertCount(1, $this->calls);
    }

    private function listen(): void
    {
        $searchManager = $this->createMock(SearchManagerInterface::class);
        $searchManager->method('index')->willReturnCallback(function (object|array $searchable, bool ...$rest): array {
            $this->calls[] = [
                'entities' => \is_array($searchable) ? array_values($searchable) : [$searchable],
                'removeUnindexable' => $rest[0] ?? false,
            ];

            return [];
        });

        $this->entityManager->getEventManager()->addEventListener(
            [Events::postPersist, Events::postUpdate, Events::postFlush, Events::onClear],
            new DoctrineEventSubscriber($searchManager),
        );
    }
}
