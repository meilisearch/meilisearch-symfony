<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Debug;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Model\SearchResults;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Contracts\FacetSearchQuery;
use Meilisearch\Contracts\SimilarDocumentsQuery;
use Meilisearch\Contracts\Task;
use Meilisearch\Search\FacetSearchResult;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Records every call that reaches the engine, for the profiler panel.
 *
 * @phpstan-type TracedCall array{method: string, indexes: list<string>, query: string|null, params: array<mixed>, duration: float, memory: int, result: string}
 *
 * @author Antoine Makdessi <amakdessi@me.com>
 */
final class TraceableMeilisearchManager implements SearchManagerInterface, ResetInterface
{
    /**
     * @var list<TracedCall>
     */
    private array $calls = [];

    public function __construct(private readonly SearchManagerInterface $inner)
    {
    }

    public function isSearchable(object|string $className): bool
    {
        return $this->inner->isSearchable($className);
    }

    public function searchableAs(string $className): string
    {
        return $this->inner->searchableAs($className);
    }

    public function getConfiguration(): Collection
    {
        return $this->inner->getConfiguration();
    }

    public function index(object|array $searchable): array
    {
        return $this->trace(__FUNCTION__, fn (): array => $this->inner->index($searchable), $this->indexesOf($searchable));
    }

    public function remove(object|array $searchable): array
    {
        return $this->trace(__FUNCTION__, fn (): array => $this->inner->remove($searchable), $this->indexesOf($searchable));
    }

    public function clear(string $className): Task
    {
        return $this->trace(__FUNCTION__, fn (): Task => $this->inner->clear($className), $this->indexesOf($className));
    }

    /**
     * @param non-empty-string|non-empty-list<non-empty-string|non-empty-list<non-empty-string>> $filter
     */
    public function removeBy(string $className, string|array $filter): Task
    {
        return $this->trace(__FUNCTION__, fn (): Task => $this->inner->removeBy($className, $filter), $this->indexesOf($className));
    }

    public function multiSearch(array $queries): array
    {
        $indexes = [];

        foreach ($queries as $query) {
            $indexes[] = $query->className;
        }

        return $this->trace(__FUNCTION__, fn (): array => $this->inner->multiSearch($queries), $this->indexesOf($indexes));
    }

    public function deleteByIndexName(string $indexName): Task
    {
        return $this->trace(__FUNCTION__, fn (): Task => $this->inner->deleteByIndexName($indexName), [$indexName]);
    }

    public function delete(string $className): Task
    {
        return $this->trace(__FUNCTION__, fn (): Task => $this->inner->delete($className), $this->indexesOf($className));
    }

    public function search(string $className, string $query = '', array $searchParams = []): SearchResults
    {
        return $this->trace(
            __FUNCTION__,
            fn (): SearchResults => $this->inner->search($className, $query, $searchParams),
            $this->indexesOf($className),
            $query,
            $searchParams,
        );
    }

    public function rawSearch(string $className, string $query = '', array $searchParams = []): array
    {
        return $this->trace(
            __FUNCTION__,
            fn (): array => $this->inner->rawSearch($className, $query, $searchParams),
            $this->indexesOf($className),
            $query,
            $searchParams,
        );
    }

    public function facetSearch(string $className, FacetSearchQuery $query): FacetSearchResult
    {
        $params = $query->toArray();
        // The facet query is what a facet search looks for, so it belongs in the query column
        // rather than a second time among the parameters.
        $facetQuery = $params['facetQuery'] ?? null;
        unset($params['facetQuery']);

        return $this->trace(
            __FUNCTION__,
            fn (): FacetSearchResult => $this->inner->facetSearch($className, $query),
            $this->indexesOf($className),
            $facetQuery,
            $params,
        );
    }

    public function searchSimilar(string $className, SimilarDocumentsQuery $query): SearchResults
    {
        $params = $query->toArray();
        // The document the neighbours are of is what this search looks for, so it belongs in the
        // query column rather than a second time among the parameters.
        $id = $params['id'];
        unset($params['id']);

        return $this->trace(
            __FUNCTION__,
            fn (): SearchResults => $this->inner->searchSimilar($className, $query),
            $this->indexesOf($className),
            (string) $id,
            $params,
        );
    }

    public function count(string $className, string $query = '', array $searchParams = []): int
    {
        return $this->trace(
            __FUNCTION__,
            fn (): int => $this->inner->count($className, $query, $searchParams),
            $this->indexesOf($className),
            $query,
            $searchParams,
        );
    }

    /**
     * @return list<TracedCall>
     *
     * @internal read by MeilisearchDataCollector
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    public function reset(): void
    {
        $this->calls = [];
    }

    /**
     * @template T of SearchResults<object>|Task|FacetSearchResult|int|array<mixed>
     *
     * @param callable(): T        $call
     * @param list<string>         $indexes
     * @param array<string, mixed> $params
     *
     * @return T
     */
    private function trace(string $method, callable $call, array $indexes, ?string $query = null, array $params = [])
    {
        $startedAt = microtime(true);
        $memoryBefore = memory_get_usage();

        $record = function (string $outcome) use ($method, $indexes, $query, $params, $startedAt, $memoryBefore): void {
            $this->calls[] = [
                'method' => $method,
                'indexes' => $indexes,
                'query' => $query,
                'params' => $params,
                'duration' => (microtime(true) - $startedAt) * 1000,
                'memory' => memory_get_usage() - $memoryBefore,
                'result' => $outcome,
            ];
        };

        try {
            $result = $call();
        } catch (\Throwable $e) {
            // A call that threw is on the panel too: an exception is the one call a reader most
            // wants to see.
            $record(\sprintf('threw %s', get_debug_type($e)));

            throw $e;
        }

        $record($this->describe($result));

        return $result;
    }

    /**
     * The indexes a call touches, named as Meilisearch knows them.
     *
     * @param object|array<object>|list<class-string>|class-string $searchable
     *
     * @return list<string>
     */
    private function indexesOf(object|array|string $searchable): array
    {
        $indexes = [];

        foreach (\is_array($searchable) ? $searchable : [$searchable] as $one) {
            if (\is_object($one)) {
                $className = $one::class;
            } else {
                $className = $one;
            }

            if (!$this->inner->isSearchable($className)) {
                continue;
            }

            $indexes[] = $this->inner->searchableAs($className);
        }

        return array_values(array_unique($indexes));
    }

    /**
     * A short description rather than the result itself: a panel holding every hit of every search
     * is a second copy of the response in the profiler's storage.
     *
     * @param SearchResults<object>|Task|FacetSearchResult|int|array<mixed> $result
     */
    private function describe(SearchResults|Task|FacetSearchResult|int|array $result): string
    {
        if ($result instanceof SearchResults) {
            return \sprintf('%d hit(s)', $result->getHitsCount());
        }

        if ($result instanceof FacetSearchResult) {
            return \sprintf('%d facet hit(s)', $result->count());
        }

        if ($result instanceof Task) {
            return \sprintf('task #%d, %s', $result->getTaskUid(), $result->getStatus()->value);
        }

        if (\is_array($result)) {
            // A raw search answers with the whole response body, where counting the keys would
            // report the shape of the response rather than how much of the index it matched.
            if (\is_array($result[SearchManagerInterface::RESULT_KEY_HITS] ?? null)) {
                return \sprintf('%d hit(s)', \count($result[SearchManagerInterface::RESULT_KEY_HITS]));
            }

            return \sprintf('%d item(s)', \count($result));
        }

        return (string) $result;
    }
}
