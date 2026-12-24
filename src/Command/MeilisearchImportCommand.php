<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\EventListener\ConsoleOutputSubscriber;
use Meilisearch\Bundle\Exception\TaskException;
use Meilisearch\Bundle\Model\Aggregator;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Services\SettingsUpdater;
use Meilisearch\Client;
use Meilisearch\Contracts\Task;
use Meilisearch\Contracts\TasksQuery;
use Meilisearch\Contracts\TaskStatus;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\ExceptionInterface;
use Meilisearch\Exceptions\TimeOutException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function Meilisearch\partial;

#[AsCommand(name: 'meilisearch:import', description: 'Import given entity into search engine', aliases: ['meili:import'])]
final class MeilisearchImportCommand extends IndexCommand
{
    private const TEMP_INDEX_PREFIX = '_tmp_';

    public function __construct(
        SearchManagerInterface $searchManager,
        private readonly Client $searchClient,
        private readonly SettingsUpdater $settingsUpdater,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly DataProviderRegistryInterface $dataProviderRegistry,
    ) {
        parent::__construct($searchManager);
    }

    protected function configure(): void
    {
        $this
            ->addOption('indices', 'i', InputOption::VALUE_OPTIONAL, 'Comma-separated list of index names')
            ->addOption(
                'update-settings',
                null,
                InputOption::VALUE_NEGATABLE,
                'Update settings related to indices to the search engine',
                true
            )
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED)
            ->addOption(
                'skip-batches',
                null,
                InputOption::VALUE_REQUIRED,
                'Skip the first N batches and start importing from the N+1 batch',
                0
            )
            ->addOption(
                'response-timeout',
                't',
                InputOption::VALUE_REQUIRED,
                'Timeout (in ms) to get response from the search engine',
                self::DEFAULT_RESPONSE_TIMEOUT
            )
            ->addOption(
                'swap-indices',
                null,
                InputOption::VALUE_NONE,
                'Import to temporary indices and use index swap to prevent downtime'
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->eventDispatcher->addSubscriber(new ConsoleOutputSubscriber(new SymfonyStyle($input, $output)));

        if (!$input->getOption('swap-indices')) {
            return $this->import($input, $output, null);
        }

        $config = $this->searchManager->getConfiguration();
        $initialPrefix = $config['prefix'] ?? '';
        $config['prefix'] = self::TEMP_INDEX_PREFIX.$initialPrefix;

        try {
            return $this->import($input, $output, self::TEMP_INDEX_PREFIX);
        } finally {
            $config['prefix'] = $initialPrefix;
        }
    }

    private function import(InputInterface $input, OutputInterface $output, ?string $prefix): int
    {
        $indexes = $this->getEntitiesFromArgs($input, $output);
        $entitiesToIndex = $this->entitiesToIndex($indexes);
        $config = $this->searchManager->getConfiguration();
        $updateSettings = $input->getOption('update-settings');
        $batchSize = $input->getOption('batch-size') ?? '';
        $batchSize = \is_string($batchSize) && ctype_digit($batchSize) ? (int) $batchSize : $config->get('batchSize');
        $responseTimeout = ((int) $input->getOption('response-timeout')) ?: self::DEFAULT_RESPONSE_TIMEOUT;
        $skippedBatches = max(0, (int) $input->getOption('skip-batches'));
        $indexPairs = null !== $prefix ? $this->indexPairs($indexes, $prefix) : [];

        // Skipping batches continues an earlier import, whose documents are in the temporary indices
        if (0 === $skippedBatches) {
            $this->deleteLeftTemporaryIndices($indexPairs);
        }

        /** @var array $index */
        foreach ($entitiesToIndex as $index) {
            $entityClassName = $index['class'];

            if (!$this->searchManager->isSearchable($entityClassName)) {
                continue;
            }

            $totalIndexed = 0;

            $output->writeln('<info>Importing for index '.$entityClassName.'</info>');

            if ($updateSettings) {
                try {
                    $this->settingsUpdater->update($index['prefixed_name'], $responseTimeout, $prefix ? $prefix.$index['prefixed_name'] : null);
                } catch (ExceptionInterface|TaskException $e) {
                    $output->writeln('<error>Settings of the <info>'.$index['prefixed_name'].'</info> index couldn\'t be updated: '.$e->getMessage().'</error>');

                    return self::FAILURE;
                }
            }

            $page = $skippedBatches;

            if ($page > 0) {
                $output->writeln(
                    \sprintf(
                        '<info>Skipping first <comment>%d</comment> batches (<comment>%d</comment> records)</info>',
                        $page,
                        $page * $batchSize,
                    )
                );
            }

            $dataProvider = $this->dataProviderRegistry->getDataProvider($index['name'], $index['class']);

            do {
                $objects = $dataProvider->provide($batchSize, $batchSize * $page);

                if ([] === $objects) {
                    $dataProvider->cleanup();

                    break;
                }

                $responses = $this->formatIndexingResponse($this->searchManager->index($objects), $responseTimeout);
                $totalIndexed += \count($objects);

                foreach ($responses as $indexName => $numberOfRecords) {
                    $output->writeln(
                        \sprintf(
                            'Indexed a batch of <comment>%d / %d</comment> %s entities into %s index (%d indexed since start)',
                            $numberOfRecords,
                            \count($objects),
                            $entityClassName,
                            '<info>'.$indexName.'</info>',
                            $totalIndexed,
                        )
                    );
                }

                $dataProvider->cleanup();

                ++$page;
            } while (\count($objects) >= $batchSize);
        }

        if (null !== $prefix && !$this->swapIndices($indexPairs, $responseTimeout, $output)) {
            return self::FAILURE;
        }

        $output->writeln('<info>Done!</info>');

        return 0;
    }

    /**
     * @throws TimeOutException
     */
    private function formatIndexingResponse(array $batch, int $responseTimeout): array
    {
        $formattedResponse = [];

        foreach ($batch as $chunk) {
            foreach ($chunk as $indexName => $apiResponse) {
                $formattedResponse[$indexName] ??= 0;

                $task = $apiResponse->wait($responseTimeout);

                if (TaskStatus::Failed === $task->getStatus()) {
                    throw new TaskException($task->getError()->message);
                }

                $formattedResponse[$indexName] += $task->getDetails()->indexedDocuments;
            }
        }

        return $formattedResponse;
    }

    private function entitiesToIndex(Collection $indexes): array
    {
        foreach ($indexes as $key => $index) {
            $entityClassName = $index['class'];

            if (!is_subclass_of($entityClassName, Aggregator::class)) {
                continue;
            }

            $indexes->forget($key);

            $indexes = new Collection(array_merge(
                $indexes->all(),
                array_map(
                    static fn ($entity) => ['name' => $index['name'], 'prefixed_name' => $index['prefixed_name'], 'class' => $entity],
                    $entityClassName::getEntities()
                )
            ));
        }

        return array_unique($indexes->all(), SORT_REGULAR);
    }

    /**
     * @return list<array{non-empty-string, non-empty-string}> each temporary index and the index it is swapped with
     */
    private function indexPairs(Collection $indexes, string $prefix): array
    {
        $indexPairs = [];

        foreach ($indexes as $index) {
            $tempIndex = $index;
            $tempIndex['name'] = $prefix.$tempIndex['prefixed_name'];
            $pair = [$tempIndex['name'], $index['prefixed_name']];

            // Indexes must be declared only once during a swap
            if (!\in_array($pair, $indexPairs, true)) {
                $indexPairs[] = $pair;
            }
        }

        return $indexPairs;
    }

    /**
     * The temporary indices stay when an import stops or its swap does not succeed.
     *
     * The server runs tasks in order, so a swap that is still enqueued comes before the deletion.
     *
     * @param list<array{non-empty-string, non-empty-string}> $indexPairs
     */
    private function deleteLeftTemporaryIndices(array $indexPairs): void
    {
        foreach ($indexPairs as [$temporaryIndex]) {
            // Deleting an index that does not exist would leave a failed task on the server
            if ($this->hasUnfinishedTasks($temporaryIndex) || $this->indexExists($temporaryIndex)) {
                $this->searchManager->deleteByIndexName($temporaryIndex);
            }
        }
    }

    /**
     * @param non-empty-string $indexName
     */
    private function hasUnfinishedTasks(string $indexName): bool
    {
        $query = (new TasksQuery())
            ->setIndexUids([$indexName])
            ->setStatuses(['enqueued', 'processing'])
            ->setLimit(1);

        return [] !== $this->searchClient->getTasks($query)->getResults();
    }

    /**
     * @param non-empty-string $indexName
     */
    private function indexExists(string $indexName): bool
    {
        try {
            $this->searchClient->getRawIndex($indexName);
        } catch (ApiException $e) {
            if (404 === $e->httpStatus) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * @param list<array{non-empty-string, non-empty-string}> $indexPairs
     */
    private function swapIndices(array $indexPairs, int $responseTimeout, OutputInterface $output): bool
    {
        // swap indexes
        $output->writeln('<info>Swapping indices...</info>');

        try {
            $task = $this->wrapTask($this->searchClient->swapIndexes($indexPairs))->wait($responseTimeout);
        } catch (TimeOutException) {
            $output->writeln('<error>Timed out waiting for the swap, the task may still be running on the server. The temporary indices were not deleted.</error>');

            return false;
        }

        // The temporary indices hold the only copy of what was just imported until the swap succeeds
        if (TaskStatus::Succeeded !== $task->getStatus()) {
            $output->writeln('<error>Indices couldn\'t be swapped: '.($task->getError()->message ?? 'the task was '.$task->getStatus()->value).' The temporary indices were not deleted.</error>');

            return false;
        }

        $output->writeln('<info>Indices swapped.</info>');
        $output->writeln('<info>Deleting temporary indices...</info>');

        // delete temp indexes
        foreach ($indexPairs as $pair) {
            $this->searchManager->deleteByIndexName($pair[0]);
            $output->writeln('<info>Deleted '.$pair[0].'</info>');
        }

        return true;
    }

    private function wrapTask(Task|array $task): Task
    {
        if ($task instanceof Task) {
            return $task;
        }

        $http = (new \ReflectionObject($this->searchClient))->getProperty('http')->getValue($this->searchClient);

        return Task::fromArray($task, partial(Engine::waitTask(...), $http));
    }
}
