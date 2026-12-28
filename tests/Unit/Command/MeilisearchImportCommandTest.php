<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Command;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Command\MeilisearchImportCommand;
use Meilisearch\Bundle\DataProvider\DataProviderInterface;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Services\SettingsUpdater;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Client;
use Meilisearch\Contracts\Task;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MeilisearchImportCommandTest extends TestCase
{
    // One poll is enough: the response timeout equals the interval between two of them
    private const SWAP_WITHOUT_SETTINGS = [
        'command' => 'meilisearch:import',
        '--indices' => 'posts',
        '--swap-indices' => true,
        '--no-update-settings' => true,
        '--response-timeout' => '50',
    ];

    /**
     * @var list<non-empty-string>
     */
    private array $sentRequests = [];

    /**
     * @var list<non-empty-string>
     */
    private array $deletedIndexes = [];

    private Collection $configuration;

    public function testAFailedSettingsUpdateStopsTheImport(): void
    {
        $applicationTester = $this->createApplicationTester();
        $exitCode = $applicationTester->run(['command' => 'meilisearch:import', '--indices' => 'posts']);

        self::assertStringContainsString(
            'Settings of the app_posts index couldn\'t be updated: Index `app_posts` not found.',
            $applicationTester->getDisplay(),
        );
        self::assertSame(1, $exitCode);

        // The import stops at the failed index: no documents are sent and no index is swapped.
        self::assertSame([
            'PUT /indexes/app_posts/settings/stop-words',
            'GET /tasks/1',
        ], $this->sentRequests);
    }

    public function testAFailedSettingsUpdateStopsTheImportBeforeAnyIndexIsSwapped(): void
    {
        $applicationTester = $this->createApplicationTester();
        $exitCode = $applicationTester->run(['command' => 'meilisearch:import', '--indices' => 'posts', '--swap-indices' => true]);

        self::assertStringContainsString(
            'Settings of the app_posts index couldn\'t be updated: Index `_tmp_app_posts` not found.',
            $applicationTester->getDisplay(),
        );
        self::assertSame(1, $exitCode);

        // Without --swap-indices nothing is swapped anyway; with it, reaching the end of the
        // command would swap the temporary indices into place.
        self::assertSame([
            'GET /tasks',
            'GET /indexes/_tmp_app_posts',
            'PUT /indexes/_tmp_app_posts/settings/stop-words',
            'GET /tasks/2',
        ], $this->sentRequests);
    }

    /**
     * @param array{message: string, code: string, type: string, link: string}|null $error
     */
    #[TestWith(['failed', ['message' => 'Index `app_posts` not found.', 'code' => 'index_not_found', 'type' => 'invalid_request', 'link' => 'https://docs.meilisearch.com/errors#index_not_found'], 'Indices couldn\'t be swapped: Index `app_posts` not found.'])]
    #[TestWith(['canceled', null, 'Indices couldn\'t be swapped: the task was canceled'])]
    #[TestWith(['processing', null, 'Timed out waiting for the swap'])]
    public function testAnUnsuccessfulSwapKeepsTheTemporaryIndices(string $status, ?array $error, string $message): void
    {
        $applicationTester = $this->createApplicationTester($status, $error);
        $exitCode = $applicationTester->run(self::SWAP_WITHOUT_SETTINGS);

        self::assertStringContainsString($message, $applicationTester->getDisplay());
        self::assertStringContainsString('The temporary indices were not deleted.', $applicationTester->getDisplay());
        self::assertStringNotContainsString('Indices swapped.', $applicationTester->getDisplay());
        self::assertStringNotContainsString('Done!', $applicationTester->getDisplay());
        self::assertSame(1, $exitCode);
        self::assertSame(['GET /tasks', 'GET /indexes/_tmp_app_posts', 'POST /swap-indexes', 'GET /tasks/3'], $this->sentRequests);
        self::assertSame([], $this->deletedIndexes);
    }

    public function testTheTemporaryIndicesAreDeletedOnceTheSwapSucceeded(): void
    {
        $applicationTester = $this->createApplicationTester('succeeded');
        $exitCode = $applicationTester->run(self::SWAP_WITHOUT_SETTINGS);

        self::assertStringContainsString('Indices swapped.', $applicationTester->getDisplay());
        self::assertSame(0, $exitCode);
        self::assertSame(['GET /tasks', 'GET /indexes/_tmp_app_posts', 'POST /swap-indexes', 'GET /tasks/3'], $this->sentRequests);
        self::assertSame(['_tmp_app_posts'], $this->deletedIndexes);
    }

    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testTemporaryIndicesLeftByAnEarlierImportAreDeletedFirst(bool $exists, bool $hasUnfinishedTasks): void
    {
        $applicationTester = $this->createApplicationTester('failed', null, $exists, $hasUnfinishedTasks);
        $applicationTester->run(self::SWAP_WITHOUT_SETTINGS);

        self::assertSame(['_tmp_app_posts'], $this->deletedIndexes);
    }

    public function testSkippingBatchesKeepsTheTemporaryIndicesOfAnEarlierImport(): void
    {
        $applicationTester = $this->createApplicationTester('failed', null, true);
        $applicationTester->run(self::SWAP_WITHOUT_SETTINGS + ['--skip-batches' => '1']);

        self::assertSame([], $this->deletedIndexes);
    }

    #[TestWith([null, 'it asked the data provider for entities'])]
    #[TestWith(['unavailable', 'Service Unavailable'])]
    public function testThePrefixIsRestoredWhenTheImportThrows(?string $swapStatus, string $message): void
    {
        $applicationTester = $this->createApplicationTester($swapStatus);
        $exitCode = $applicationTester->run(self::SWAP_WITHOUT_SETTINGS);

        self::assertStringContainsString($message, $applicationTester->getDisplay());
        self::assertNotSame(0, $exitCode);
        self::assertSame('app_', $this->configuration['prefix']);
    }

    public function testThePrefixIsRestoredWhenTheSettingsUpdateFails(): void
    {
        $applicationTester = $this->createApplicationTester();
        $exitCode = $applicationTester->run(['command' => 'meilisearch:import', '--indices' => 'posts', '--swap-indices' => true]);

        self::assertSame(1, $exitCode);
        self::assertSame('app_', $this->configuration['prefix']);
    }

    #[TestWith([''])]
    #[TestWith(['   '])]
    #[TestWith([' , '])]
    public function testAnEmptyIndicesOptionIsRejectedBeforeAnyRequestIsSent(string $indices): void
    {
        $applicationTester = $this->createApplicationTester();
        $exitCode = $applicationTester->run(['command' => 'meilisearch:import', '--indices' => $indices]);

        self::assertSame(1, $exitCode);
        self::assertSame([], $this->sentRequests);
        self::assertStringContainsString('--indices', $applicationTester->getDisplay());
        self::assertStringNotContainsString('Done!', $applicationTester->getDisplay());
    }

    /**
     * @param string|null                                                           $swapStatus the status the swap task ends in, or null when the import must not get that far
     * @param array{message: string, code: string, type: string, link: string}|null $swapError
     */
    private function createApplicationTester(?string $swapStatus = null, ?array $swapError = null, bool $temporaryIndexExists = false, bool $temporaryIndexHasUnfinishedTasks = false): ApplicationTester
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) use ($swapStatus, $swapError, $temporaryIndexExists, $temporaryIndexHasUnfinishedTasks): MockResponse {
            $path = rtrim(parse_url($url, \PHP_URL_PATH), '/');
            $this->sentRequests[] = $method.' '.$path;

            if (null !== $swapStatus && 'POST /swap-indexes' === $method.' '.$path) {
                return self::jsonResponse(202, [
                    'taskUid' => 3,
                    'indexUid' => null,
                    'status' => 'enqueued',
                    'type' => 'indexSwap',
                    'enqueuedAt' => '2026-01-01T00:00:00Z',
                ]);
            }

            if ('unavailable' === $swapStatus && 'GET /tasks/3' === $method.' '.$path) {
                return self::jsonResponse(503, ['message' => 'Service Unavailable']);
            }

            return match ($method.' '.$path) {
                'GET /tasks' => self::jsonResponse(200, [
                    'results' => $temporaryIndexHasUnfinishedTasks ? [[
                        'uid' => 0,
                        'indexUid' => '_tmp_app_posts',
                        'status' => 'enqueued',
                        'type' => 'documentAdditionOrUpdate',
                        'details' => ['receivedDocuments' => 1, 'indexedDocuments' => null],
                        'error' => null,
                        'duration' => null,
                        'enqueuedAt' => '2026-01-01T00:00:00Z',
                        'startedAt' => null,
                        'finishedAt' => null,
                    ]] : [],
                    'total' => $temporaryIndexHasUnfinishedTasks ? 1 : 0,
                    'limit' => 1,
                    'from' => $temporaryIndexHasUnfinishedTasks ? 0 : null,
                    'next' => null,
                ]),
                'GET /indexes/_tmp_app_posts' => $temporaryIndexExists
                    ? self::jsonResponse(200, [
                        'uid' => '_tmp_app_posts',
                        'createdAt' => '2026-01-01T00:00:00Z',
                        'updatedAt' => '2026-01-01T00:00:00Z',
                        'primaryKey' => 'id',
                    ])
                    : self::jsonResponse(404, [
                        'message' => 'Index `_tmp_app_posts` not found.',
                        'code' => 'index_not_found',
                        'type' => 'invalid_request',
                        'link' => 'https://docs.meilisearch.com/errors#index_not_found',
                    ]),
                'PUT /indexes/app_posts/settings/stop-words' => self::jsonResponse(202, [
                    'taskUid' => 1,
                    'indexUid' => 'app_posts',
                    'status' => 'enqueued',
                    'type' => 'settingsUpdate',
                    'enqueuedAt' => '2026-01-01T00:00:00Z',
                ]),
                'GET /tasks/1' => self::jsonResponse(200, [
                    'uid' => 1,
                    'indexUid' => 'app_posts',
                    'status' => 'failed',
                    'type' => 'settingsUpdate',
                    'details' => [],
                    'error' => [
                        'message' => 'Index `app_posts` not found.',
                        'code' => 'index_not_found',
                        'type' => 'invalid_request',
                        'link' => 'https://docs.meilisearch.com/errors#index_not_found',
                    ],
                    'duration' => 'PT0.000455668S',
                    'enqueuedAt' => '2026-01-01T00:00:00Z',
                    'startedAt' => '2026-01-01T00:00:01Z',
                    'finishedAt' => '2026-01-01T00:00:02Z',
                ]),
                'PUT /indexes/_tmp_app_posts/settings/stop-words' => self::jsonResponse(202, [
                    'taskUid' => 2,
                    'indexUid' => '_tmp_app_posts',
                    'status' => 'enqueued',
                    'type' => 'settingsUpdate',
                    'enqueuedAt' => '2026-01-01T00:00:00Z',
                ]),
                'GET /tasks/2' => self::jsonResponse(200, [
                    'uid' => 2,
                    'indexUid' => '_tmp_app_posts',
                    'status' => 'failed',
                    'type' => 'settingsUpdate',
                    'details' => [],
                    'error' => [
                        'message' => 'Index `_tmp_app_posts` not found.',
                        'code' => 'index_not_found',
                        'type' => 'invalid_request',
                        'link' => 'https://docs.meilisearch.com/errors#index_not_found',
                    ],
                    'duration' => 'PT0.000455668S',
                    'enqueuedAt' => '2026-01-01T00:00:00Z',
                    'startedAt' => '2026-01-01T00:00:01Z',
                    'finishedAt' => '2026-01-01T00:00:02Z',
                ]),
                'GET /tasks/3' => self::jsonResponse(200, [
                    'uid' => 3,
                    'indexUid' => null,
                    'status' => $swapStatus,
                    'type' => 'indexSwap',
                    'details' => ['swaps' => [['indexes' => ['_tmp_app_posts', 'app_posts']]]],
                    'error' => $swapError,
                    'duration' => null,
                    'enqueuedAt' => '2026-01-01T00:00:00Z',
                    'startedAt' => null,
                    'finishedAt' => null,
                ]),
                default => throw new \LogicException(\sprintf('The import did not stop: it sent "%s %s".', $method, $path)),
            };
        });

        $this->configuration = new Collection([
            'prefix' => 'app_',
            'batchSize' => 100,
            'indices' => [
                [
                    'name' => 'posts',
                    'prefixed_name' => 'app_posts',
                    'class' => Post::class,
                    'enable_serializer_groups' => false,
                    'serializer_groups' => [],
                    'primary_key' => 'id',
                    'settings' => ['stopWords' => ['the']],
                ],
            ],
        ]);

        $searchManager = $this->createStub(SearchManagerInterface::class);
        $searchManager->method('getConfiguration')->willReturn($this->configuration);
        $searchManager->method('isSearchable')->willReturn(true);
        $searchManager->method('deleteByIndexName')->willReturnCallback(function (string $indexName): Task {
            $this->deletedIndexes[] = $indexName;

            return Task::fromArray([
                'taskUid' => 4,
                'indexUid' => $indexName,
                'status' => 'enqueued',
                'type' => 'indexDeletion',
                'enqueuedAt' => '2026-01-01T00:00:00Z',
            ]);
        });

        $dataProvider = $this->createStub(DataProviderInterface::class);

        if (null === $swapStatus) {
            $dataProvider->method('provide')->willThrowException(
                new \LogicException('The import did not stop: it asked the data provider for entities.')
            );
        } else {
            $dataProvider->method('provide')->willReturn([]);
        }

        $registry = $this->createStub(DataProviderRegistryInterface::class);
        $registry->method('getDataProvider')->willReturn($dataProvider);

        $client = new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient));
        $eventDispatcher = new EventDispatcher();

        $command = new MeilisearchImportCommand(
            $searchManager,
            $client,
            new SettingsUpdater($searchManager, $client, $eventDispatcher),
            $eventDispatcher,
            $registry,
        );

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCommandLoader(new FactoryCommandLoader(['meilisearch:import' => fn () => $command]));

        return new ApplicationTester($application);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function jsonResponse(int $statusCode, array $body): MockResponse
    {
        return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR), [
            'http_code' => $statusCode,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }
}
