<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Doctrine\ORM\Events;
use Meilisearch\Bundle\EventListener\DoctrineEventSubscriber;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Exceptions\CommunicationException;
use Psr\Log\NullLogger;

/**
 * Indexing runs once the flush has finished, which is after the commit, so the policy decides
 * how loudly a Meilisearch outage is reported rather than whether the write survives it.
 */
final class IndexingFailurePolicyTest extends BaseKernelTestCase
{
    public function testThrowReachesTheCallerWithTheWriteAlreadyCommitted(): void
    {
        $this->listenWithPolicy('throw');

        $thrown = null;

        try {
            $this->entityManager->persist(new Post());
            $this->entityManager->flush();
        } catch (CommunicationException $exception) {
            $thrown = $exception;
        }

        self::assertInstanceOf(CommunicationException::class, $thrown);

        // Indexing happens once the flush has finished, which is after the commit, so "throw" is
        // still loud but no longer costs the write. From postPersist it did both: the insert was
        // rolled back and the object manager was closed.
        self::assertSame(1, $this->countRows());
        self::assertTrue($this->entityManager->isOpen());
    }

    public function testLogLetsTheWriteCommitAndKeepsTheObjectManagerUsable(): void
    {
        $this->listenWithPolicy('log');

        $this->entityManager->persist(new Post());
        $this->entityManager->flush();

        self::assertSame(1, $this->countRows());
        self::assertTrue($this->entityManager->isOpen());
    }

    public function testIgnoreLetsTheWriteCommitToo(): void
    {
        $this->listenWithPolicy('ignore');

        $this->entityManager->persist(new Post());
        $this->entityManager->flush();

        self::assertSame(1, $this->countRows());
    }

    public function testTheConfiguredDefaultIsToThrow(): void
    {
        $subscriber = $this->get('meilisearch.search_indexer_subscriber');

        self::assertInstanceOf(DoctrineEventSubscriber::class, $subscriber);

        $policy = (new \ReflectionObject($subscriber))->getProperty('onIndexingFailure')->getValue($subscriber);

        self::assertSame('throw', $policy, 'the bundle must not quieten a failure nobody asked it to quieten');
    }

    /**
     * @param 'ignore'|'log'|'throw' $policy
     */
    private function listenWithPolicy(string $policy): void
    {
        $searchManager = $this->createMock(SearchManagerInterface::class);
        $searchManager->method('index')->willThrowException(new CommunicationException('Meilisearch is unreachable'));

        $this->entityManager->getEventManager()->addEventListener(
            [Events::postPersist, Events::postFlush],
            new DoctrineEventSubscriber($searchManager, $policy, new NullLogger()),
        );
    }

    private function countRows(): int
    {
        $table = $this->entityManager->getClassMetadata(Post::class)->getTableName();

        return (int) $this->entityManager->getConnection()->fetchOne("SELECT COUNT(*) FROM $table");
    }
}
