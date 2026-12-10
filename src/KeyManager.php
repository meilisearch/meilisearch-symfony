<?php

declare(strict_types=1);

namespace Meilisearch\Bundle;

use Meilisearch\Client;
use Meilisearch\Contracts\CreateKeyQuery;
use Meilisearch\Contracts\Key;
use Meilisearch\Contracts\KeyAction;
use Meilisearch\Contracts\KeysQuery;
use Meilisearch\Contracts\UpdateKeyQuery;

/**
 * Key management against either supported client.
 *
 * The older client takes an array where the newer one takes a query object, `updateKey()` differs
 * in arity between them, and both return a key object of their own. Everything this class returns
 * is a `Key`, whether the client built it or `polyfill.php` did.
 */
final class KeyManager
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Every key, read page by page: the engine answers 20 at a time, and a listing cut off there
     * hides the uid the other commands are given.
     *
     * @return list<Key>
     */
    public function all(): array
    {
        $keys = [];
        $query = new KeysQuery();

        do {
            $page = $this->client->getKeys($query->setOffset(\count($keys)));
            $results = $page->getResults();

            foreach ($results as $key) {
                $keys[] = self::normalize($key);
            }
        } while ([] !== $results && \count($keys) < $page->getTotal());

        return $keys;
    }

    public function get(string $keyOrUid): Key
    {
        return self::normalize($this->client->getKey($keyOrUid));
    }

    public function create(CreateKeyQuery $query): Key
    {
        if (!$this->clientTakesQueryObjects()) {
            // @phpstan-ignore argument.type (the older client takes the payload as an array)
            return self::normalize($this->client->createKey($query->toArray()));
        }

        return self::normalize($this->client->createKey($query));
    }

    public function update(UpdateKeyQuery $query): Key
    {
        if (!$this->clientTakesQueryObjects()) {
            // @phpstan-ignore arguments.count, argument.type (the older client takes the uid and the payload separately)
            return self::normalize($this->client->updateKey($query->keyOrUid, $query->toArray()));
        }

        return self::normalize($this->client->updateKey($query));
    }

    public function delete(string $keyOrUid): void
    {
        $this->client->deleteKey($keyOrUid);
    }

    /**
     * Read from the client rather than from `class_exists()`: once the polyfill has defined the
     * query classes, their presence says nothing about which client is installed.
     */
    private function clientTakesQueryObjects(): bool
    {
        $parameters = (new \ReflectionMethod($this->client, 'createKey'))->getParameters();

        return isset($parameters[0]) && 'array' !== (string) $parameters[0]->getType();
    }

    private static function normalize(object $key): Key
    {
        if ($key instanceof Key) {
            return $key;
        }

        // The older client's key object, which carries the same fields under the same getters.
        return new Key(
            $key->getUid() ?? '',
            $key->getKey() ?? '',
            array_map(static fn (string $action): KeyAction => KeyAction::from($action), $key->getActions() ?? []),
            $key->getIndexes() ?? [],
            $key->getName(),
            $key->getDescription(),
            $key->getExpiresAt(),
            $key->getCreatedAt(),
            $key->getUpdatedAt(),
        );
    }
}
