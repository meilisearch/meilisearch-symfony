<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\Engine;
use Meilisearch\Contracts\TaskDetails\DumpCreationDetails;
use Meilisearch\Contracts\TaskStatus;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\TimeOutException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'meilisearch:dump:create', description: 'Create a dump of the Meilisearch instance', aliases: ['meili:dump:create'])]
final class MeilisearchDumpCreateCommand extends Command
{
    private const DEFAULT_RESPONSE_TIMEOUT = 5000;

    public function __construct(private readonly Engine $engine)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'response-timeout',
            't',
            InputOption::VALUE_REQUIRED,
            'Timeout (in ms) to get response from the search engine',
            self::DEFAULT_RESPONSE_TIMEOUT
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $responseTimeout = ((int) $input->getOption('response-timeout')) ?: self::DEFAULT_RESPONSE_TIMEOUT;

        try {
            $task = $this->engine->createDump()->wait($responseTimeout);
        } catch (ApiException $e) {
            $io->error('Cannot create the dump: '.$e->getMessage());

            return 1;
        } catch (TimeOutException) {
            $io->warning('Timed out waiting for the dump, the task is still running on the server');

            return 1;
        }

        if (TaskStatus::Canceled === $task->getStatus()) {
            $io->error('The dump was canceled before it was created');

            return 1;
        }

        // Anything that is not Succeeded, not only Failed: `wait()` returns on any terminal
        // status, and reporting success for one of the others would tell a deploy script a
        // backup exists when it does not.
        if (TaskStatus::Succeeded !== $task->getStatus()) {
            $io->error('The dump couldn\'t be created: '.$task->getError()?->message);

            return 1;
        }

        $details = $task->getDetails();
        $dumpUid = $details instanceof DumpCreationDetails ? $details->dumpUid : null;

        $io->success(null !== $dumpUid
            ? 'Dump '.$dumpUid.' created'
            : 'Dump created');

        return 0;
    }
}
