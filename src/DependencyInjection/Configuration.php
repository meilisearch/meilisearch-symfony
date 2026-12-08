<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\DependencyInjection;

use Meilisearch\Bundle\SearchableObject;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Builder\VariableNodeDefinition;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('meilisearch');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
                ->scalarNode('url')->defaultValue('http://localhost:7700')->end()
                ->scalarNode('api_key')->defaultNull()->end()
                ->scalarNode('prefix')
                    ->defaultNull()
                ->end()
                ->integerNode('nbResults')
                    ->defaultValue(20)
                ->end()
                ->integerNode('batchSize')
                    ->defaultValue(500)
                ->end()
                ->arrayNode('doctrineSubscribedEvents')
                    ->prototype('scalar')->end()
                    ->defaultValue(['postPersist', 'postUpdate', 'preRemove'])
                ->end()
                ->scalarNode('serializer')
                    ->defaultValue('serializer')
                ->end()
                ->scalarNode('http_client')
                    ->defaultValue('psr18.http_client')
                ->end()
                ->arrayNode('class_scoping')
                    ->info('Store the class hierarchy of every document in a filterable attribute, so that operations on a class only reach its own documents in an index shared with its subclasses.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Default for every index; an index can override it with its own "class_scoping" key.')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('attribute')
                            ->info('Name of the document attribute holding the class hierarchy.')
                            ->defaultValue('_meilisearch_class')
                            ->cannotBeEmpty()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('messenger')
                    ->info('Dispatch indexing/removal through Symfony Messenger instead of indexing synchronously during the request. Requires symfony/messenger.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('When true, the built-in synchronous Doctrine subscriber is replaced by an async one dispatching messages once per flush.')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('bus')
                            ->info('Message bus service id used to dispatch the messages. Defaults to the default bus.')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('indices')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('name')
                                ->isRequired()
                                ->cannotBeEmpty()
                            ->end()
                            ->scalarNode('class')
                                ->isRequired()
                                ->cannotBeEmpty()
                            ->end()
                            ->enumNode('type')
                                ->defaultValue('orm')
                                ->values(['orm', 'custom'])
                            ->end()
                            ->scalarNode('primary_key')
                                ->defaultValue('objectID')
                                ->cannotBeEmpty()
                            ->end()
                            ->scalarNode('data_provider')->defaultNull()->end()
                            ->scalarNode('id_normalizer')->defaultValue('meilisearch.identifier.default_id_normalizer')->end()
                            ->booleanNode('enable_serializer_groups')
                                ->info('When set to true, it will call normalize method with an extra groups parameter "groups" => [SearchableObject::NORMALIZATION_GROUP]')
                                ->defaultFalse()
                            ->end()
                            ->arrayNode('serializer_groups')
                                ->info('When setting a different value, normalization will be called with it instead of "SearchableObject::NORMALIZATION_GROUP".')
                                ->defaultValue([SearchableObject::NORMALIZATION_GROUP])
                                ->scalarPrototype()->end()
                            ->end()
                            ->scalarNode('index_if')
                                ->info('Property accessor path (like method or property name) used to decide if an entry should be indexed.')
                                ->defaultNull()
                            ->end()
                            ->booleanNode('class_scoping')
                                ->info('Scope this index by class. Defaults to "meilisearch.class_scoping.enabled".')
                                ->defaultNull()
                            ->end()
                            ->append(self::settingsNode())
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $v): bool => 'custom' === ($v['type'] ?? null) && null === ($v['data_provider'] ?? null))
                            ->thenInvalid('When index "type" is set to "custom", "data_provider" must be configured.')
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }

    /**
     * The settings tree mirrors the `RawSettings` shape of meilisearch-php's
     * `Meilisearch\Contracts\Index\Settings`, one child per `HandlesSettings::update*()` method.
     * `SettingsTreeTest` fails when the client gains a setting this tree does not declare.
     */
    private static function settingsNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('settings');
        $node->performNoDeepMerging();

        $node
            ->info('Configure indices settings, see: https://www.meilisearch.com/docs/reference/api/settings')
            ->beforeNormalization()
                ->always(static function ($value) {
                    if (null === $value) {
                        return [];
                    }

                    if (!\is_array($value)) {
                        throw new InvalidConfigurationException('Settings must be an array.');
                    }

                    // An explicitly null setting means the same as leaving it out. Meilisearch reads
                    // an empty value as a reset, so it must not reach the engine either way.
                    return self::withoutNulls($value);
                })
            ->end()
            ->validate()
                ->always(static fn (array $value): array => self::withoutNulls($value))
            ->end()
        ;

        $settings = $node->children();

        // Declared in the order `RawSettings` declares them, so the two can be read side by side.
        $settings->append(self::scalarListNode('dictionary'));
        $settings->append(self::scalarListNode('displayedAttributes'));
        $settings->scalarNode('distinctAttribute')
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => !\is_string($value))
                ->thenInvalid('The "distinctAttribute" setting must be an attribute name. Got: %s')
            ->end()
        ->end();
        $settings->variableNode('embedders')
            ->info('Passed through as given: the embedder shape is open-ended and versioned by the engine.')
        ->end();

        $faceting = $settings->arrayNode('faceting');
        $faceting
            ->children()
                ->integerNode('maxValuesPerFacet')->min(0)->end()
            ->end()
            ->append(self::serviceNode())
            ->append(self::settingNode(
                'sortFacetValuesBy',
                'a map of each facet to "alpha", "count" or "sampledCount"',
                static function (array $value): bool {
                    foreach ($value as $order) {
                        if (!\in_array($order, ['alpha', 'count', 'sampledCount'], true)) {
                            return false;
                        }
                    }

                    return true;
                },
                allowService: false,
            ))
        ;
        self::finalizeStructuredNode($faceting, 'faceting');

        $settings->booleanNode('facetSearch')->end();
        // A filterable attribute is either a name or an attribute-pattern object, so its elements
        // cannot be typed as scalars.
        $settings->append(self::listNode('filterableAttributes'));
        $settings->append(self::listNode('localizedAttributes'));
        $settings->append(self::scalarListNode('nonSeparatorTokens'));

        $pagination = $settings->arrayNode('pagination');
        $pagination
            ->children()
                ->integerNode('maxTotalHits')->min(0)->end()
            ->end()
            ->append(self::serviceNode())
        ;
        self::finalizeStructuredNode($pagination, 'pagination');

        $settings->enumNode('prefixSearch')->values(['indexingTime', 'disabled'])->end();
        $settings->enumNode('proximityPrecision')->values(['byWord', 'byAttribute'])->end();
        $settings->append(self::scalarListNode('rankingRules'));
        $settings->append(self::scalarListNode('searchableAttributes'));
        $settings->integerNode('searchCutoffMs')->min(0)->end();
        $settings->append(self::scalarListNode('separatorTokens'));
        $settings->append(self::scalarListNode('sortableAttributes'));
        $settings->append(self::scalarListNode('stopWords'));
        $settings->append(self::settingNode(
            'synonyms',
            'a map of each word to a list of synonyms',
            static function (array $value): bool {
                foreach ($value as $synonyms) {
                    if (!\is_array($synonyms) || !array_is_list($synonyms)) {
                        return false;
                    }

                    foreach ($synonyms as $synonym) {
                        if (!\is_string($synonym)) {
                            return false;
                        }
                    }
                }

                return true;
            },
        ));

        $typoTolerance = $settings->arrayNode('typoTolerance');
        $typoTolerance
            ->children()
                ->booleanNode('enabled')->end()
                ->arrayNode('minWordSizeForTypos')
                    ->children()
                        ->integerNode('oneTypo')->min(0)->end()
                        ->integerNode('twoTypos')->min(0)->end()
                    ->end()
                ->end()
                ->booleanNode('disableOnNumbers')->end()
            ->end()
            ->append(self::serviceNode())
            ->append(self::scalarListNode('disableOnWords', allowService: false))
            ->append(self::scalarListNode('disableOnAttributes', allowService: false))
        ;
        self::finalizeStructuredNode($typoTolerance, 'typoTolerance');

        $settings->variableNode('chat')
            ->info('Passed through as given: the chat shape is open-ended and versioned by the engine.')
        ->end();

        return $node;
    }

    /**
     * A list of strings, optionally allowing the `_service` escape.
     */
    private static function scalarListNode(string $name, bool $allowService = true): NodeDefinition
    {
        return self::settingNode($name, 'a list of strings', static function (array $value): bool {
            if (!array_is_list($value)) {
                return false;
            }

            foreach ($value as $item) {
                if (!\is_string($item)) {
                    return false;
                }
            }

            return true;
        }, $allowService);
    }

    /**
     * A list whose elements are not scalars, or the `_service` escape.
     */
    private static function listNode(string $name): NodeDefinition
    {
        return self::settingNode($name, 'a list', array_is_list(...));
    }

    /**
     * The `_service` escape as a child of a structured setting. `SettingsUpdater` resolves it the
     * same way it resolves one standing alone, and the client types those setters `array`, so a
     * provider's return reaches them unchanged.
     */
    private static function serviceNode(): NodeDefinition
    {
        $node = new ScalarNodeDefinition('_service');
        $node
            ->info('A SettingsProvider service providing this whole setting.')
            ->cannotBeEmpty()
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => !\is_string($value))
                ->thenInvalid('The "_service" setting must be a non-empty string referencing a SettingsProvider. Got: %s')
            ->end()
        ;

        return $node;
    }

    /**
     * Strips the settings left out, then holds the escape to standing alone: half a setting from a
     * provider and half from the configuration has no meaning to merge.
     */
    private static function finalizeStructuredNode(ArrayNodeDefinition $node, string $name): void
    {
        $node
            ->validate()
                ->always(static fn (array $value): array => self::withoutNulls($value))
            ->end()
            ->validate()
                ->ifTrue(static fn (array $value): bool => isset($value['_service']) && 1 < \count($value))
                ->thenInvalid(\sprintf('The "%s" setting referencing a SettingsProvider holds "_service" alone. Got: %%s', $name))
            ->end()
        ;
    }

    /**
     * A setting holding a list or a map. A variable node rather than a prototyped one: a prototyped
     * array nobody configured arrives as [], which Meilisearch reads as a reset of that setting, and
     * the null default that tells the two apart is rejected by symfony/config 6.4.
     *
     * @param \Closure(array<mixed>): bool $isValidValue
     */
    private static function settingNode(string $name, string $shape, \Closure $isValidValue, bool $allowService = true): NodeDefinition
    {
        $node = new VariableNodeDefinition($name);

        $message = $allowService
            ? \sprintf('The "%s" setting must be %s, or hold a single "_service" key referencing a SettingsProvider. Got: %%s', $name, $shape)
            : \sprintf('The "%s" setting must be %s. Got: %%s', $name, $shape);

        $node
            ->defaultNull()
            ->validate()
                ->ifTrue(static function (mixed $value) use ($isValidValue, $allowService): bool {
                    // A setting left out arrives as the null default, which is not a value to check.
                    if (!\is_array($value)) {
                        return null !== $value;
                    }

                    if ($allowService && self::isServiceReference($value)) {
                        return false;
                    }

                    return !$isValidValue($value);
                })
                ->thenInvalid($message)
            ->end()
        ;

        return $node;
    }

    /**
     * The escape that defers a setting to a SettingsProvider service: the extension turns the value
     * into a Reference, and SettingsUpdater calls it when the settings are pushed.
     *
     * @param array<mixed> $value
     */
    private static function isServiceReference(array $value): bool
    {
        return ['_service'] === array_keys($value) && \is_string($value['_service']) && '' !== $value['_service'];
    }

    /**
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed>
     */
    private static function withoutNulls(array $value): array
    {
        return array_filter($value, static fn (mixed $setting): bool => null !== $setting);
    }
}
