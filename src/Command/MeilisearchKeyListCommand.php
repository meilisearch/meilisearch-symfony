<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\KeyManager;
use Meilisearch\Contracts\Key;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'meilisearch:key:list', description: 'List the API keys', aliases: ['meili:key:list'])]
final class MeilisearchKeyListCommand extends Command
{
    public function __construct(private readonly KeyManager $keys)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $keys = $this->keys->all();

        if ([] === $keys) {
            $output->writeln('<comment>No API keys.</comment>');

            return Command::SUCCESS;
        }

        (new Table($output))
            ->setHeaders(['UID', 'Name', 'Actions', 'Indexes', 'Expires at'])
            ->setRows(array_map(static fn (Key $key): array => [
                $key->getUid(),
                $key->getName() ?? '',
                implode(', ', array_column($key->getActions(), 'value')),
                implode(', ', $key->getIndexes()),
                $key->getExpiresAt()?->format('Y-m-d H:i:s') ?? 'never',
            ], $keys))
            ->render();

        return Command::SUCCESS;
    }
}
