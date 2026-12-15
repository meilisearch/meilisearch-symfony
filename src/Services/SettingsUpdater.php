<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Services;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Event\SettingsUpdatedEvent;
use Meilisearch\Bundle\Exception\InvalidIndiceException;
use Meilisearch\Bundle\Exception\InvalidSettingName;
use Meilisearch\Bundle\Exception\TaskException;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\SettingsProvider;
use Meilisearch\Client;
use Meilisearch\Contracts\Task;
use Meilisearch\Contracts\TaskStatus;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function Meilisearch\partial;

final class SettingsUpdater
{
    private const DEFAULT_RESPONSE_TIMEOUT = 5000;

    private Collection $configuration;

    public function __construct(
        SearchManagerInterface $searchManager,
        private readonly Client $searchClient,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
        $this->configuration = $searchManager->getConfiguration();
    }

    /**
     * @param non-empty-string  $indice
     * @param positive-int|null $responseTimeout
     */
    public function update(string $indice, ?int $responseTimeout = null, ?string $prefixedName = null): void
    {
        $indices = new Collection($this->configuration->get('indices'));
        $index = $indices->firstWhere('prefixed_name', $indice);

        if (!\is_array($index)) {
            throw new InvalidIndiceException($indice);
        }

        // The engine refuses a filter on an attribute the index has not been told about, so a
        // class scoped index has to be told - and the list may come from a service, which only
        // answers here. Every configuration of the index is asked, because the one carrying the
        // settings is not necessarily the one that is scoped.
        $scoping = [];
        $scopingOwner = null;

        foreach ($indices as $other) {
            if ($other['prefixed_name'] === $indice && null !== ($other['class_scoping_attribute'] ?? null)) {
                if (!\in_array($other['class_scoping_attribute'], $scoping, true)) {
                    $scoping[] = $other['class_scoping_attribute'];
                }

                $scopingOwner ??= $other['class'];
            }
        }

        // The settings of EVERY configuration declaring this physical index, unioned, with the
        // EARLIER declaration winning a key both carry: `firstWhere()` above answers with the first
        // one whichever configuration the caller was iterating, so every other one was dropped
        // silently (#468). The owner of each key is kept so the event names the configuration that
        // actually supplied it.
        $settings = [];
        $owners = [];

        foreach ($indices as $other) {
            if ($other['prefixed_name'] !== $indice || !\is_array($other['settings'] ?? null)) {
                continue;
            }

            foreach ($other['settings'] as $variable => $value) {
                if (\array_key_exists($variable, $settings)) {
                    continue;
                }

                $settings[$variable] = $value;
                $owners[$variable] = $other['class'];
            }
        }

        if (null !== $scopingOwner && !\array_key_exists('filterableAttributes', $settings)) {
            $settings['filterableAttributes'] = $scoping;
            $owners['filterableAttributes'] = $scopingOwner;
        }

        if ([] === $settings) {
            return;
        }

        $indexName = $prefixedName ?? $index['prefixed_name'];
        $indexInstance = $this->searchClient->index($indexName);
        $responseTimeout = $responseTimeout ?? self::DEFAULT_RESPONSE_TIMEOUT;

        foreach ($settings as $variable => $value) {
            $method = \sprintf('update%s', ucfirst($variable));

            if (!method_exists($indexInstance, $method)) {
                throw new InvalidSettingName(\sprintf('Invalid setting name: "%s"', $variable));
            }

            if (isset($value['_service']) && $value['_service'] instanceof SettingsProvider) {
                $value = $value['_service']();
            }

            if ('filterableAttributes' === $variable && [] !== $scoping && \is_array($value)) {
                foreach ($scoping as $attribute) {
                    if (!\in_array($attribute, $value, true)) {
                        $value[] = $attribute;
                    }
                }
            }

            // Update
            $task = $indexInstance->{$method}($value);
            if (\is_array($task)) {
                $http = (new \ReflectionObject($this->searchClient))->getProperty('http')->getValue($this->searchClient);
                $task = Task::fromArray($task, partial(Engine::waitTask(...), $http));
            }
            $task = $task->wait($responseTimeout);

            if (TaskStatus::Failed === $task->getStatus()) {
                throw new TaskException($task->getError()->message);
            }

            $this->eventDispatcher->dispatch(new SettingsUpdatedEvent($owners[$variable], $indexName, $variable));
        }
    }
}
