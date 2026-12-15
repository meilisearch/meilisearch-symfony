<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\KeyManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'meilisearch:key:delete', description: 'Delete an API key', aliases: ['meili:key:delete'])]
final class MeilisearchKeyDeleteCommand extends Command
{
    public function __construct(private readonly KeyManager $keys)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('key', InputArgument::REQUIRED, 'The uid or key of an existing API key');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $keyOrUid = $input->getArgument('key');

        if (!\is_string($keyOrUid) || '' === $keyOrUid) {
            $io->error('A key uid is required.');

            return Command::INVALID;
        }

        $this->keys->delete($keyOrUid);
        $io->success(\sprintf('Deleted key %s.', $keyOrUid));

        return Command::SUCCESS;
    }
}
