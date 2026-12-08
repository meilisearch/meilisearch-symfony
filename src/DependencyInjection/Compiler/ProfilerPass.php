<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\DependencyInjection\Compiler;

use Meilisearch\Bundle\DataCollector\MeilisearchDataCollector;
use Meilisearch\Bundle\Debug\TraceableMeilisearchManager;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers the profiler panel, and only then: without a profiler the manager is left undecorated,
 * so an application that never opens the toolbar pays nothing for it.
 */
final class ProfilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has('profiler')) {
            return;
        }

        $container->register('meilisearch.debug.traceable_manager', TraceableMeilisearchManager::class)
            ->setDecoratedService('meilisearch.manager')
            ->setArguments([new Reference('meilisearch.debug.traceable_manager.inner')]);

        $container->register('meilisearch.data_collector', MeilisearchDataCollector::class)
            ->setArguments([new Reference('meilisearch.debug.traceable_manager')])
            ->addTag('data_collector', [
                'id' => 'meilisearch',
                'template' => '@Meilisearch/DataCollector/meilisearch.html.twig',
            ]);
    }
}
