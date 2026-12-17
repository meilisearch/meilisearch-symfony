<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Meilisearch\Bundle\EventListener\DoctrineEventSubscriber;

return static function (ContainerConfigurator $container) {
    $services = $container->services();

    $services->set('meilisearch.search_indexer_subscriber', DoctrineEventSubscriber::class)
        ->public()
        ->args([
            service('meilisearch.manager'),
            abstract_arg('indexing failure policy defined in MeilisearchExtension'),
            service('logger')->nullOnInvalid(),
        ])
        ->tag('kernel.reset', ['method' => 'reset'])
        ->tag('monolog.logger', ['channel' => 'meilisearch']);
};
