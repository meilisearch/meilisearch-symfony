<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\DependencyInjection;

use Meilisearch\Bundle\DataProvider\OrmEntityProvider;
use Meilisearch\Bundle\Exception\LogicException;
use Meilisearch\Bundle\MeilisearchBundle;
use Meilisearch\Bundle\Model\Aggregator;
use Meilisearch\Bundle\Services\UnixTimestampNormalizer;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\MessageBusInterface;

final class MeilisearchExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new Loader\PhpFileLoader($container, new FileLocator(__DIR__.'/../../config'));
        $loader->load('services.php');

        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        if (null === $config['prefix'] && $container->hasParameter('kernel.environment')) {
            $config['prefix'] = $container->getParameter('kernel.environment').'_';
        }

        $container->setParameter('meili_url', $config['url'] ?? null);
        $container->setParameter('meili_api_key', $config['api_key'] ?? null);
        $container->setParameter('meili_symfony_version', MeilisearchBundle::qualifiedVersion());

        foreach (['meili_url', 'meili_api_key', 'meili_symfony_version'] as $parameter) {
            $container->deprecateParameter($parameter, 'meilisearch/meilisearch-symfony', '0.17', 'The parameter "%s" is deprecated and will be removed, it is no longer used by the bundle.');
        }

        foreach ($config['indices'] as $index => $indice) {
            $config['indices'][$index]['prefixed_name'] = $config['prefix'].$indice['name'];
            $config['indices'][$index]['settings'] = $this->findReferences($indice['settings'] ?? []);
            $config['indices'][$index]['class_scoping_attribute'] = $this->resolveClassScoping($config, $index);
        }

        $this->validateSharedIndexSettings($config['indices']);
        $this->shareClassScopingFilterability($config);

        $doctrineEnabled = \array_key_exists('DoctrineBundle', $container->getParameter('kernel.bundles'));
        $messengerEnabled = $config['messenger']['enabled'];

        if ($messengerEnabled && !interface_exists(MessageBusInterface::class)) {
            throw new LogicException('Enabling "meilisearch.messenger" requires the Symfony Messenger component. Try running "composer require symfony/messenger".');
        }

        if ($messengerEnabled) {
            $this->registerMessenger($loader, $container, $config, $doctrineEnabled);
        }

        if ($doctrineEnabled) {
            $loader->load('doctrine.php');

            if ($messengerEnabled) {
                // The asynchronous subscriber fully replaces the synchronous one.
                $container->removeDefinition('meilisearch.search_indexer_subscriber');
            } elseif (\count($doctrineEvents = $config['doctrineSubscribedEvents']) > 0) {
                $subscriber = $container->getDefinition('meilisearch.search_indexer_subscriber');

                foreach ($doctrineEvents as $event) {
                    $subscriber->addTag('doctrine.event_listener', ['event' => $event]);
                    $subscriber->addTag('doctrine_mongodb.odm.event_listener', ['event' => $event]);
                }
            } else {
                $container->removeDefinition('meilisearch.search_indexer_subscriber');
            }
        }

        $this->registerDataProviders($container, $config, $doctrineEnabled);

        $container->findDefinition('meilisearch.client')
            ->replaceArgument(0, $config['url'])
            ->replaceArgument(1, $config['api_key'])
            ->replaceArgument(2, new Reference($config['http_client'], ContainerInterface::IGNORE_ON_INVALID_REFERENCE))
            ->replaceArgument(4, [MeilisearchBundle::qualifiedVersion()]);

        $container->findDefinition('meilisearch.service')
            ->replaceArgument(0, new Reference($config['serializer']))
            ->replaceArgument(2, $config);

        $container->findDefinition('meilisearch.manager')
            ->replaceArgument(0, new Reference($config['serializer']))
            ->replaceArgument(4, $config);

        if (Kernel::VERSION_ID >= 70100) {
            $container->removeDefinition(UnixTimestampNormalizer::class);
        }
    }

    /**
     * Registers the Messenger handlers and, when Doctrine is available, the asynchronous
     * Doctrine subscriber dispatching their messages. Like the synchronous subscriber,
     * it only listens to the configured `doctrineSubscribedEvents`.
     *
     * @param array<mixed> $config
     */
    private function registerMessenger(Loader\PhpFileLoader $loader, ContainerBuilder $container, array $config, bool $doctrineEnabled): void
    {
        $loader->load('messenger.php');

        $bus = $config['messenger']['bus'];

        $doctrineEvents = $config['doctrineSubscribedEvents'];

        if ($doctrineEnabled && [] !== $doctrineEvents) {
            $subscriber = $container->getDefinition('meilisearch.async_search_indexer_subscriber');
            $subscriber->replaceArgument(1, new Reference($bus ?? 'messenger.default_bus'));

            // Removals are resolved in preRemove and only queued in postRemove, once the
            // entity has been deleted. The buffered changes are dispatched once the flush
            // succeeds, and dropped when the object manager is cleared.
            if (\in_array('preRemove', $doctrineEvents, true)) {
                $doctrineEvents[] = 'postRemove';
            }

            foreach ([...$doctrineEvents, 'postFlush', 'onClear'] as $event) {
                $subscriber->addTag('doctrine.event_listener', ['event' => $event]);
                $subscriber->addTag('doctrine_mongodb.odm.event_listener', ['event' => $event]);
            }
        } else {
            $container->removeDefinition('meilisearch.async_search_indexer_subscriber');
        }

        if (null !== $bus) {
            foreach (['meilisearch.messenger.index_searchables_handler', 'meilisearch.messenger.remove_documents_handler'] as $handlerId) {
                $handler = $container->getDefinition($handlerId);
                $attributes = $handler->getTag('messenger.message_handler')[0];
                $handler->clearTag('messenger.message_handler');
                $handler->addTag('messenger.message_handler', $attributes + ['bus' => $bus]);
            }
        }
    }

    /**
     * Resolve whether an index is class scoped.
     *
     * @param array<mixed> $config
     * @param array-key    $index
     *
     * @return non-empty-string|null the attribute holding the hierarchy, or null when the index
     *                               is not scoped
     */
    private function resolveClassScoping(array $config, string|int $index): ?string
    {
        if (true !== ($config['indices'][$index]['class_scoping'] ?? $config['class_scoping']['enabled'])) {
            return null;
        }

        return $config['class_scoping']['attribute'];
    }

    /**
     * Fail fast when two configurations sharing a physical index declare the same setting key.
     *
     * @param array<array<mixed>> $indices
     */
    private function validateSharedIndexSettings(array $indices): void
    {
        $declared = [];

        foreach ($indices as $indice) {
            $prefixedName = $indice['prefixed_name'];

            foreach (array_keys($indice['settings']) as $setting) {
                if (isset($declared[$prefixedName][$setting])) {
                    throw new InvalidConfigurationException(\sprintf('Setting "%s" for index "%s" is declared by both "%s" and "%s". Declare each setting on only one configuration of a shared index.', $setting, $prefixedName, $declared[$prefixedName][$setting], $indice['class']));
                }

                $declared[$prefixedName][$setting] = $indice['class'];
            }
        }
    }

    /**
     * Make the scoping attribute filterable on configurations of a scoped index that declare
     * filterableAttributes directly.
     *
     * Configurations that did not declare filterableAttributes are left untouched so they neither
     * shadow a sibling's filterableAttributes nor trigger duplicate-setting conflicts;
     * SettingsUpdater merges or adds the scoping attribute when pushing settings.
     *
     * @param array<mixed> $config
     */
    private function shareClassScopingFilterability(array &$config): void
    {
        $scoped = [];

        foreach ($config['indices'] as $indice) {
            if (null !== $indice['class_scoping_attribute']) {
                $scoped[$indice['prefixed_name']][] = $indice['class_scoping_attribute'];
            }
        }

        foreach ($config['indices'] as $index => $indice) {
            if (!\array_key_exists('filterableAttributes', $config['indices'][$index]['settings'])) {
                continue;
            }

            foreach ($scoped[$indice['prefixed_name']] ?? [] as $attribute) {
                $filterable = $config['indices'][$index]['settings']['filterableAttributes'];

                // A list a service provides is a Reference until the container is built, so the
                // attribute cannot join it here: appending beside the reference would be thrown
                // away with the rest of it. SettingsUpdater merges it once the service answers.
                if (isset($filterable['_service'])) {
                    continue;
                }

                if (!\in_array($attribute, $filterable, true)) {
                    $filterable[] = $attribute;
                }

                $config['indices'][$index]['settings']['filterableAttributes'] = $filterable;
            }
        }
    }

    /**
     * @param array<mixed> $settings
     *
     * @return array<mixed>
     */
    private function findReferences(array $settings): array
    {
        foreach ($settings as $key => $value) {
            if (\is_array($value)) {
                $settings[$key] = $this->findReferences($value);
            } elseif ('_service' === substr((string) $key, -8) || str_starts_with((string) $value, '@') || 'service' === $key) {
                $settings[$key] = new Reference(ltrim($value, '@'));
            }
        }

        return $settings;
    }

    private function registerDataProviders(ContainerBuilder $container, array $config, bool $doctrineEnabled): void
    {
        $customProviders = [];

        foreach ($config['indices'] as $indice) {
            $indexName = $indice['name'];
            $class = $indice['class'];
            $idNormalizer = $indice['id_normalizer'];

            if (null !== $indice['data_provider']) {
                $customProviders[$indice['data_provider']] ??= [];
                $customProviders[$indice['data_provider']][] = [
                    'index' => $indexName,
                    'class' => $class,
                ];

                continue;
            }

            if ('orm' === $indice['type']) {
                if (!$doctrineEnabled) {
                    throw new \LogicException(\sprintf('Cannot use "ORM" type for index "%s" because `doctrine/doctrine-bundle` bundle is not installed.', $indexName));
                }

                if (is_subclass_of($class, Aggregator::class)) {
                    foreach ($class::getEntities() as $aggregatedClass) {
                        $this->registerOrmProvider($container, $indexName, $aggregatedClass, $idNormalizer);
                    }
                } else {
                    $this->registerOrmProvider($container, $indexName, $class, $idNormalizer);
                }
            }
        }

        $container->setParameter('.meilisearch.custom_data_providers', $customProviders);
    }

    private function registerOrmProvider(ContainerBuilder $container, string $indexName, string $class, string $idNormalizer): void
    {
        $definitionId = \sprintf('meilisearch.data_provider.%s_%s', $indexName, hash('xxh32', $class));

        $definition = new Definition(OrmEntityProvider::class, [
            new Reference('doctrine'),
            new Reference($idNormalizer),
            $class,
        ]);

        $definition->addTag('meilisearch.data_provider', [
            'index' => $indexName,
            'class' => $class,
        ]);

        // The definition is not autoconfigured, so the tag is set here.
        $definition->addTag('kernel.reset', ['method' => 'reset']);

        $container->setDefinition($definitionId, $definition);
    }
}
