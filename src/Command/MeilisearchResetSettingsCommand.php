<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Exception\InvalidSettingName;
use Meilisearch\Bundle\Exception\TaskException;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Client;
use Meilisearch\Contracts\Task;
use Meilisearch\Contracts\TaskStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function Meilisearch\partial;

#[AsCommand(name: 'meilisearch:reset-settings', description: 'Reset settings of the indexes', aliases: ['meili:reset-settings'])]
final class MeilisearchResetSettingsCommand extends IndexCommand
{
    public function __construct(
        SearchManagerInterface $searchManager,
        private readonly Client $searchClient,
    ) {
        parent::__construct($searchManager);
    }

    protected function configure(): void
    {
        $this
            ->addOption('indices', 'i', InputOption::VALUE_OPTIONAL, 'Comma-separated list of index names')
            ->addOption(
                'setting',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Setting to reset, repeat the option to reset several. Every setting is reset at once when omitted.'
            )
            ->addOption(
                'response-timeout',
                't',
                InputOption::VALUE_REQUIRED,
                'Timeout (in ms) to get response from the search engine',
                self::DEFAULT_RESPONSE_TIMEOUT
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Resolved before the first index is touched, so an unknown name resets nothing.
        $resets = $this->resets($input->getOption('setting'));

        $indexes = $this->getEntitiesFromArgs($input, $output)->unique('prefixed_name', true);
        $responseTimeout = ((int) $input->getOption('response-timeout')) ?: self::DEFAULT_RESPONSE_TIMEOUT;

        $resolved = [];

        /** @var array<string, mixed> $index */
        foreach ($indexes as $index) {
            $resolved[] = $index['prefixed_name'];
        }

        // A name matching no configured index fails the command: reaching `Done!` having reset
        // nothing reads as success. When no name resolves there is nothing to loop over below,
        // so the failure costs no request.
        $notFound = array_values(array_diff(array_unique($this->requestedIndexNames($input)), $resolved));

        foreach ($notFound as $missingName) {
            $output->writeln('Cannot reset settings of <info>'.$missingName.'</info>. Not found.');
        }

        /** @var array<string, mixed> $index */
        foreach ($indexes as $index) {
            $indexName = $index['prefixed_name'];
            $indexInstance = $this->searchClient->index($indexName);

            foreach ($resets as [$label, $method]) {
                $task = $this->wait($indexInstance->{$method}(), $responseTimeout);
                $status = $task->getStatus();

                // Only a succeeded task reset anything. Canceled is terminal too, so wait() returns
                // it, and reporting that as a reset would claim work the engine never did.
                if (TaskStatus::Succeeded !== $status) {
                    $reason = match ($status) {
                        TaskStatus::Failed => $task->getError()->message ?? 'Unknown error',
                        TaskStatus::Canceled => \sprintf('Resetting %s of "%s" was canceled.', $label, $indexName),
                        default => \sprintf('Resetting %s of "%s" ended as "%s".', $label, $indexName, $status->value),
                    };

                    throw new TaskException($reason);
                }

                $output->writeln('Reset '.$label.' of <info>'.$indexName.'</info>');
            }
        }

        if ([] !== $notFound) {
            return 1;
        }

        $output->writeln('<info>Done!</info>');

        return 0;
    }

    /**
     * @param list<string> $settings
     *
     * @return list<array{string, non-empty-string}>
     */
    private function resets(array $settings): array
    {
        if ([] === $settings) {
            return [['all settings', 'resetSettings']];
        }

        $resettable = $this->resettableSettings();
        $resets = [];

        foreach ($settings as $setting) {
            if (!\in_array($setting, $resettable, true)) {
                throw new InvalidSettingName(\sprintf('Invalid setting name: "%s". Valid settings are: %s.', $setting, implode(', ', $resettable)));
            }

            $resets[] = ['"'.$setting.'"', 'reset'.ucfirst($setting)];
        }

        return $resets;
    }

    /**
     * The class an index endpoint is moved in meilisearch-php 2.0, so the client is asked for it
     * rather than named here. The uid is a placeholder: building an endpoint sends no request and
     * only its methods are read.
     *
     * @return list<non-empty-string>
     */
    private function resettableSettings(): array
    {
        $settings = [];

        foreach ((new \ReflectionObject($this->searchClient->index('_')))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();

            // resetSettings() resets everything, which is what this command does without --setting.
            if ('resetSettings' === $name || !str_starts_with($name, 'reset')) {
                continue;
            }

            $settings[] = lcfirst(substr($name, 5));
        }

        sort($settings);

        return $settings;
    }

    /**
     * meilisearch-php 1.x returns the raw task, 2.x returns a Task.
     *
     * @param Task|array<string, mixed> $task
     */
    private function wait(Task|array $task, int $responseTimeout): Task
    {
        if (\is_array($task)) {
            $http = (new \ReflectionObject($this->searchClient))->getProperty('http')->getValue($this->searchClient);
            $task = Task::fromArray($task, partial(Engine::waitTask(...), $http));
        }

        return $task->wait($responseTimeout);
    }
}
