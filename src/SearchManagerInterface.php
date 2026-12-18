<?php

declare(strict_types=1);

namespace Meilisearch\Bundle;

use Meilisearch\Bundle\Contracts\SearchQuery;
use Meilisearch\Bundle\Exception\NotSearchableException;
use Meilisearch\Bundle\Model\Aggregator;
use Meilisearch\Bundle\Model\SearchResults;
use Meilisearch\Contracts\FacetSearchQuery;
use Meilisearch\Contracts\Task;
use Meilisearch\Exceptions\ExceptionInterface;
use Meilisearch\Search\FacetSearchResult;

/**
 * @phpstan-import-type SearchResponse from Engine
 */
interface SearchManagerInterface
{
    public const RESULT_KEY_HITS = 'hits';

    /**
     * @param object|class-string $className
     */
    public function isSearchable(object|string $className): bool;

    /**
     * @param class-string $className
     *
     * @return non-empty-string
     *
     * @throws NotSearchableException
     */
    public function searchableAs(string $className): string;

    public function getConfiguration(): Collection;

    /**
     * A second, positional `bool $removeUnindexable` argument is read by the implementation:
     * it removes an entity that no longer satisfies its index's `index_if` from that index
     * instead of skipping it. It is commented out of the signature so that implementations of
     * this interface keep working, and becomes a real parameter in the next major version.
     *
     * @param object|array<object> $searchable
     *
     * @return list<array<non-empty-string, Task>>
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function index(object|array $searchable/* , bool $removeUnindexable = false */): array;

    /**
     * @param object|array<object> $searchable
     *
     * @return array<non-empty-string, list<Task>>
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function remove(object|array $searchable): array;

    /**
     * @param class-string $className
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function clear(string $className): Task;

    /**
     * Remove the documents of a class matching a Meilisearch filter.
     *
     * The filter attributes must be in the index's filterableAttributes.
     *
     * @param class-string                                                                       $className
     * @param non-empty-string|non-empty-list<non-empty-string|non-empty-list<non-empty-string>> $filter
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function removeBy(string $className, string|array $filter): Task;

    /**
     * Edit the documents of a class in place, with a function evaluated on the server.
     *
     * The function reads and writes the indexed DOCUMENT, so what it writes is only as durable
     * as the next reindex: a field a normalizer also produces is overwritten the next time the
     * entity is indexed. It is meant for values the database does not own.
     *
     * `$options` takes Meilisearch's own `filter` and `context`. The filter attributes must be
     * in the index's filterableAttributes. What leaving the filter out reaches depends on who
     * else writes to the index. A configuration that is not class scoped, sharing its index with
     * a sibling configuration that is, is refused outright. A class that owns its index gets no
     * class filter added, because every document in that index is already its own. A class that
     * does not own it - a subclass of a class-scoped hierarchy, or a configuration sharing an
     * index name with another - has the class filter added here when the index is class scoped,
     * and so edits its own documents only. On an index shared by configurations that are NONE of
     * them class scoped there is no class filter to add, so the edit reaches every document in
     * the index, the siblings' included.
     *
     * The feature is experimental on the Meilisearch side and has to be enabled on the instance,
     * through `PATCH /experimental-features` with `editDocumentsByFunction`. Until it is, the
     * engine answers `feature_not_enabled` and that error is raised as it is.
     *
     * @param class-string     $className
     * @param non-empty-string $function
     * @param array<mixed>     $options
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function updateByFunction(string $className, string $function, array $options = []): Task;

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
    public function multiSearch(array $queries): array;

    /**
     * @param non-empty-string $indexName
     *
     * @throws ExceptionInterface
     */
    public function deleteByIndexName(string $indexName): Task;

    /**
     * @param class-string $className
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function delete(string $className): Task;

    /**
     * @template T of object
     *
     * @param class-string<T> $className
     * @param array<mixed>    $searchParams
     *
     * @return ($className is class-string<Aggregator> ? SearchResults<object> : SearchResults<T>)
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function search(string $className, string $query = '', array $searchParams = []): SearchResults;

    /**
     * @param class-string $className
     * @param array<mixed> $searchParams
     *
     * @return SearchResponse
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function rawSearch(string $className, string $query = '', array $searchParams = []): array;

    /**
     * Search the values of one facet of the index this class is searchable in.
     *
     * Facet hits are values and their counts, so there is nothing to map back to entities:
     * the client's own result is returned as it is.
     *
     * @param class-string $className
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function facetSearch(string $className, FacetSearchQuery $query): FacetSearchResult;

    /**
     * Counts every match, up to the index's `pagination.maxTotalHits` setting, 1000 by default.
     *
     * @param class-string $className
     * @param array<mixed> $searchParams
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     */
    public function count(string $className, string $query = '', array $searchParams = []): int;
}
