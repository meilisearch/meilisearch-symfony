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
use Meilisearch\Bundle\Exception\LogicException;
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
    private const SEARCH_PARAM_ATTRIBUTES_TO_RETRIEVE = 'attributesToRetrieve';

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

                $batches[$indexName] ??= [
                    'config' => $indexConfig,
                    'items' => [],
                    'scopes' => [],
                ];

                // One entity reaches one index through every configuration that matches it: its
                // own, a parent's, an aggregator listing it. Those writes carry the identifier of
                // the same entity, so they are one document, and addDocuments() replaces the whole
                // document - the attribute has to ride on each of them or the last write drops it.
                // ??= keeps the first attribute asked for, so an unscoped configuration never
                // clears one and a document no configuration scopes keeps null.
                $batches[$indexName]['scopes'][spl_object_id($entity)] ??= $indexConfig['class_scoping_attribute'] ?? null;

                // Two configurations can select one entity in the same shape - as itself, or
                // through one aggregator - and that is one write, not two.
                $documentKey = spl_object_id($entity)."\0".($objectToIndex === $entity ? '' : $configClass);

                $batches[$indexName]['items'][$documentKey] ??= [
                    'object' => $objectToIndex,
                    'provider' => $provider,
                    'original_source' => $entity,
                ];
            }
        }

        $responses = [];
        foreach ($batches as $batch) {
            $responses[] = $this->batchProcess($batch['config'], $batch['items'], $batch['scopes']);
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
        $this->assertCannotReachAScopedSibling($className, 'clear', 'drop the whole index with deleteByIndexName()');

        $filter = $this->classFilter($className);

        // The configured class matches every document of its index, so emptying it is equivalent
        // and cheaper - and unlike a filter it also reaches documents indexed before scoping.
        if (null === $filter || $this->ownsItsIndex($className)) {
            return $this->engine->clear($this->searchableAs($className));
        }

        return $this->engine->deleteDocumentsByFilter($this->searchableAs($className), $filter);
    }

    public function deleteByIndexName(string $indexName): Task
    {
        return $this->engine->delete($indexName);
    }

    /**
     * @param non-empty-string|non-empty-list<non-empty-string|non-empty-list<non-empty-string>> $filter
     */
    public function removeBy(string $className, string|array $filter): Task
    {
        $this->assertIsSearchable($className);
        $this->assertCannotReachAScopedSibling($className, 'remove documents by filter for');

        $classFilter = $this->classFilter($className);
        $isEmptyFilter = $this->isBlankFilter($filter);

        // Scoped to this class's own documents when the index is shared, or the caller's filter
        // would also reach the documents of its siblings. Skip an empty filter so Meilisearch
        // rejects it consistently instead of turning it into a filter matching all of $className.
        if (!$isEmptyFilter && null !== $classFilter && !$this->ownsItsIndex($className)) {
            // Spread rather than nest: a nested array is an OR GROUP, so wrapping the caller's
            // array would turn their AND into an OR.
            $filter = \is_array($filter) ? [$classFilter, ...$filter] : [$classFilter, $filter];
        }

        return $this->engine->deleteDocumentsByFilter($this->searchableAs($className), $filter);
    }

    private function isBlankFilter(mixed $filter): bool
    {
        if (\is_string($filter)) {
            return 1 === preg_match('/^\s*$/u', $filter);
        }

        if (!\is_array($filter)) {
            return false;
        }

        foreach ($filter as $operand) {
            if (!$this->isBlankFilter($operand)) {
                return false;
            }
        }

        return true;
    }

    public function delete(string $className): Task
    {
        $this->assertIsSearchable($className);

        $index = $this->indexConfig($className);

        if (null !== ($index['class_scoping_attribute'] ?? null) && !$this->ownsItsIndex($className)) {
            throw new LogicException(\sprintf('Cannot delete the index of "%s": it is shared with the other subclasses of "%s". Use clear() to remove only its own documents, or deleteByIndexName() to drop the whole index.', $className, $index['class']));
        }

        $this->assertCannotReachAScopedSibling($className, 'delete the index of', 'drop it with deleteByIndexName()');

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

        $response = $this->engine->search($query, $this->searchableAs($className), $this->hydratingSearchParams($className, $searchParams) + ['limit' => $this->configuration->get('nbResults')]);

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
                + $this->hydratingSearchParams($searchQuery->className, $searchQuery->searchParams)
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

            // **SearchResults<T> STAYS TRUE TO ITS TYPE PARAMETER, SCOPED OR NOT.** An index
            // configured for a parent class holds every subclass that resolves to it, so an
            // unscoped engine also matches the siblings of the class being searched. A scoped
            // engine does not - but a document can still be stale, written for one class while
            // its identifier now loads another, and the filter cannot know that. Either way the
            // object is not what the caller asked for, so it is dropped: a short page beats a
            // result of the wrong type. The engine's count is unchanged, and on the one path
            // where it would disagree it was already wrong.
            // An aggregator's hits are the entities it wraps. isInSearchedScope() accepts those
            // entities, so loading them through their own providers keeps the page.
            if (!self::isInSearchedScope($object, $className, $index['class'])) {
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

        return $this->engine->search($query, $this->searchableAs($className), $this->applyClassFilter($className, $searchParams));
    }

    public function facetSearch(string $className, FacetSearchQuery $query): FacetSearchResult
    {
        $this->assertIsSearchable($className);

        $classFilter = $this->classFilter($className);

        if (null !== $classFilter) {
            $query = clone $query;
            $existing = $query->toArray()['filter'] ?? [];
            $query->setFilter([...$existing, $classFilter]);
        }

        return $this->engine->facetSearch($this->searchableAs($className), $query);
    }

    public function count(string $className, string $query = '', array $searchParams = []): int
    {
        $this->assertIsSearchable($className);

        return $this->engine->count($query, $this->searchableAs($className), $this->applyClassFilter($className, $searchParams));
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
     * Whether a hydrated object is one the caller asked for.
     *
     * **AN AGGREGATOR INDEX HYDRATES THE ENTITIES IT WRAPS**, so the searched class is the wrapper
     * and never the object's own type; dropping on `instanceof` alone would discard every result
     * such an index returns. The same seam makes its documents carry the entity's hierarchy
     * rather than the aggregator's - see classFilter().
     *
     * @param class-string $className  the class the caller searched for
     * @param class-string $configured the class this index was configured for
     */
    private static function isInSearchedScope(object $object, string $className, string $configured): bool
    {
        if ($object instanceof $className) {
            return true;
        }

        if ($className !== $configured || !is_subclass_of($configured, Aggregator::class)) {
            return false;
        }

        foreach ($configured::getEntities() as $entity) {
            if ($object instanceof $entity) {
                return true;
            }
        }

        return false;
    }

    /**
     * The object a document is scoped by.
     *
     * An aggregator is an indexing detail, so a document is scoped by the entity inside it -
     * which is what classFilter() asks for - whether the bundle wrapped that entity or the
     * caller handed over the aggregator already built.
     */
    private static function scopedSource(object $source): object
    {
        return $source instanceof Aggregator ? $source->getEntity() : $source;
    }

    /**
     * The names an indexed object answers to: its class, the classes it extends and the
     * interfaces it implements. Filtering an index on any one of them matches the document, so
     * searching a parent class - or an interface an index was configured for - still returns it.
     *
     * @return list<string>
     */
    private static function classHierarchy(object $object): array
    {
        $className = self::resolveClass($object);

        return [
            $className,
            ...array_keys(class_parents($className) ?: []),
            ...array_keys(class_implements($className) ?: []),
        ];
    }

    /**
     * Whether every document of the index belongs to $className's hierarchy: it is the class the
     * index was configured for, and no other configuration declares the same index name.
     */
    private function ownsItsIndex(string $className): bool
    {
        $index = $this->indexConfig($className);

        if ($className !== $index['class']) {
            return false;
        }

        // An index name may be declared more than once, for unrelated classes. Those documents
        // are not this class's to empty or drop, and the class hierarchy says nothing about them.
        $sharing = (new Collection($this->getConfiguration()->get('indices')))
            ->filter(static fn (array $other): bool => $other['name'] === $index['name'])
            ->count();

        return 1 === $sharing;
    }

    /**
     * @return class-string|null the configuration scoping this class's index, when this class's
     *                           own configuration carries no attribute to tell its documents apart
     */
    private function scopedSibling(string $className): ?string
    {
        $index = $this->indexConfig($className);

        if (null !== ($index['class_scoping_attribute'] ?? null)) {
            return null;
        }

        foreach ($this->getConfiguration()->get('indices') as $other) {
            if ($other['name'] === $index['name'] && null !== ($other['class_scoping_attribute'] ?? null)) {
                return $other['class'];
            }
        }

        return null;
    }

    /**
     * A configuration that opted out of scoping writes documents carrying no class attribute, so
     * it has nothing to filter on and a removal it makes reaches the whole index. That stays its
     * own business on an index no configuration scopes. It stops being so once a sibling scopes
     * the same index: those documents were promised isolation, and this configuration cannot keep
     * the promise, so it is refused rather than allowed to destroy them silently (#510).
     */
    private function assertCannotReachAScopedSibling(string $className, string $action, ?string $alternative = null): void
    {
        $sibling = $this->scopedSibling($className);

        if (null === $sibling) {
            return;
        }

        throw new LogicException(\sprintf('Cannot %s "%s": its index is shared with "%s", which is class scoped while "%s" is not, so this would also reach "%s"\'s documents. Set "class_scoping" on "%s" as well%s.', $action, $className, $sibling, $className, $sibling, $className, null === $alternative ? '' : ', or '.$alternative));
    }

    /**
     * @return non-empty-string|null the filter matching only $className's documents, or null when
     *                               its index is not class scoped
     */
    private function classFilter(string $className): ?string
    {
        $index = $this->indexConfig($className);
        $attribute = $index['class_scoping_attribute'] ?? null;

        if (null === $attribute) {
            return null;
        }

        // PHP reads a name with or without its leading separator as the same class, so both reach
        // here - but a stored hierarchy is built from ::class and class_parents(), which never
        // carry one, and a filter value that does matches nothing.
        $className = ltrim($className, '\\');

        // An aggregator is an indexing detail: its documents carry the hierarchy of the entity
        // they wrap, never the wrapper's, so filtering on the aggregator itself would match
        // nothing. Ask for the entities it aggregates instead.
        if ($className === $index['class'] && is_subclass_of($className, Aggregator::class)) {
            $entities = $className::getEntities();

            if ([] !== $entities) {
                return $attribute.' IN ["'.implode('", "', array_map(
                    static fn (string $entity): string => addcslashes($entity, '\\"'),
                    $entities,
                )).'"]';
            }
        }

        return $attribute.' = "'.addcslashes($className, '\\"').'"';
    }

    /**
     * @param array<mixed> $searchParams
     *
     * @return array<mixed>
     */
    /**
     * The search parameters of a path that hydrates. hydrate() identifies each hit by the
     * configured primary key, and the engine honours a projection exactly as given, so a
     * projection that leaves the key out would return hits that cannot be identified and are
     * dropped one by one. rawSearch() and count() do not hydrate and keep the projection as the
     * caller wrote it.
     *
     * @param class-string         $className
     * @param array<string, mixed> $searchParams
     *
     * @return array<string, mixed>
     */
    private function hydratingSearchParams(string $className, array $searchParams): array
    {
        $projection = $searchParams[self::SEARCH_PARAM_ATTRIBUTES_TO_RETRIEVE] ?? null;

        // No projection means every attribute comes back, the key among them. A projection of
        // ['*'] says the same thing explicitly.
        if (\is_array($projection) && !\in_array('*', $projection, true)) {
            $primaryKey = $this->indexConfig($this->getBaseClassName($className))['primary_key'];

            if (!\in_array($primaryKey, $projection, true)) {
                $searchParams[self::SEARCH_PARAM_ATTRIBUTES_TO_RETRIEVE] = [...array_values($projection), $primaryKey];
            }
        }

        return $this->applyClassFilter($className, $searchParams);
    }

    private function applyClassFilter(string $className, array $searchParams): array
    {
        $filter = $this->classFilter($className);

        if (null === $filter) {
            return $searchParams;
        }

        $existing = $searchParams['filter'] ?? null;

        if (\is_array($existing)) {
            // Meilisearch reads the outer array as a conjunction, so appending narrows it.
            $searchParams['filter'] = [] === $existing ? $filter : [...$existing, $filter];
        } elseif (\is_string($existing) && '' !== $existing) {
            $searchParams['filter'] = '('.$existing.') AND '.$filter;
        } else {
            $searchParams['filter'] = $filter;
        }

        return $searchParams;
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
     *     class_scoping_attribute?: non-empty-string|null,
     * } $indexConfig
     * @param array<array{
     *     object: object,
     *     provider: DataProviderInterface,
     *     original_source: object
     * }> $items
     * @param array<int, non-empty-string|null> $scopes the attribute scoping each source object, by spl_object_id()
     */
    private function batchProcess(array $indexConfig, array $items, array $scopes): array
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
                $classAttribute = $scopes[spl_object_id($originalSource)];

                $searchableChunk[] = new SearchableObject(
                    $prefixedIndexName,
                    $indexConfig['primary_key'],
                    $object,
                    $provider->normalizeIdentifiers($provider->getIdentifierValues($originalSource)),
                    $this->normalizer,
                    $normalizationContext,
                    $classAttribute,
                    null !== $classAttribute ? self::classHierarchy(self::scopedSource($originalSource)) : [],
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
