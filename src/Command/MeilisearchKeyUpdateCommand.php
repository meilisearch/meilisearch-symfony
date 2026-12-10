<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\KeyManager;
use Meilisearch\Contracts\UpdateKeyQuery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'meilisearch:key:update', description: 'Update an API key name or description', aliases: ['meili:key:update'])]
final class MeilisearchKeyUpdateCommand extends Command
{
    public function __construct(private readonly KeyManager $keys)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('key', InputArgument::REQUIRED, 'The uid or key of an existing API key')
            ->addOption('name', null, InputOption::VALUE_OPTIONAL, 'A new name, or an empty value to clear it')
            ->addOption('description', null, InputOption::VALUE_OPTIONAL, 'A new description, or an empty value to clear it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $keyOrUid = $input->getArgument('key');

        if (!\is_string($keyOrUid) || '' === $keyOrUid) {
            $io->error('A key uid is required.');

            return Command::INVALID;
        }

        $name = $input->getOption('name');
        $description = $input->getOption('description');

        // Only name and description are updatable, so with neither there is nothing to send.
        if (!\is_string($name) && !\is_string($description)) {
            $io->error('Give --name or --description.');

            return Command::INVALID;
        }

        // The query carries both fields on every request and the engine reads a null as a request
        // to clear one, so a field the caller did not name is carried over from the key as it
        // stands. An empty value is how either one is cleared on purpose.
        //
        // Only when there is something to carry over. Both given, and reading the key would ask
        // `keys.get` of a credential that needs nothing but `keys.update`.
        $current = \is_string($name) && \is_string($description) ? null : $this->keys->get($keyOrUid);

        $key = $this->keys->update(new UpdateKeyQuery(
            $keyOrUid,
            \is_string($name) ? ('' !== $name ? $name : null) : $current->getName(),
            \is_string($description) ? ('' !== $description ? $description : null) : $current->getDescription(),
        ));

        $io->success(\sprintf('Updated key %s.', $key->getUid()));

        return Command::SUCCESS;
    }
}
