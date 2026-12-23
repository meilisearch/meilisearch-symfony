<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\EventListener;

use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\Persistence\ObjectManager;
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

    public function testAFailureIsThrownByDefault(): void
    {
        $subscriber = $this->createFailingSubscriber();

        $this->expectException(CommunicationException::class);

        $subscriber->postPersist($this->createEventArgs(new Post('A post')));
    }

    public function testLogRecordsTheFailureAndLetsTheWriteStand(): void
    {
        $subscriber = $this->createFailingSubscriber('log', $this->createLogger());

        $subscriber->postPersist($this->createEventArgs(new Post('A post')));

        self::assertCount(1, $this->logCalls);
        self::assertSame(Post::class, $this->logCalls[0]['context']['class']);
        self::assertSame('Indexing', $this->logCalls[0]['context']['operation']);
        self::assertInstanceOf(CommunicationException::class, $this->logCalls[0]['context']['exception']);
    }

    public function testIgnoreIsSilent(): void
    {
        $subscriber = $this->createFailingSubscriber('ignore', $this->createLogger());

        $subscriber->postPersist($this->createEventArgs(new Post('A post')));

        self::assertSame([], $this->logCalls);
    }

    public function testAnUpdateFailureIsPoliciedToo(): void
    {
        $this->createFailingSubscriber('log', $this->createLogger())->postUpdate($this->createEventArgs(new Post('A post')));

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

        // The policy answers for Meilisearch being unreachable or refusing, not for every
        // exception the indexing path can raise.
        $this->expectException(\RuntimeException::class);

        $subscriber->postPersist($this->createEventArgs(new Post('A post')));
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
     * @return LifecycleEventArgs<ObjectManager>
     */
    private function createEventArgs(object $entity): LifecycleEventArgs
    {
        return new LifecycleEventArgs($entity, $this->createStub(ObjectManager::class));
    }
}
