<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\SearchManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'meilisearch:index:list', description: 'List the indexes on the server, marking the ones no configuration declares', aliases: ['meili:index:list'])]
final class MeilisearchIndexListCommand extends Command
{
    /**
     * The prefix meilisearch:import --swap-indices gives the index it builds beside the live one.
     */
    private const TEMP_INDEX_PREFIX = '_tmp_';

    public function __construct(
        private readonly SearchManagerInterface $searchManager,
        private readonly Engine $engine,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // The instance stats name every index and count its documents in one request. The
        // indexes route would need a second one per index for the counts, and answers 20 at a
        // time - an installation past that would be listed short, which is the one thing this
        // command must not do.
        $indexes = $this->engine->stats()['indexes'];

        if ([] === $indexes) {
            $io->note('No indexes on the server.');

            return Command::SUCCESS;
        }

        $configured = $this->configuredIndexNames();

        ksort($indexes);

        $rows = [];
        $unclaimed = 0;

        foreach ($indexes as $rawUid => $stats) {
            // An all-digit UID is a legitimate index name, and the stats response is decoded
            // into an associative array, so PHP hands that key back as an int.
            $uid = (string) $rawUid;

            $claim = $this->whyNoConfigurationClaimsIt($uid, $configured);

            if (null !== $claim) {
                ++$unclaimed;
            }

            $rows[] = [$uid, number_format($stats['numberOfDocuments']), $claim ?? 'yes'];
        }

        $io->table(['Index', 'Documents', 'Configured'], $rows);

        if (0 === $unclaimed) {
            return Command::SUCCESS;
        }

        $io->warning(\sprintf(
            '%d index%s on the server %s not declared by any configuration',
            $unclaimed,
            1 === $unclaimed ? '' : 'es',
            1 === $unclaimed ? 'is' : 'are',
        ));

        return Command::SUCCESS;
    }

    /**
     * @return array<non-empty-string, true>
     */
    private function configuredIndexNames(): array
    {
        $names = [];

        /** @var array<string, mixed> $index */
        foreach ($this->searchManager->getConfiguration()->get('indices') as $index) {
            /** @var non-empty-string $name */
            $name = $index['prefixed_name'];
            $names[$name] = true;
        }

        return $names;
    }

    /**
     * @param array<non-empty-string, true> $configured
     *
     * @return non-empty-string|null null when a configuration does declare it
     */
    private function whyNoConfigurationClaimsIt(string $uid, array $configured): ?string
    {
        if (isset($configured[$uid])) {
            return null;
        }

        $swapped = substr($uid, \strlen(self::TEMP_INDEX_PREFIX));

        if (str_starts_with($uid, self::TEMP_INDEX_PREFIX) && isset($configured[$swapped])) {
            return 'NO - leftover from an interrupted --swap-indices';
        }

        return 'NO - no configuration declares this index';
    }
}
