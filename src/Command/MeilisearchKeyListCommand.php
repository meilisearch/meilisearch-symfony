<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\KeyManager;
use Meilisearch\Contracts\Key;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'meilisearch:key:list', description: 'List the API keys', aliases: ['meili:key:list'])]
final class MeilisearchKeyListCommand extends Command
{
    public function __construct(private readonly KeyManager $keys)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $keys = $this->keys->all();

        if ([] === $keys) {
            $io->note('No API keys.');

            return Command::SUCCESS;
        }

        $io->table(['UID', 'Name', 'Actions', 'Indexes', 'Expires at'], array_map(static fn (Key $key): array => [
            $key->getUid(),
            $key->getName() ?? '',
            implode(', ', array_column($key->getActions(), 'value')),
            implode(', ', $key->getIndexes()),
            $key->getExpiresAt()?->format('Y-m-d H:i:s') ?? 'never',
        ], $keys));

        return Command::SUCCESS;
    }
}
