<?php

declare(strict_types=1);

namespace Meilisearch\Bundle;

use Meilisearch\Bundle\Exception\LogicException;
use Meilisearch\Client;
use Meilisearch\Contracts\CancelTasksQuery;
use Meilisearch\Contracts\DeleteTasksQuery;
use Meilisearch\Contracts\FacetSearchQuery;
use Meilisearch\Contracts\Http;
use Meilisearch\Contracts\Task;
use Meilisearch\Contracts\TasksQuery;
use Meilisearch\Contracts\TasksResults;
use Meilisearch\Endpoints\Index;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\TimeOutException;
use Meilisearch\Search\FacetSearchResult;

use function Meilisearch\partial;

/**
 * @phpstan-type SearchResponse array{
 *     hits: array<int, mixed>,
 *     query: string,
 *     processingTimeMs: int,
 *     limit?: int,
 *     offset?: int,
 *     estimatedTotalHits?: int,
 *     nbHits?: int,
 *     page?: int,
 *     hitsPerPage?: int,
 *     totalHits?: int,
 *     totalPages?: int,
 *     semanticHitCount?: int,
 *     facetDistribution?: array<string, mixed>,
 *     facetStats?: array<string, mixed>,
 *     requestUid?: non-empty-string
 * }
 * @phpstan-type IndexStats array{
 *     numberOfDocuments: int,
 *     indexSize: int,
 *     usedIndexSize: int,
 *     rawDocumentDbSize: int,
 *     avgDocumentSize: int,
 *     isIndexing: bool,
 *     numberOfEmbeddings: int,
 *     numberOfEmbeddedDocuments: int,
 *     fieldDistribution: array<string, int>
 * }
 * @phpstan-type Stats array{
 *     databaseSize: int,
 *     usedDatabaseSize: int,
 *     lastUpdate: non-empty-string|null,
 *     indexes: array<non-empty-string, IndexStats>
 * }
 * @phpstan-type Health array{status: non-empty-string}
 * @phpstan-type Version array{commitSha: string, commitDate: string, pkgVersion: non-empty-string}
 */
final class Engine
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Add new objects to an index.
     * This method allows you to create records on your index by sending one or more objects.
     * Each object contains a set of attributes and values, which represents a full record on an index.
     *
     * @param SearchableObject|array<SearchableObject> $searchableObjects
     *
     * @return array<non-empty-string, Task>
     *
     * @throws ApiException
     */
    public function index(SearchableObject|array $searchableObjects): array
    {
        if ($searchableObjects instanceof SearchableObject) {
            $searchableObjects = [$searchableObjects];
        }

        $data = [];

        foreach ($searchableObjects as $object) {
            $searchableArray = $object->getSearchableArray();

            if ([] === $searchableArray) {
                continue;
            }

            $indexUid = $object->getIndexUid();

            $data[$indexUid] ??= ['primaryKey' => $object->getPrimaryKey(), 'documents' => []];
            $data[$indexUid]['documents'][] = $searchableArray + [$object->getPrimaryKey() => $this->normalizeId($object->getIdentifier())];
        }

        $result = [];
        foreach ($data as $indexUid => $batch) {
            $result[$indexUid] = $this->wrapTask(
                $this->client
                    ->index($indexUid)
                    ->addDocuments($batch['documents'], $batch['primaryKey'])
            );
        }

        return $result;
    }

    /**
     * Remove objects from an index using their object UIDs.
     * This method enables you to remove one or more objects from an index.
     *
     * @param SearchableObject|array<SearchableObject> $searchableObjects
     *
     * @return array<non-empty-string, list<Task>>
     */
    public function remove(SearchableObject|array $searchableObjects): array
    {
        if ($searchableObjects instanceof SearchableObject) {
            $searchableObjects = [$searchableObjects];
        }

        $data = [];

        foreach ($searchableObjects as $object) {
            $indexUid = $object->getIndexUid();

            $data[$indexUid] ??= [];
            $data[$indexUid][] = $this->normalizeId($object->getIdentifier());
        }

        $result = [];
        foreach ($data as $indexUid => $ids) {
            $result[$indexUid] = [$this->removeDocuments($indexUid, $ids)];
        }

        return $result;
    }

    /**
     * Remove documents from a single index by their ids.
     *
     * Unlike {@see self::remove()} this never touches the source entity: only the
     * already-resolved document ids are needed, which is what the async removal
     * path relies on to delete documents of already-deleted entities.
     *
     * @param non-empty-string $indexUid
     * @param list<int|string> $ids
     *
     * @throws ApiException
     */
    public function removeDocuments(string $indexUid, array $ids): Task
    {
        return $this->wrapTask($this->client->index($indexUid)->deleteDocuments($ids));
    }

    /**
     * Remove the documents of an index matching a filter.
     *
     * @param non-empty-string    $indexUid
     * @param string|array<mixed> $filter
     *
     * @throws ApiException
     */
    public function deleteDocumentsByFilter(string $indexUid, string|array $filter): Task
    {
        return $this->wrapTask($this->client->index($indexUid)->deleteDocuments(['filter' => $filter]));
    }

    /**
     * Clear the records of an index.
     * This method enables you to delete an index’s contents (records).
     * Will fail if the index does not exist.
     *
     * @throws ApiException
     */
    public function clear(string $indexUid): Task
    {
        return $this->wrapTask($this->client->index($indexUid)->deleteAllDocuments());
    }

    /**
     * Delete an index and its content.
     */
    public function delete(string $indexUid): Task
    {
        return $this->wrapTask($this->client->deleteIndex($indexUid));
    }

    /**
     * Compact an index to reclaim the space of its fragmented database.
     */
    public function compact(string $indexUid): Task
    {
        return $this->wrapTask($this->http()->post('/indexes/'.$indexUid.'/compact'));
    }

    /**
     * Method used for querying an index.
     *
     * @param array<mixed> $searchParams
     *
     * @return SearchResponse
     */
    public function search(string $query, string $indexUid, array $searchParams): array
    {
        return $this->client->index($indexUid)->rawSearch('' !== $query ? $query : null, $this->verbatim($searchParams));
    }

    /**
     * Run several searches in one request.
     *
     * @param list<array<string, mixed>> $queries each already carrying its own indexUid
     *
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function multiSearch(array $queries): array
    {
        return $this->client->multiSearch(array_map(
            static fn (array $query): VerbatimMultiSearchQuery => new VerbatimMultiSearchQuery($query),
            $queries,
        ));
    }

    /**
     * Search the values of one facet of an index.
     *
     * @throws ApiException
     */
    public function facetSearch(string $indexUid, FacetSearchQuery $query): FacetSearchResult
    {
        return $this->client->index($indexUid)->facetSearch($query);
    }

    /**
     * Search the index and returns the number of results.
     *
     * @param array<mixed> $searchParams
     */
    /**
     * The engine ranks at most `pagination.maxTotalHits` documents per query, 1000 by default, and
     * since Meilisearch 1.59.0 reports no more than that as the total, so a count saturates there.
     */
    public function count(string $query, string $indexName, array $searchParams): int
    {
        // Hits on a page are not matches in the index: a search returns at most `limit` of them,
        // which defaults to 20, plus an estimate of the rest. `hitsPerPage` switches the engine to
        // the exhaustive count it reports as `totalHits`, and asking for none of the hits keeps
        // the response empty.
        $response = $this->client->index($indexName)->search($query, $this->verbatim(['hitsPerPage' => 0] + $searchParams));
        $totalHits = $response->getTotalHits();

        if (null === $totalHits) {
            throw new LogicException(\sprintf('There is no "totalHits" key in the search results of index "%s".', $indexName));
        }

        return $totalHits;
    }

    /**
     * The 1.x client sends search parameters as they are and only accepts arrays.
     *
     * @param array<mixed> $searchParams
     *
     * @return array<mixed>|VerbatimSearchQuery
     */
    private function verbatim(array $searchParams): array|VerbatimSearchQuery
    {
        return class_exists(Index::class) ? new VerbatimSearchQuery($searchParams) : $searchParams;
    }

    /**
     * Get the database stats and the stats of every index.
     *
     * @return Stats
     *
     * @throws ApiException
     */
    public function stats(): array
    {
        return $this->http()->get('/stats');
    }

    /**
     * Create a dump of the whole instance.
     *
     * @throws ApiException
     */
    public function createDump(): Task
    {
        return $this->wrapTask($this->client->createDump());
    }

    /**
     * Create a snapshot of the whole instance.
     *
     * @throws ApiException
     */
    public function createSnapshot(): Task
    {
        return $this->wrapTask($this->client->createSnapshot());
    }

    /**
     * Get the health of the Meilisearch server.
     *
     * @return Health
     *
     * @throws ApiException
     */
    public function health(): array
    {
        return $this->http()->get('/health');
    }

    /**
     * Get the version of the Meilisearch server.
     *
     * @return Version
     *
     * @throws ApiException
     */
    public function version(): array
    {
        return $this->http()->get('/version');
    }

    private function normalizeId(\Stringable|string|int $id): string|int
    {
        if (\is_object($id)) {
            return (string) $id;
        }

        return $id;
    }

    public function getTasks(TasksQuery $query): TasksResults
    {
        $results = $this->client->getTasks($query);

        // The client answers with Task objects on one end of the constraint and raw arrays on the
        // other, so the rows are wrapped here and every caller sees the same type.
        return new TasksResults([
            'results' => array_map($this->wrapTask(...), $results->getResults()),
            'from' => $results->getFrom(),
            'limit' => $results->getLimit(),
            'next' => $results->getNext(),
            'total' => $results->getTotal(),
        ]);
    }

    public function cancelTasks(CancelTasksQuery $query): Task
    {
        return $this->wrapTask($this->client->cancelTasks($query));
    }

    public function deleteTasks(DeleteTasksQuery $query): Task
    {
        return $this->wrapTask($this->client->deleteTasks($query));
    }

    private function wrapTask(Task|array $task): Task
    {
        if ($task instanceof Task) {
            return $task;
        }

        return Task::fromArray($task, partial(self::waitTask(...), $this->http()));
    }

    private function http(): Http
    {
        return (new \ReflectionObject($this->client))->getProperty('http')->getValue($this->client);
    }

    /**
     * @internal
     *
     * @throws TimeOutException
     */
    public static function waitTask(Http $http, int $taskUid, int $timeoutInMs, int $intervalInMs): Task
    {
        $timeoutTemp = 0;

        while ($timeoutInMs > $timeoutTemp) {
            $task = Task::fromArray($http->get('/tasks/'.$taskUid), partial(self::waitTask(...), $http));

            if ($task->isFinished()) {
                return $task;
            }

            $timeoutTemp += $intervalInMs;
            usleep(1000 * $intervalInMs);
        }

        throw new TimeOutException();
    }
}
