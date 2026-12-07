<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Messenger;

/**
 * Requests the (re)indexing of searchable objects.
 *
 * Only index names, class names and identifiers are transported: the handler
 * reloads the live objects through the data provider of the given index before
 * normalizing them, so the message stays small and serialization-safe across
 * transports.
 *
 * The index name is only used to resolve the data provider that loads the
 * objects; once loaded they are indexed into every index they belong to.
 */
final class IndexSearchablesMessage
{
    /**
     * Declared with a default instead of promoted readonly: a message serialized before this
     * property existed carries no value for it, and unserializing applies the default, where a
     * readonly property would stay uninitialized and throw when the handler reads it.
     */
    private bool $removeUnindexable = false;

    /**
     * @param array<non-empty-string, array<class-string, list<int|string>>> $identifiersByIndex Index name (without prefix) => class name => normalized identifiers
     */
    public function __construct(
        private readonly array $identifiersByIndex,
        bool $removeUnindexable = false,
    ) {
        $this->removeUnindexable = $removeUnindexable;
    }

    /**
     * Whether entities that no longer satisfy their index's `index_if` should be removed.
     *
     * The `get` prefix is what carries the flag across a transport. Messenger's Symfony
     * serializer normalizes through `ObjectNormalizer`, which reads a private property
     * through a `get`/`is`/`has`/`can` accessor; up to symfony/serializer 8.0 that is the
     * only name it looks for, so an unprefixed accessor left the flag out of the payload
     * and the handler read the constructor default instead.
     */
    public function getRemoveUnindexable(): bool
    {
        return $this->removeUnindexable;
    }

    /**
     * @return array<non-empty-string, array<class-string, list<int|string>>>
     */
    public function getIdentifiersByIndex(): array
    {
        return $this->identifiersByIndex;
    }
}
