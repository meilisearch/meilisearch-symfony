<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\KeyManager;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Contracts\CreateKeyQuery;
use Meilisearch\Contracts\KeyAction;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'meilisearch:key:create', description: 'Create an API key', aliases: ['meili:key:create'])]
final class MeilisearchKeyCreateCommand extends IndexCommand
{
    public function __construct(
        SearchManagerInterface $searchManager,
        private readonly KeyManager $keys,
    ) {
        parent::__construct($searchManager);
    }

    protected function configure(): void
    {
        $this
            ->addOption('actions', 'a', InputOption::VALUE_REQUIRED, 'Comma-separated list of actions, or "*"')
            ->addOption('indices', 'i', InputOption::VALUE_REQUIRED, 'Comma-separated list of index names, or "*" for all')
            ->addOption('name', null, InputOption::VALUE_OPTIONAL, 'A human-readable name')
            ->addOption('description', null, InputOption::VALUE_OPTIONAL, 'A description')
            ->addOption('expires-at', null, InputOption::VALUE_OPTIONAL, 'Expiry, as any format DateTimeImmutable accepts. Without it the key never expires');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $actions = $this->actions($input);
        } catch (\ValueError $e) {
            // KeyAction::from() on a name Meilisearch does not define.
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        if ([] === $actions) {
            $io->error('At least one action is required, for example --actions=search.');

            return Command::INVALID;
        }

        $indexes = $this->indexes($input);

        if ([] === $indexes) {
            $io->error('The --indices option is required (pass --indices="*" for all indexes).');

            return Command::INVALID;
        }

        $expiresAt = self::option($input, 'expires-at');

        $key = $this->keys->create(new CreateKeyQuery(
            $actions,
            $indexes,
            self::option($input, 'name'),
            self::option($input, 'description'),
            null,
            null !== $expiresAt ? (new \DateTimeImmutable($expiresAt))->setTimezone(new \DateTimeZone('UTC')) : null,
        ));

        $io->success(\sprintf('Created key %s.', $key->getUid()));
        $io->writeln($key->getKey());
        $io->warning('Store this key now; meilisearch:key:list does not display key secrets.');

        if (null === $key->getExpiresAt()) {
            $io->note('This key never expires. Pass --expires-at to limit it.');
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<KeyAction>
     */
    private function actions(InputInterface $input): array
    {
        $actions = self::option($input, 'actions');

        if (null === $actions) {
            return [];
        }

        return array_map(
            static fn (string $action): KeyAction => KeyAction::from(trim($action)),
            explode(',', $actions),
        );
    }

    /**
     * The index names the key is scoped to, each carrying the configured prefix, which is the step
     * this command exists to get right.
     *
     * @return list<non-empty-string>
     */
    private function indexes(InputInterface $input): array
    {
        $raw = $input->getOption('indices');

        if (!\is_string($raw) || '' === trim($raw)) {
            return [];
        }

        if ('*' === trim($raw)) {
            return ['*'];
        }

        return $this->requestedIndexNames($input);
    }

    private static function option(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
