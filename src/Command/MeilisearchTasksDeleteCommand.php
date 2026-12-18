<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Contracts\DeleteTasksQuery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'meilisearch:tasks:delete', description: 'Delete the finished tasks that match the given filters', aliases: ['meili:tasks:delete'])]
final class MeilisearchTasksDeleteCommand extends TaskCommand
{
    public function __construct(
        SearchManagerInterface $searchManager,
        private readonly Engine $engine,
    ) {
        parent::__construct($searchManager);
    }

    protected function configure(): void
    {
        $this->configureTaskFilters();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // The engine refuses an unfiltered request with missing_task_filters, so it is refused
        // here instead - naming the options rather than reporting the engine's error.
        if (!$this->hasTaskFilters($input)) {
            $io->error('Give at least one of --indices, --status, --type or --uid to delete the tasks.');

            return Command::FAILURE;
        }

        $task = $this->engine->deleteTasks($this->applyTaskFilters(new DeleteTasksQuery(), $input));

        $io->success(\sprintf('Enqueued as task %d.', $task->getTaskUid()));

        return Command::SUCCESS;
    }
}
