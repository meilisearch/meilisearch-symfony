<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Meilisearch\Bundle\EventListener\DoctrineEventSubscriber;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Exceptions\CommunicationException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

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

    /**
     * Every error record the subscriber logged.
     *
     * @var list<array{message: string, context: array<string, mixed>}>
     */
    private array $logCalls = [];

    private EntityManagerInterface $manager;

    protected function setUp(): void
    {
        $this->manager = $this->createStub(EntityManagerInterface::class);
    }

    public function testAPersistDoesNotAskForRemoval(): void
    {
        $post = new Post('A new post');

        $subscriber = $this->createSubscriber();
        $subscriber->postPersist($this->createEventArgs($post));

        self::assertSame([], $this->indexCalls, 'nothing is indexed until the flush has finished');

        $this->endFlush($subscriber);

        self::assertSame([[[$post]]], $this->indexCalls, 'a persist has nothing in the index to remove');
    }

    public function testAnUpdateAsksForRemoval(): void
    {
        $post = new Post('An updated post');

        $subscriber = $this->createSubscriber();
        $subscriber->postUpdate($this->createEventArgs($post));
        $this->endFlush($subscriber);

        self::assertSame([[[$post], true]], $this->indexCalls);
    }

    public function testAFailureIsThrownByDefault(): void
    {
        $subscriber = $this->createFailingSubscriber();
        $subscriber->postPersist($this->createEventArgs(new Post('A post')));

        $this->expectException(CommunicationException::class);

        $this->endFlush($subscriber);
    }

    public function testLogRecordsTheFailureAndLetsTheWriteStand(): void
    {
        $subscriber = $this->createFailingSubscriber('log', $this->createLogger());

        $subscriber->postPersist($this->createEventArgs(new Post('A post')));
        $this->endFlush($subscriber);

        self::assertCount(1, $this->logCalls);
        self::assertSame([Post::class], $this->logCalls[0]['context']['classes']);
        self::assertSame(1, $this->logCalls[0]['context']['count']);
        self::assertSame('Indexing', $this->logCalls[0]['context']['operation']);
        self::assertInstanceOf(CommunicationException::class, $this->logCalls[0]['context']['exception']);
    }

    public function testIgnoreIsSilent(): void
    {
        $subscriber = $this->createFailingSubscriber('ignore', $this->createLogger());

        $subscriber->postPersist($this->createEventArgs(new Post('A post')));
        $this->endFlush($subscriber);

        self::assertSame([], $this->logCalls);
    }

    public function testAnUpdateFailureIsPoliciedToo(): void
    {
        $subscriber = $this->createFailingSubscriber('log', $this->createLogger());
        $subscriber->postUpdate($this->createEventArgs(new Post('A post')));
        $this->endFlush($subscriber);

        self::assertCount(1, $this->logCalls);
        self::assertSame('Indexing', $this->logCalls[0]['context']['operation']);
    }

    public function testTheRemovalPathIsPoliciedToo(): void
    {
        $this->createFailingSubscriber('log', $this->createLogger())->preRemove($this->createEventArgs(new Post('A post')));

        self::assertCount(1, $this->logCalls);
        self::assertSame('Removing', $this->logCalls[0]['context']['operation']);
    }

    public function testAFailureThatIsNotMeilisearchsIsNotSwallowed(): void
    {
        $searchManager = $this->createMock(SearchManagerInterface::class);
        $searchManager->method('index')->willThrowException(new \RuntimeException('a bug in a normalizer, say'));

        $subscriber = new DoctrineEventSubscriber($searchManager, 'ignore');
        $subscriber->postPersist($this->createEventArgs(new Post('A post')));

        // The policy answers for Meilisearch being unreachable or refusing, not for every
        // exception the indexing path can raise.
        $this->expectException(\RuntimeException::class);

        $this->endFlush($subscriber);
    }

    /**
     * @param 'ignore'|'log'|'throw' $policy
     */
    private function createFailingSubscriber(string $policy = 'throw', ?LoggerInterface $logger = null): DoctrineEventSubscriber
    {
        $searchManager = $this->createMock(SearchManagerInterface::class);
        $searchManager->method('index')->willThrowException(new CommunicationException('Meilisearch is unreachable'));
        $searchManager->method('remove')->willThrowException(new CommunicationException('Meilisearch is unreachable'));

        return new DoctrineEventSubscriber($searchManager, $policy, $logger);
    }

    public function testAnEntitySeenTwiceInOneFlushIsIndexedOnce(): void
    {
        $subscriber = $this->createSubscriber();
        $args = $this->createEventArgs($post = new Post('A post'));

        $subscriber->postPersist($args);
        $subscriber->postPersist($args);
        $this->endFlush($subscriber);

        self::assertSame([[[$post]]], $this->indexCalls);
    }

    public function testClearingTheObjectManagerDropsWhatItHadBuffered(): void
    {
        $subscriber = $this->createSubscriber();
        $subscriber->postPersist($this->createEventArgs(new Post('A post')));

        // The entities are detached, so indexing them after the clear would read a different
        // object graph than the flush wrote.
        $subscriber->onClear(new OnClearEventArgs($this->manager));
        $this->endFlush($subscriber);

        self::assertSame([], $this->indexCalls);
    }

    public function testResetDropsEveryBuffer(): void
    {
        $subscriber = $this->createSubscriber();
        $subscriber->postPersist($this->createEventArgs(new Post('A post')));

        // A long-running worker reuses the subscriber, so a flush that failed must not have its
        // entities indexed by the next request's flush.
        $subscriber->reset();
        $this->endFlush($subscriber);

        self::assertSame([], $this->indexCalls);
    }

    private function createLogger(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function (string|\Stringable $message, array $context): void {
            $this->logCalls[] = ['message' => (string) $message, 'context' => $context];
        });

        return $logger;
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
     * @return LifecycleEventArgs<EntityManagerInterface>
     */
    private function createEventArgs(object $entity): LifecycleEventArgs
    {
        return new LifecycleEventArgs($entity, $this->manager);
    }

    /**
     * Nothing is indexed until the flush has finished, so every test that expects a call has to
     * end the flush.
     */
    private function endFlush(DoctrineEventSubscriber $subscriber): void
    {
        $subscriber->postFlush(new PostFlushEventArgs($this->manager));
    }
}
