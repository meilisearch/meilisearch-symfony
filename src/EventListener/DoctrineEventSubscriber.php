<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\EventListener;

use Doctrine\Persistence\Event\LifecycleEventArgs;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Exceptions\ExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class DoctrineEventSubscriber
{
    private readonly LoggerInterface $logger;

    /**
     * @param 'ignore'|'log'|'throw' $onIndexingFailure what to do when Meilisearch refuses or cannot be reached
     */
    public function __construct(
        private readonly SearchManagerInterface $searchManager,
        private readonly string $onIndexingFailure = 'throw',
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function postUpdate(LifecycleEventArgs $args): void
    {
        try {
            // An update can make an entity stop qualifying for its index, and it is already in there,
            // so it has to come out. A persist cannot: there is nothing to remove yet, and asking
            // would be the pointless request #410 removed.
            // @phpstan-ignore arguments.count (BC layer, real parameter in the next major)
            $this->searchManager->index($args->getObject(), true);
        } catch (ExceptionInterface $exception) {
            $this->onFailure($exception, 'Indexing', $args->getObject());
        }
    }

    public function postPersist(LifecycleEventArgs $args): void
    {
        try {
            $this->searchManager->index($args->getObject());
        } catch (ExceptionInterface $exception) {
            $this->onFailure($exception, 'Indexing', $args->getObject());
        }
    }

    public function preRemove(LifecycleEventArgs $args): void
    {
        try {
            $this->searchManager->remove($args->getObject());
        } catch (ExceptionInterface $exception) {
            $this->onFailure($exception, 'Removing', $args->getObject());
        }
    }

    /**
     * These run inside the flush, before the commit, so rethrowing rolls the write back and
     * closes the object manager. That is the default because it is the behaviour the bundle has
     * always had, not because it is the better trade for every application.
     */
    private function onFailure(ExceptionInterface $exception, string $operation, object $entity): void
    {
        if ('throw' === $this->onIndexingFailure) {
            throw $exception;
        }

        if ('log' === $this->onIndexingFailure) {
            $this->logger->error('{operation} "{class}" failed; its Meilisearch document is out of date until the entity is reindexed.', [
                'operation' => $operation,
                'class' => $entity::class,
                'exception' => $exception,
            ]);
        }
    }
}
