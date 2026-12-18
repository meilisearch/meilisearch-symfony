<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\DataProvider;

use Meilisearch\Bundle\DataProvider\DataProviderInterface;

/**
 * A data provider backed by a map, for tests that exercise hydration without a database.
 *
 * It answers only for the identifiers it is given. A stub that returns the same objects whatever
 * it is asked cannot distinguish a caller that passes the right identifiers from one that passes
 * none, which leaves the identifier half of hydration unobserved.
 *
 * @template T of object
 *
 * @implements DataProviderInterface<T>
 */
final class InMemoryDataProvider implements DataProviderInterface
{
    /**
     * @param array<int|string, T> $objectsById keyed by the document id the engine returns
     * @param non-empty-string     $primaryKey
     */
    public function __construct(
        private readonly array $objectsById,
        private readonly string $primaryKey = 'id',
    ) {
    }

    public function provide(int $limit, int $offset): array
    {
        return \array_slice(array_values($this->objectsById), $offset, $limit);
    }

    public function loadByIdentifiers(array $identifiers): iterable
    {
        foreach ($identifiers as $identifier) {
            if (!\is_int($identifier) && !\is_string($identifier)) {
                continue;
            }

            if (isset($this->objectsById[$identifier])) {
                yield $this->objectsById[$identifier];
            }
        }
    }

    public function getIdentifierValues(object $object): array
    {
        $id = array_search($object, $this->objectsById, true);

        if (false === $id) {
            throw new \InvalidArgumentException('This object did not come from this data provider, so it has no identifier here.');
        }

        return [$this->primaryKey => $id];
    }

    public function normalizeIdentifiers(array $identifiers): string|int
    {
        $value = $identifiers[$this->primaryKey] ?? null;

        if (\is_int($value)) {
            return $value;
        }

        if (\is_string($value) && '' !== $value) {
            return $value;
        }

        throw new \InvalidArgumentException(\sprintf('No usable "%s" identifier was given.', $this->primaryKey));
    }

    public function denormalizeIdentifier(string $identifier): array
    {
        return [$this->primaryKey => $identifier];
    }

    public function cleanup(): void
    {
    }
}
