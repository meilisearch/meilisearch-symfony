<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Contracts\CancelTasksQuery;
use Meilisearch\Contracts\DeleteTasksQuery;
use Meilisearch\Contracts\TasksQuery;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * The filters the task queue is addressed by, shared so that listing, cancelling and deleting
 * select the same tasks from the same options.
 */
abstract class TaskCommand extends IndexCommand
{
    protected function configureTaskFilters(): void
    {
        $this
            ->addOption('indices', 'i', InputOption::VALUE_OPTIONAL, 'Comma-separated list of index names, carrying the configured prefix')
            ->addOption('status', null, InputOption::VALUE_OPTIONAL, 'Comma-separated list of task statuses, e.g. enqueued,processing,succeeded,failed,canceled')
            ->addOption('type', null, InputOption::VALUE_OPTIONAL, 'Comma-separated list of task types, e.g. documentAdditionOrUpdate,settingsUpdate')
            ->addOption('uid', null, InputOption::VALUE_OPTIONAL, 'Comma-separated list of task uids');
    }

    /**
     * @template T of CancelTasksQuery|DeleteTasksQuery|TasksQuery
     *
     * @param T $query
     *
     * @return T
     */
    protected function applyTaskFilters(CancelTasksQuery|DeleteTasksQuery|TasksQuery $query, InputInterface $input): CancelTasksQuery|DeleteTasksQuery|TasksQuery
    {
        $indexUids = $this->taskIndexUids($input);

        if ([] !== $indexUids) {
            $query->setIndexUids($indexUids);
        }

        $statuses = $this->commaSeparated($input, 'status');

        if ([] !== $statuses) {
            $query->setStatuses($statuses);
        }

        $types = $this->commaSeparated($input, 'type');

        if ([] !== $types) {
            $query->setTypes($types);
        }

        $uids = $this->commaSeparated($input, 'uid');

        if ([] !== $uids) {
            $query->setUids(array_map(fn (string $uid): int => $this->nonNegativeInt($uid, 'uid'), $uids));
        }

        return $query;
    }

    /**
     * Whether any filter was given at all. The engine refuses an unfiltered cancellation or
     * deletion, so the commands that write check this before they call it.
     */
    protected function hasTaskFilters(InputInterface $input): bool
    {
        return [] !== $this->taskIndexUids($input)
            || [] !== $this->commaSeparated($input, 'status')
            || [] !== $this->commaSeparated($input, 'type')
            || [] !== $this->commaSeparated($input, 'uid');
    }

    /**
     * A cast turns anything non-numeric into 0 and anything merely starting with digits into
     * that prefix, so a mistyped option would address something else without saying so. For
     * --uid that something is a real task, which deletion makes irreversible.
     */
    protected function nonNegativeInt(string $value, string $option): int
    {
        if (!ctype_digit($value)) {
            throw new \InvalidArgumentException(\sprintf('The "--%s" option takes a non-negative integer, but "%s" is not one.', $option, $value));
        }

        return (int) $value;
    }

    /**
     * @return list<non-empty-string>
     */
    private function commaSeparated(InputInterface $input, string $option): array
    {
        $raw = $input->getOption($option);

        if (!\is_string($raw)) {
            return [];
        }

        $items = array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $item): bool => '' !== $item,
        ));

        if ([] === $items) {
            throw new \InvalidArgumentException(\sprintf('The "--%s" option cannot be empty.', $option));
        }

        return $items;
    }

    /**
     * An option given as an empty string is usually a shell variable that did not expand. Letting
     * it fall through drops the restriction it was meant to impose, which widens a cancellation or
     * a deletion to every task the remaining filters match.
     *
     * @return list<non-empty-string>
     */
    private function taskIndexUids(InputInterface $input): array
    {
        $indexUids = $this->requestedIndexNames($input);

        if ([] === $indexUids && \is_string($input->getOption('indices'))) {
            throw new \InvalidArgumentException('The "--indices" option cannot be empty.');
        }

        return $indexUids;
    }
}
