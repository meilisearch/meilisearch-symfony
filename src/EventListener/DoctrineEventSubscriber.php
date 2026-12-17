<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\EventListener;

use Doctrine\Common\EventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\Persistence\ObjectManager;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Exceptions\ExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Entities touched by a flush are collected and indexed once it has finished, so a flush
 * touching many of them makes one request per index rather than one per entity.
 *
 * Buffers are kept per object manager: a flush only indexes what that manager changed, and
 * clearing a manager only drops its own buffer. All of them are dropped on reset, so the
 * changes of a failed flush are never indexed by a later one in a long-running process.
 */
final class DoctrineEventSubscriber implements ResetInterface
{
    /**
     * Entities seen during a flush, per object manager, deduplicated by object identity.
     *
     * Persists and updates are buffered apart because only an update can take an entity that
     * has stopped qualifying for its index back out of it - a persist has nothing to take out,
     * so the two cannot share a call.
     *
     * @var \WeakMap<ObjectManager, array{index: array<int, object>, reindex: array<int, object>}>
     */
    private \WeakMap $pending;

    private readonly LoggerInterface $logger;

    /**
     * @param 'ignore'|'log'|'throw' $onIndexingFailure what to do when Meilisearch refuses or cannot be reached
     */
    public function __construct(
        private readonly SearchManagerInterface $searchManager,
        private readonly string $onIndexingFailure = 'throw',
        ?LoggerInterface $logger = null,
    ) {
        $this->pending = new \WeakMap();
        $this->logger = $logger ?? new NullLogger();
    }

    public function postPersist(LifecycleEventArgs $args): void
    {
        $this->buffer($args, 'index');
    }

    public function postUpdate(LifecycleEventArgs $args): void
    {
        $this->buffer($args, 'reindex');
    }

    public function preRemove(LifecycleEventArgs $args): void
    {
        try {
            $this->searchManager->remove($args->getObject());
        } catch (ExceptionInterface $exception) {
            $this->onFailure($exception, 'Removing', [$args->getObject()]);
        }
    }

    public function postFlush(EventArgs $args): void
    {
        $manager = self::getObjectManager($args);
        $pending = $this->pending[$manager] ?? null;

        // Emptied before indexing, so a batch that fails is never sent again by a later flush.
        unset($this->pending[$manager]);

        if (null === $pending) {
            return;
        }

        $this->indexBatch(array_values($pending['index']), false);
        $this->indexBatch(array_values($pending['reindex']), true);
    }

    public function onClear(EventArgs $args): void
    {
        $manager = self::getObjectManager($args);

        // doctrine/orm < 3 and doctrine/mongodb-odm can clear a single class only; the entities
        // of every other class stay managed and must still be indexed.
        $clearedClass = method_exists($args, 'getEntityClass') ? $args->getEntityClass() : null;

        if (null === $clearedClass) {
            unset($this->pending[$manager]);

            return;
        }

        if (!isset($this->pending[$manager])) {
            return;
        }

        $pending = $this->pending[$manager];

        foreach (['index', 'reindex'] as $bucket) {
            foreach ($pending[$bucket] as $key => $entity) {
                if ($entity instanceof $clearedClass) {
                    unset($pending[$bucket][$key]);
                }
            }
        }

        $this->pending[$manager] = $pending;
    }

    public function reset(): void
    {
        $this->pending = new \WeakMap();
    }

    /**
     * @param 'index'|'reindex' $bucket
     */
    private function buffer(LifecycleEventArgs $args, string $bucket): void
    {
        $manager = $args->getObjectManager();
        $entity = $args->getObject();

        $pending = $this->pending[$manager] ?? ['index' => [], 'reindex' => []];
        $pending[$bucket][spl_object_id($entity)] = $entity;
        $this->pending[$manager] = $pending;
    }

    /**
     * @param list<object> $entities
     */
    private function indexBatch(array $entities, bool $removeUnindexable): void
    {
        if ([] === $entities) {
            return;
        }

        try {
            if ($removeUnindexable) {
                // @phpstan-ignore arguments.count (BC layer, real parameter in the next major)
                $this->searchManager->index($entities, true);
            } else {
                $this->searchManager->index($entities);
            }
        } catch (ExceptionInterface $exception) {
            $this->onFailure($exception, 'Indexing', $entities);
        }
    }

    /**
     * postFlush runs after the commit, so "throw" no longer costs the write the way it does
     * from postPersist - it reaches the caller of flush() with the changes already committed.
     *
     * @param list<object> $entities
     */
    private function onFailure(ExceptionInterface $exception, string $operation, array $entities): void
    {
        if ('throw' === $this->onIndexingFailure) {
            throw $exception;
        }

        if ('log' === $this->onIndexingFailure) {
            $this->logger->error('{operation} failed; {count} Meilisearch document(s) are out of date until the entities are reindexed.', [
                'operation' => $operation,
                'count' => \count($entities),
                'classes' => array_values(array_unique(array_map(static fn (object $entity): string => $entity::class, $entities))),
                'exception' => $exception,
            ]);
        }
    }

    /**
     * Returns the object manager of a postFlush or onClear event.
     */
    private static function getObjectManager(EventArgs $args): ObjectManager
    {
        if (method_exists($args, 'getObjectManager')) {
            return $args->getObjectManager();
        }

        // doctrine/orm < 2.13 only exposes the entity manager on these events.
        \assert(method_exists($args, 'getEntityManager'));

        return $args->getEntityManager();
    }
}
