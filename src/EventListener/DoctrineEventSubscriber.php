<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\EventListener;

use Doctrine\Persistence\Event\LifecycleEventArgs;
use Meilisearch\Bundle\SearchManagerInterface;

final class DoctrineEventSubscriber
{
    public function __construct(private readonly SearchManagerInterface $searchManager)
    {
    }

    public function postUpdate(LifecycleEventArgs $args): void
    {
        // An update can make an entity stop qualifying for its index, and it is already in there,
        // so it has to come out. A persist cannot: there is nothing to remove yet, and asking
        // would be the pointless request #410 removed.
        // @phpstan-ignore arguments.count (BC layer, real parameter in the next major)
        $this->searchManager->index($args->getObject(), true);
    }

    public function postPersist(LifecycleEventArgs $args): void
    {
        $this->searchManager->index($args->getObject());
    }

    public function preRemove(LifecycleEventArgs $args): void
    {
        $this->searchManager->remove($args->getObject());
    }
}
