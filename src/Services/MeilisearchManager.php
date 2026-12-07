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
use Meilisearch\Contracts\FacetSearchQuery;
use Meilisearch\Contracts\Task;
use Meilisearch\Exceptions\ExceptionInterface;
use Meilisearch\Search\FacetSearchResult;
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

    public function index(object|array $searchable/* , bool $removeUnindexable = false */): array
    {
        // Read positionally so that the parameter can be declared for real in the next major
        // without breaking every implementation of SearchManagerInterface today.
        $removeUnindexable = 2 <= \func_num_args() && (bool) func_get_arg(1);

        $searchable = \is_array($searchable) ? $searchable : [$searchable];
        $batches = [];
        $unindexable = [];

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
                    // An entity that no longer qualifies has to LEAVE the index that rejected it,
                    // which only the caller can know: on an update it must go, on a first persist
                    // there is nothing to remove and asking would be a wasted request (#379, #410).
                    // Every index carries its own index_if, so the removal is recorded against the
                    // one that rejected the entity: the others may still hold it legitimately.
                    if ($removeUnindexable) {
                        $unindexable[$indexName][] = $this->searchableObjectForRemoval($entity, $indexConfig, $provider);
                    }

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

        if ([] !== $unindexable) {
            // A removal is reported by index uid, holding every task for that index, where this
            // method answers with a list of single-index maps. Each task becomes its own entry.
            $removals = [];

            foreach ($this->removeBatches($unindexable) as $indexUid => $tasks) {
                foreach ($tasks as $task) {
                    $removals[] = [$indexUid => $task];
                }
            }

            $responses[] = $removals;
        }

        return [] === $responses ? [] : array_merge(...$responses);
    }

    public function remove(object|array $searchable): array
    {
        $searchable = \is_array($searchable) ? $searchable : [$searchable];
        $batches = [];

        foreach ($searchable as $entity) {
            $matchingIndices = $this->getIndicesForEntity($entity);

            foreach ($matchingIndices as $indexConfig) {
                $indexName = $indexConfig['name'];
                $baseClass = $this->getBaseClassName($entity);
                $provider = $this->dataProviderRegistry->getDataProvider($indexName, $baseClass);

                $batches[$indexName][] = $this->searchableObjectForRemoval($entity, $indexConfig, $provider);
            }
        }

        return $this->removeBatches($batches);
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
     * @return SearchResults<T>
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

        $dataProvider = $this->dataProviderRegistry->getDataProvider($index['name'], $baseClassName);
        $loadedObjects = $dataProvider->loadByIdentifiers($identifiers);

        $objectsById = [];
        foreach ($loadedObjects as $object) {
            $key = (string) $dataProvider->normalizeIdentifiers($dataProvider->getIdentifierValues($object));
            $objectsById[$key] = $object;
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
            if (!$object instanceof $className) {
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

    public function facetSearch(string $className, FacetSearchQuery $query): FacetSearchResult
    {
        $this->assertIsSearchable($className);

        return $this->engine->facetSearch($this->searchableAs($className), $query);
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
     * The document an entity has in one index, carrying only what a deletion needs.
     *
     * @param array{name: non-empty-string, primary_key: string} $indexConfig
     */
    private function searchableObjectForRemoval(object $entity, array $indexConfig, DataProviderInterface $provider): SearchableObject
    {
        return new SearchableObject(
            $this->configuration->get('prefix').$indexConfig['name'],
            $indexConfig['primary_key'],
            $entity,
            $provider->normalizeIdentifiers($provider->getIdentifierValues($entity)),
            $this->normalizer,
            ['groups' => []]
        );
    }

    /**
     * @param array<non-empty-string, list<SearchableObject>> $batches
     *
     * @return array<non-empty-string, list<Task>>
     */
    private function removeBatches(array $batches): array
    {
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
