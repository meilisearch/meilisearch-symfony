<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\SearchManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

abstract class IndexCommand extends Command
{
    protected const DEFAULT_RESPONSE_TIMEOUT = 5000;

    private string $prefix;

    public function __construct(protected SearchManagerInterface $searchManager)
    {
        $this->prefix = $this->searchManager->getConfiguration()->get('prefix');

        parent::__construct();
    }

    protected function getEntitiesFromArgs(InputInterface $input, OutputInterface $output): Collection
    {
        $indices = new Collection($this->searchManager->getConfiguration()->get('indices'));
        $rawIndices = $input->getOption('indices');
        $requestedNames = $this->requestedIndexNames($input);

        if (\is_string($rawIndices) && [] === $requestedNames) {
            throw new \InvalidArgumentException('The "--indices" option cannot be empty.');
        }

        $indexNames = new Collection($requestedNames);

        if (0 === \count($indexNames) && 0 === \count($indices)) {
            $output->writeln(
                '<comment>No indices specified. Please either specify indices using the cli option or YAML configuration.</comment>'
            );

            return new Collection();
        }

        if (\count($indexNames) > 0) {
            return $indices->reject(fn (array $item) => !\in_array($item['prefixed_name'], $indexNames->all(), true));
        }

        return $indices;
    }

    /**
     * The names given to --indices, each carrying the configured prefix.
     *
     * @return list<non-empty-string>
     */
    protected function requestedIndexNames(InputInterface $input): array
    {
        $indexList = $input->getOption('indices');

        if (!\is_string($indexList) || '' === trim($indexList)) {
            return [];
        }

        $items = array_values(array_filter(
            array_map('trim', explode(',', $indexList)),
            static fn (string $item): bool => '' !== $item,
        ));

        return array_map(function (string $item): string {
            // At the start of the name, not anywhere in it: with the prefix `app_`, the index
            // `my_app_posts` is configured as `app_my_app_posts` and must still be prefixed.
            if (!str_starts_with($item, $this->prefix)) {
                return $this->prefix.$item;
            }

            return $item;
        }, $items);
    }
}
