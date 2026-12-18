<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Meilisearch\Bundle\Command\MeilisearchClearCommand;
use Meilisearch\Bundle\Command\MeilisearchCompactCommand;
use Meilisearch\Bundle\Command\MeilisearchCreateCommand;
use Meilisearch\Bundle\Command\MeilisearchDeleteCommand;
use Meilisearch\Bundle\Command\MeilisearchDumpCreateCommand;
use Meilisearch\Bundle\Command\MeilisearchHealthCommand;
use Meilisearch\Bundle\Command\MeilisearchImportCommand;
use Meilisearch\Bundle\Command\MeilisearchKeyCreateCommand;
use Meilisearch\Bundle\Command\MeilisearchKeyDeleteCommand;
use Meilisearch\Bundle\Command\MeilisearchKeyListCommand;
use Meilisearch\Bundle\Command\MeilisearchKeyUpdateCommand;
use Meilisearch\Bundle\Command\MeilisearchResetSettingsCommand;
use Meilisearch\Bundle\Command\MeilisearchSnapshotCreateCommand;
use Meilisearch\Bundle\Command\MeilisearchStatsCommand;
use Meilisearch\Bundle\Command\MeilisearchTasksCancelCommand;
use Meilisearch\Bundle\Command\MeilisearchTasksCommand;
use Meilisearch\Bundle\Command\MeilisearchTasksDeleteCommand;
use Meilisearch\Bundle\Command\MeilisearchUpdateSettingsCommand;
use Meilisearch\Bundle\DataProvider\DataProviderRegistry;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Identifier\DefaultIdNormalizer;
use Meilisearch\Bundle\KeyManager;
use Meilisearch\Bundle\Identifier\IdNormalizerInterface;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\SearchService;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Meilisearch\Bundle\Services\MeilisearchService;
use Meilisearch\Bundle\Services\SettingsUpdater;
use Meilisearch\Bundle\Services\UnixTimestampNormalizer;
use Meilisearch\Client;
use Symfony\Component\EventDispatcher\ScopedEventDispatcher;

return static function (ContainerConfigurator $container) {
    $services = $container->services();

    $services->set('meilisearch.engine', Engine::class)
        ->args([service('meilisearch.client')]);

    $services->alias(Engine::class, 'meilisearch.engine');

    $services->set('meilisearch.key_manager', KeyManager::class)
        ->args([service('meilisearch.client')]);

    $services->alias(KeyManager::class, 'meilisearch.key_manager');

    $services->set('meilisearch.service', MeilisearchService::class)
        ->public()
        ->args([
            abstract_arg('normalizer'),
            service('meilisearch.engine'),
            abstract_arg('configuration'),
            service('property_accessor'),
            service('meilisearch.manager'),
        ]);

    $services->alias('search.service', 'meilisearch.service')
        ->public()
        ->deprecate('meilisearch/search-bundle', '0.14', 'The "%alias_id%" service alias is deprecated. Use "meilisearch.service" instead.');

    $services->alias(SearchService::class, 'meilisearch.service');

    $services->alias('search.search_indexer_subscriber', 'meilisearch.search_indexer_subscriber')
        ->deprecate('meilisearch/search-bundle', '0.14', 'The "%alias_id%" service alias is deprecated. Use "meilisearch.search_indexer_subscriber" instead.');

    $services->set('meilisearch.client', Client::class)
        ->public()
        ->lazy()
        ->args([
            abstract_arg('url defined in MeilisearchExtension'),
            abstract_arg('api key defined in MeilisearchExtension'),
            abstract_arg('http client defined in MeilisearchExtension'),
            null,
            abstract_arg('client agents defined in MeilisearchExtension'),
            null,
        ]);

    $services->alias('search.client', 'meilisearch.client')
        ->public()
        ->deprecate('meilisearch/search-bundle', '0.14', 'The "%alias_id%" service alias is deprecated. Use "meilisearch.client" instead.');

    $services->alias(Client::class, 'meilisearch.client')
        ->public();

    $services->set('meilisearch.manager', MeilisearchManager::class)
        ->args([
            abstract_arg('normalizer'),
            service('meilisearch.engine'),
            service('property_accessor'),
            service('meilisearch.data_provider.registry'),
            abstract_arg('configuration'),
        ]);
    $services->alias(SearchManagerInterface::class, 'meilisearch.manager');

    // The commands add a subscriber to their dispatcher to report the settings they update,
    // which Symfony 8.2 deprecates on the application's dispatcher
    if (class_exists(ScopedEventDispatcher::class)) {
        $services->set('meilisearch.event_dispatcher', ScopedEventDispatcher::class)
            ->args([service('event_dispatcher')]);
    } else {
        $services->alias('meilisearch.event_dispatcher', 'event_dispatcher');
    }

    $services->set('meilisearch.settings_updater', SettingsUpdater::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.client'),
            service('meilisearch.event_dispatcher'),
        ]);

    $services->alias(SettingsUpdater::class, 'meilisearch.settings_updater');

    $services->set(MeilisearchClearCommand::class)
        ->args([service('meilisearch.manager')])
        ->tag('console.command', ['command' => 'meilisearch:clear|meili:clear', 'description' => 'Clear the index documents']);

    $services->set(MeilisearchCompactCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.engine'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:compact|meili:compact', 'description' => 'Compact the indexes']);

    $services->set(MeilisearchCreateCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.client'),
            service('meilisearch.settings_updater'),
            service('meilisearch.event_dispatcher'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:create|meili:create', 'description' => 'Create indexes']);

    $services->set(MeilisearchDeleteCommand::class)
        ->args([service('meilisearch.manager')])
        ->tag('console.command', ['command' => 'meilisearch:delete|meili:delete', 'description' => 'Delete the indexes']);

    $services->set(MeilisearchDumpCreateCommand::class)
        ->args([service('meilisearch.engine')])
        ->tag('console.command', ['command' => 'meilisearch:dump:create|meili:dump:create', 'description' => 'Create a dump of the Meilisearch instance']);

    $services->set(MeilisearchHealthCommand::class)
        ->args([
            service('meilisearch.engine'),
            abstract_arg('meilisearch url'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:health|meili:health', 'description' => 'Check that the Meilisearch server is available']);

    $services->set(MeilisearchSnapshotCreateCommand::class)
        ->args([service('meilisearch.engine')])
        ->tag('console.command', ['command' => 'meilisearch:snapshot:create|meili:snapshot:create', 'description' => 'Create a snapshot of the Meilisearch instance']);

    $services->set(MeilisearchImportCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.client'),
            service('meilisearch.settings_updater'),
            service('meilisearch.event_dispatcher'),
            service('meilisearch.data_provider.registry'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:import|meili:import', 'description' => 'Import given entity into search engine']);

    $services->set(MeilisearchResetSettingsCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.client'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:reset-settings|meili:reset-settings', 'description' => 'Reset settings of the indexes']);

    $services->set(MeilisearchTasksCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.engine'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:tasks|meili:tasks', 'description' => 'List the tasks the engine is working on or has finished']);

    $services->set(MeilisearchTasksCancelCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.engine'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:tasks:cancel|meili:tasks:cancel', 'description' => 'Cancel the tasks that match the given filters']);

    $services->set(MeilisearchTasksDeleteCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.engine'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:tasks:delete|meili:tasks:delete', 'description' => 'Delete the finished tasks that match the given filters']);

    $services->set(MeilisearchKeyListCommand::class)
        ->args([service('meilisearch.key_manager')])
        ->tag('console.command', ['command' => 'meilisearch:key:list|meili:key:list', 'description' => 'List the API keys']);

    $services->set(MeilisearchKeyCreateCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.key_manager'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:key:create|meili:key:create', 'description' => 'Create an API key']);

    $services->set(MeilisearchKeyUpdateCommand::class)
        ->args([service('meilisearch.key_manager')])
        ->tag('console.command', ['command' => 'meilisearch:key:update|meili:key:update', 'description' => 'Update an API key name or description']);

    $services->set(MeilisearchKeyDeleteCommand::class)
        ->args([service('meilisearch.key_manager')])
        ->tag('console.command', ['command' => 'meilisearch:key:delete|meili:key:delete', 'description' => 'Delete an API key']);

    $services->set(MeilisearchStatsCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.engine'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:stats|meili:stats', 'description' => 'Show the database and index stats']);

    $services->set(MeilisearchUpdateSettingsCommand::class)
        ->args([
            service('meilisearch.manager'),
            service('meilisearch.settings_updater'),
            service('meilisearch.event_dispatcher'),
        ])
        ->tag('console.command', ['command' => 'meilisearch:update-settings', 'description' => 'Push settings to meilisearch']);

    $services->set(UnixTimestampNormalizer::class)
        ->tag('serializer.normalizer');

    $services->set('meilisearch.data_provider.registry', DataProviderRegistry::class)
        ->args([
            abstract_arg('provider locator'),
            abstract_arg('provider map'),
        ])
    ->alias(DataProviderRegistryInterface::class, 'meilisearch.data_provider.registry');

    $services
        ->set('meilisearch.identifier.default_id_normalizer', DefaultIdNormalizer::class)
    ->alias(IdNormalizerInterface::class, 'meilisearch.identifier.default_id_normalizer')

    ;
};
