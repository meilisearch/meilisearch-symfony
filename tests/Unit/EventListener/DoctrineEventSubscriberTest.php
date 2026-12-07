<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\EventListener;

use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\Persistence\ObjectManager;
use Meilisearch\Bundle\EventListener\DoctrineEventSubscriber;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Tests\Entity\Post;
use PHPUnit\Framework\TestCase;

/**
 * Only an update may ask for the removal of an entity that stopped qualifying for its
 * index, so the two lifecycle events must not call the search manager the same way.
 */
final class DoctrineEventSubscriberTest extends TestCase
{
    /**
     * The arguments of every index() call the subscriber made.
     *
     * @var list<array<int, mixed>>
     */
    private array $indexCalls = [];

    public function testAPersistDoesNotAskForRemoval(): void
    {
        $post = new Post('A new post');

        $this->createSubscriber()->postPersist($this->createEventArgs($post));

        self::assertSame([[$post]], $this->indexCalls, 'a persist has nothing in the index to remove');
    }

    public function testAnUpdateAsksForRemoval(): void
    {
        $post = new Post('An updated post');

        $this->createSubscriber()->postUpdate($this->createEventArgs($post));

        self::assertSame([[$post, true]], $this->indexCalls);
    }

    private function createSubscriber(): DoctrineEventSubscriber
    {
        $searchManager = $this->createMock(SearchManagerInterface::class);
        $searchManager->method('index')->willReturnCallback(function (mixed ...$arguments): array {
            $this->indexCalls[] = $arguments;

            return [];
        });

        return new DoctrineEventSubscriber($searchManager);
    }

    /**
     * @return LifecycleEventArgs<ObjectManager>
     */
    private function createEventArgs(object $entity): LifecycleEventArgs
    {
        return new LifecycleEventArgs($entity, $this->createStub(ObjectManager::class));
    }
}
