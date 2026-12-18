<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Contracts\Task;
use Meilisearch\Contracts\TasksQuery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'meilisearch:tasks', description: 'List the tasks the engine is working on or has finished', aliases: ['meili:tasks'])]
final class MeilisearchTasksCommand extends TaskCommand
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

        $this
            ->addOption('limit', null, InputOption::VALUE_OPTIONAL, 'How many tasks to show')
            ->addOption('from', null, InputOption::VALUE_OPTIONAL, 'The task uid to start from, as the previous page reported it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $query = $this->applyTaskFilters(new TasksQuery(), $input);

        $limit = $input->getOption('limit');

        if (\is_string($limit)) {
            $query->setLimit($this->nonNegativeInt($limit, 'limit'));
        }

        $from = $input->getOption('from');

        if (\is_string($from)) {
            $query->setFrom($this->nonNegativeInt($from, 'from'));
        }

        $results = $this->engine->getTasks($query);
        $tasks = $results->getResults();

        if ([] === $tasks) {
            $total = $results->getTotal();

            // A page can be empty while the query still matches - --limit=0 is the plain case.
            if (0 === $total) {
                $io->note('No tasks match.');
            } else {
                $io->writeln(\sprintf(' Showing 0 of %s task(s).', number_format($total)));
                $io->newLine();
            }

            return Command::SUCCESS;
        }

        $io->table(
            ['Uid', 'Index', 'Type', 'Status', 'Enqueued at', 'Duration', 'Error'],
            array_map(static fn (Task $task): array => [
                $task->getTaskUid(),
                $task->getIndexUid() ?? '-',
                $task->getType()->value,
                $task->getStatus()->value,
                $task->getEnqueuedAt()->format('Y-m-d H:i:s'),
                $task->getDuration() ?? '-',
                $task->getError()->message ?? '-',
            ], $tasks),
        );

        $shown = \count($tasks);
        $io->writeln(\sprintf(' Showing %s of %s task(s).', number_format($shown), number_format($results->getTotal())));

        $next = $results->getNext() ?: null;

        // The engine answers a page at a time, so a listing that did not reach the end says where
        // the next one starts rather than letting the rest go unmentioned.
        if ($shown < $results->getTotal() && null !== $next) {
            $io->writeln(\sprintf(' Continue with <info>--from=%d</info>.', $next));
        }

        $io->newLine();

        return Command::SUCCESS;
    }
}
