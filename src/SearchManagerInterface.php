<?php

declare(strict_types=1);

namespace Meilisearch\Bundle;

use Meilisearch\Bundle\Contracts\SearchQuery;
use Meilisearch\Bundle\Exception\NotSearchableException;
use Meilisearch\Bundle\Model\Aggregator;
use Meilisearch\Bundle\Model\SearchResults;
use Meilisearch\Contracts\FacetSearchQuery;
use Meilisearch\Contracts\SimilarDocumentsQuery;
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
     * Search the index of a class for the documents nearest one of its documents.
     *
     * The hits are hydrated into entities and ordered as the engine ranked them, the way
     * search() returns them. The query names the document to find neighbours of by its
     * Meilisearch document id, which for this bundle is the index's primary_key value, and the
     * embedder to rank by; a filter it carries is narrowed to the class, never replaced.
     *
     * The index needs that embedder configured - an `embedders` key in the index's settings
     * reaches it - and the engine answers with an error until it is.
     *
     * @param class-string<T> $className
     *
     * @return SearchResults<T>
     *
     * @throws NotSearchableException
     * @throws ExceptionInterface
     *
     * @template T of object
     */
    public function searchSimilar(string $className, SimilarDocumentsQuery $query): SearchResults;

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
