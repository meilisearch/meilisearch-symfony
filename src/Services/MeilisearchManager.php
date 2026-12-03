<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Services;

use Doctrine\Common\Util\ClassUtils;
use Doctrine\ORM\Mapping\LegacyReflectionFields;
use Doctrine\ORM\Proxy\DefaultProxyClassNameResolver;
use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Contracts\SearchQuery;
use Meilisearch\Bundle\DataProvider\DataProviderInterface;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Exception\NotSearchableException;
use Meilisearch\Bundle\Model\Aggregator;
use Meilisearch\Bundle\Model\SearchResults;
use Meilisearch\Bundle\SearchableObject;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Contracts\Task;
use Meilisearch\Exceptions\ExceptionInterface;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @phpstan-import-type SearchResponse from Engine
 */
final class MeilisearchManager implements SearchManagerInterface
{
    private Collection $configuration;

    /**
     * @var list<class-string>
     */
    private array $searchables;

    /**
     * @var array<class-string, list<array{class: class-string, index: string}>>
     */
    private array $entitiesAggregators;

    /**
     * @var list<class-string<Aggregator>>
     */
    private array $aggregators;

    /**
     * @todo: config shape
     *
     * @param array $configuration
     */
    public function __construct(
        private readonly NormalizerInterface $normalizer,
        private readonly Engine $engine,
        private readonly PropertyAccessorInterface $propertyAccessor,
        private readonly DataProviderRegistryInterface $dataProviderRegistry,
        array $configuration,
    ) {
        $this->configuration = new Collection($configuration);

        $this->setSearchables();
        $this->setAggregatorsAndEntitiesAggregators();
    }

    public function isSearchable(object|string $className): bool
    {
        $className = $this->getBaseClassName($className);

        if (\in_array($className, $this->searchables, true)) {
            return true;
        }

        foreach ($this->searchables as $searchable) {
            if (is_subclass_of($className, $searchable)) {
                return true;
            }
        }

        return false;
    }

    public function searchableAs(string $className): string
    {
        return $this->getConfiguration()->get('prefix').$this->indexConfig($this->getBaseClassName($className))['name'];
    }

    public function getConfiguration(): Collection
    {
        return $this->configuration;
    }

    public function index(object|array $searchable): array
    {
        $searchable = \is_array($searchable) ? $searchable : [$searchable];
        $batches = [];

        foreach ($searchable as $entity) {
            $matchingIndices = $this->getIndicesForEntity($entity);

            foreach ($matchingIndices as $indexConfig) {
                $indexName = $indexConfig['name'];
                $configClass = $indexConfig['class'];
                $baseClass = $this->getBaseClassName($entity);

                $provider = $this->dataProviderRegistry->getDataProvider($indexName, $baseClass);

                $objectToIndex = $entity;
                if (!$entity instanceof $configClass && \in_array($configClass, $this->aggregators, true)) {
                    $objectToIndex = new $configClass(
                        $entity,
                        $provider->getIdentifierValues($entity),
                        $indexConfig['primary_key'],
                    );
                }

                if (!$this->shouldBeIndexed($objectToIndex, $indexConfig)) {
                    continue;
                }

                if (!isset($batches[$indexName])) {
                    $batches[$indexName] = [
                        'config' => $indexConfig,
                        'items' => [],
                    ];
                }

                $batches[$indexName]['items'][] = [
                    'object' => $objectToIndex,
                    'provider' => $provider,
                    'original_source' => $entity,
                ];
            }
        }

        $responses = [];
        foreach ($batches as $batch) {
            $responses[] = $this->batchProcess($batch['config'], $batch['items']);
        }

        return array_merge(...$responses);
    }

    public function remove(object|array $searchable): array
    {
        $searchable = \is_array($searchable) ? $searchable : [$searchable];
        $batches = [];

        foreach ($searchable as $entity) {
            $matchingIndices = $this->getIndicesForEntity($entity);

            foreach ($matchingIndices as $indexConfig) {
                $indexName = $indexConfig['name'];
                $prefixedIndexName = $this->configuration->get('prefix').$indexName;
                $baseClass = $this->getBaseClassName($entity);
                $provider = $this->dataProviderRegistry->getDataProvider($indexName, $baseClass);

                $batches[$indexName][] = new SearchableObject(
                    $prefixedIndexName,
                    $indexConfig['primary_key'],
                    $entity,
                    $provider->normalizeIdentifiers($provider->getIdentifierValues($entity)),
                    $this->normalizer,
                    ['groups' => []]
                );
            }
        }

        $responses = [];
        foreach ($batches as $objects) {
            foreach (array_chunk($objects, $this->configuration->get('batchSize')) as $chunk) {
                foreach ($this->engine->remove($chunk) as $indexUid => $tasks) {
                    $responses[$indexUid] ??= [];

                    foreach ($tasks as $task) {
                        $responses[$indexUid][] = $task;
                    }
                }
            }
        }

        return $responses;
    }

    public function clear(string $className): Task
    {
        $this->assertIsSearchable($className);

        return $this->engine->clear($this->searchableAs($className));
    }

    public function deleteByIndexName(string $indexName): Task
    {
        return $this->engine->delete($indexName);
    }

    public function delete(string $className): Task
    {
        $this->assertIsSearchable($className);

        return $this->engine->delete($this->searchableAs($className));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $className
     *
     * @return ($className is class-string<Aggregator> ? SearchResults<object> : SearchResults<T>)
     */
    public function search(
        string $className,
        string $query = '',
        array $searchParams = [],
    ): SearchResults {
        $this->assertIsSearchable($className);

        $response = $this->engine->search($query, $this->searchableAs($className), $searchParams + ['limit' => $this->configuration->get('nbResults')]);

        /** @var SearchResults<T> */
        return $this->hydrate($className, $response);
    }

    /**
     * Run several searches in one request, one result per query, in the order given.
     *
     * @param list<SearchQuery> $queries
     *
     * @return list<SearchResults<object>>
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function multiSearch(array $queries): array
    {
        $payloads = [];

        foreach ($queries as $searchQuery) {
            $this->assertIsSearchable($searchQuery->className);

            $payloads[] = ['indexUid' => $this->searchableAs($searchQuery->className), 'q' => $searchQuery->query]
                + $searchQuery->searchParams
                + ['limit' => $this->configuration->get('nbResults')];
        }

        if ([] === $payloads) {
            return [];
        }

        $response = $this->engine->multiSearch($payloads);
        $results = [];

        // Walking the queries rather than the response guarantees one result per query, in the
        // order asked for, which is what the engine returns.
        foreach ($queries as $position => $searchQuery) {
            $results[] = $this->hydrate($searchQuery->className, $response['results'][$position]);
        }

        return $results;
    }

    /**
     * Replace the raw hits of one search response with the entities they stand for.
     *
     * @param class-string         $className
     * @param array<string, mixed> $response
     *
     * @return SearchResults<object>
     */
    private function hydrate(string $className, array $response): SearchResults
    {
        $response['raw'] = $response;
        $hits = $response[self::RESULT_KEY_HITS];

        // A multi search result names the index it came from. Keep it in the raw response and
        // drop it from the named arguments, which SearchResults has no field for.
        unset($response['indexUid']);

        if ([] === $hits) {
            return new SearchResults(...$response);
        }

        $baseClassName = $this->getBaseClassName($className);
        $index = $this->indexConfig($baseClassName);
        $primaryKey = $index['primary_key'];

        $identifiers = array_column($hits, $primaryKey);

        // An aggregator index is given one data provider per aggregated class and none for the
        // wrapper, so a hit is loaded through the provider of the entity it stands for; see #465.
        // A custom data provider is registered for the wrapper instead, and keeps that lookup.
        $isAggregator = null === ($index['data_provider'] ?? null) && \in_array($index['class'], $this->aggregators, true);
        $sourceClasses = $isAggregator ? $index['class']::getEntities() : [$baseClassName];

        $objectsById = [];

        foreach ($sourceClasses as $sourceClass) {
            $dataProvider = $this->dataProviderRegistry->getDataProvider($index['name'], $sourceClass);

            foreach ($dataProvider->loadByIdentifiers($identifiers) as $object) {
                $key = (string) $dataProvider->normalizeIdentifiers($dataProvider->getIdentifierValues($object));

                // An aggregator writes the bare entity identifier as the document id, so two of
                // the classes it wraps can claim one hit. getEntities() order settles it.
                $objectsById[$key] ??= $object;
            }
        }

        $results = [];

        foreach ($hits as $hit) {
            $documentId = (string) $hit[$primaryKey];

            if (!isset($objectsById[$documentId])) {
                continue;
            }

            $object = $objectsById[$documentId];

            // An index configured for a parent class holds every subclass that resolves to it,
            // so the engine also matches the siblings of the class being searched. Dropping them
            // keeps SearchResults<T> true to its type parameter. The counts the engine reports
            // still describe the whole index; see #459.
            // An aggregator's hits are the entities it wraps and never the wrapper itself, so
            // having loaded them through those classes' providers is what keeps them in scope.
            if (!$isAggregator && !$object instanceof $className) {
                continue;
            }

            $results[] = $object;
        }

        $response['hits'] = $results;

        return new SearchResults(...$response);
    }

    public function rawSearch(
        string $className,
        string $query = '',
        array $searchParams = [],
    ): array {
        $this->assertIsSearchable($className);

        return $this->engine->search($query, $this->searchableAs($className), $searchParams);
    }

    public function count(string $className, string $query = '', array $searchParams = []): int
    {
        $this->assertIsSearchable($className);

        return $this->engine->count($query, $this->searchableAs($className), $searchParams);
    }

    /**
     * @param array{index_if: string|null} $indexConfig
     */
    private function shouldBeIndexed(object $entity, array $indexConfig): bool
    {
        if (null === $indexConfig['index_if']) {
            return true;
        }

        $propertyPath = $indexConfig['index_if'];

        if ($this->propertyAccessor->isReadable($entity, $propertyPath)) {
            return (bool) $this->propertyAccessor->getValue($entity, $propertyPath);
        }

        return false;
    }

    /**
     * @param object|class-string $objectOrClass
     *
     * @return class-string
     */
    private function getBaseClassName(object|string $objectOrClass): string
    {
        if (\is_object($objectOrClass)) {
            return self::resolveClass($objectOrClass);
        }

        return $objectOrClass;
    }

    private function setSearchables(): void
    {
        $this->searchables = array_unique(array_column($this->configuration->get('indices'), 'class'));
    }

    private function setAggregatorsAndEntitiesAggregators(): void
    {
        $this->entitiesAggregators = [];
        $this->aggregators = [];

        foreach ($this->configuration->get('indices') as $index) {
            $className = $index['class'];

            if (is_subclass_of($className, Aggregator::class)) {
                foreach ($className::getEntities() as $entityClass) {
                    $this->entitiesAggregators[$entityClass] ??= [];
                    $this->entitiesAggregators[$entityClass][] = [
                        'class' => $className,
                        'index' => $index['name'],
                    ];
                    $this->aggregators[] = (string) $className;
                }
            }
        }

        $this->aggregators = array_unique($this->aggregators);
    }

    /**
     * @param array{
     *     name: non-empty-string,
     *     enable_serializer_groups: bool,
     *     serializer_groups: array<string>,
     *     primary_key: string,
     * } $indexConfig
     * @param array<array{
     *     object: object,
     *     provider: DataProviderInterface,
     *     original_source: object
     * }> $items
     */
    private function batchProcess(array $indexConfig, array $items): array
    {
        $batch = [];
        $indexName = $indexConfig['name'];
        $prefixedIndexName = $this->configuration->get('prefix').$indexName;

        $normalizationContext = [];
        if (true === $indexConfig['enable_serializer_groups']) {
            $normalizationContext['groups'] = $indexConfig['serializer_groups'];
        }

        foreach (array_chunk($items, $this->configuration->get('batchSize')) as $chunk) {
            $searchableChunk = [];

            foreach ($chunk as $item) {
                $object = $item['object'];
                $provider = $item['provider'];
                $originalSource = $item['original_source'];

                $searchableChunk[] = new SearchableObject(
                    $prefixedIndexName,
                    $indexConfig['primary_key'],
                    $object,
                    $provider->normalizeIdentifiers($provider->getIdentifierValues($originalSource)),
                    $this->normalizer,
                    $normalizationContext,
                );
            }

            $response = $this->engine->index($searchableChunk);

            if ([] !== $response) {
                $batch[] = $response;
            }
        }

        return $batch;
    }

    /**
     * The index configured for this class, or for the closest class it extends.
     *
     * @param class-string $className
     *
     * @return array<string, mixed>
     *
     * @throws NotSearchableException
     */
    private function indexConfig(string $className): array
    {
        $indexes = new Collection($this->getConfiguration()->get('indices'));
        $index = $indexes->firstWhere('class', $className);

        // class_parents() lists ancestors nearest first, so a class configured closer in the
        // hierarchy wins over one configured earlier in the configuration.
        foreach (array_keys(class_parents($className) ?: []) as $parent) {
            if (\is_array($index)) {
                break;
            }

            $index = $indexes->firstWhere('class', $parent);
        }

        $index ??= $indexes->first(static fn (array $index): bool => is_subclass_of($className, $index['class']));

        if (!\is_array($index)) {
            throw new NotSearchableException($className);
        }

        return $index;
    }

    private function assertIsSearchable(string $className): void
    {
        if (!$this->isSearchable($className)) {
            throw new NotSearchableException($className);
        }
    }

    /**
     * Returns ALL index configurations that apply to this entity.
     */
    private function getIndicesForEntity(object $entity): array
    {
        $className = $this->getBaseClassName($entity);
        $matchingConfigs = [];

        foreach ($this->configuration->get('indices') as $config) {
            $configClass = $config['class'];

            if ($className === $configClass || is_subclass_of($className, $configClass)) {
                $matchingConfigs[] = $config;
            }

            if (isset($this->entitiesAggregators[$className])) {
                foreach ($this->entitiesAggregators[$className] as $aggInfo) {
                    if ($aggInfo['class'] === $configClass && $aggInfo['index'] === $config['name']) {
                        $matchingConfigs[] = $config;
                    }
                }
            }
        }

        return $matchingConfigs;
    }

    private static function resolveClass(object $object): string
    {
        static $resolver;

        $resolver ??= (static function () {
            // Native lazy objects compatibility
            if (PHP_VERSION_ID >= 80400 && class_exists(LegacyReflectionFields::class)) {
                return fn (object $object) => $object::class;
            }

            // Doctrine ORM v3+ compatibility
            if (class_exists(DefaultProxyClassNameResolver::class)) {
                return fn (object $object) => DefaultProxyClassNameResolver::getClass($object);
            }

            // Legacy Doctrine ORM compatibility
            return fn (object $object) => ClassUtils::getClass($object); // @codeCoverageIgnore
        })();

        return $resolver($object);
    }
}
