<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\DataCollector;

use Meilisearch\Bundle\Debug\TraceableMeilisearchManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\VarDumper\Cloner\Data;

/**
 * @phpstan-type CollectedCall array{method: string, indexes: list<string>, query: string|null, params: Data, duration: float, memory: int, result: string}
 *
 * @author Antoine Makdessi <amakdessi@me.com>
 */
final class MeilisearchDataCollector extends DataCollector
{
    public function __construct(private readonly TraceableMeilisearchManager $manager)
    {
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $calls = [];
        $duration = 0.0;

        foreach ($this->manager->getCalls() as $call) {
            $duration += $call['duration'];
            // Search parameters are arbitrary user data and may hold objects, so they go through
            // the cloner rather than into the profile as they are.
            $call['params'] = $this->cloneVar($call['params']);
            $calls[] = $call;
        }

        $this->data = [
            'calls' => $calls,
            'duration' => $duration,
        ];
    }

    public function reset(): void
    {
        $this->data = [];
        $this->manager->reset();
    }

    public function getName(): string
    {
        return 'meilisearch';
    }

    /**
     * @return list<CollectedCall>
     */
    public function getCalls(): array
    {
        return $this->data['calls'] ?? [];
    }

    public function getCallCount(): int
    {
        return \count($this->getCalls());
    }

    /**
     * Total time spent in Meilisearch, in milliseconds.
     */
    public function getDuration(): float
    {
        return $this->data['duration'] ?? 0.0;
    }
}
