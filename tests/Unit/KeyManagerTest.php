<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit;

use Meilisearch\Bundle\KeyManager;
use Meilisearch\Client;
use Meilisearch\Contracts\CreateKeyQuery;
use Meilisearch\Contracts\Key;
use Meilisearch\Contracts\KeyAction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * `Key` and `CreateKeyQuery` come from the client on a newer one and from `polyfill.php` on an
 * older one, so these run against whichever is installed and state what both must do.
 */
final class KeyManagerTest extends TestCase
{
    public function testASingleKeyIsReadBackWithItsFields(): void
    {
        $key = $this->manager()->get('7f8e0000-0000-4000-8000-000000000001');

        self::assertSame('7f8e0000-0000-4000-8000-000000000001', $key->getUid());
        self::assertSame('Default Search', $key->getName());
        self::assertSame('the frontend one', $key->getDescription());
        self::assertSame([KeyAction::Search], $key->getActions());
        self::assertSame(['app_posts'], $key->getIndexes());
        self::assertSame('2026-01-01', $key->getCreatedAt()?->format('Y-m-d'));
        self::assertSame('2026-01-02', $key->getUpdatedAt()?->format('Y-m-d'));
        self::assertNull($key->getExpiresAt());
    }

    public function testTheSameFieldsArriveWhicheverWayTheKeyIsBuilt(): void
    {
        $fromArray = Key::fromArray(self::payload());
        $built = $this->manager()->get('7f8e0000-0000-4000-8000-000000000001');

        self::assertSame($built->getUid(), $fromArray->getUid());
        self::assertSame($built->getName(), $fromArray->getName());
        self::assertSame($built->getDescription(), $fromArray->getDescription());
        self::assertSame($built->getActions(), $fromArray->getActions());
        self::assertSame($built->getIndexes(), $fromArray->getIndexes());
        self::assertEquals($built->getCreatedAt(), $fromArray->getCreatedAt());
    }

    public function testTheSnapshotsWildcardIsAnActionLikeAnyOther(): void
    {
        $file = (new \ReflectionEnum(KeyAction::class))->getFileName();

        if (!\is_string($file) || !str_ends_with($file, \DIRECTORY_SEPARATOR.'src'.\DIRECTORY_SEPARATOR.'polyfill.php')) {
            self::markTestSkipped('The installed client declares KeyAction itself, so its cases are not this bundle\'s to complete.');
        }

        // The engine has answered with this action since v1.16, and the conversion throws on a
        // case the enum does not carry - which takes the whole listing down, not just the one key.
        $key = Key::fromArray(['actions' => ['snapshots.*']] + self::payload());

        self::assertSame(['snapshots.*'], array_column($key->getActions(), 'value'));
    }

    public function testAQueryCarriesTheUidItWasGiven(): void
    {
        $query = new CreateKeyQuery([KeyAction::Search], ['*'], 'Named', null, '9a1c0000-0000-4000-8000-000000000002');

        self::assertSame('9a1c0000-0000-4000-8000-000000000002', $query->toArray()['uid'] ?? null);
    }

    public function testAQueryWithoutAUidOmitsTheKeyAltogether(): void
    {
        $query = new CreateKeyQuery([KeyAction::Search], ['*']);

        self::assertArrayNotHasKey('uid', $query->toArray(), 'Meilisearch assigns one when it is absent');
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(): array
    {
        return [
            'uid' => '7f8e0000-0000-4000-8000-000000000001',
            'key' => '7f8e0000-0000-4000-8000-000000000001',
            'name' => 'Default Search',
            'description' => 'the frontend one',
            'actions' => ['search'],
            'indexes' => ['app_posts'],
            'expiresAt' => null,
            'createdAt' => '2026-01-01T00:00:00Z',
            'updatedAt' => '2026-01-02T00:00:00Z',
        ];
    }

    private function manager(): KeyManager
    {
        $http = new MockHttpClient(
            static fn (): MockResponse => new MockResponse(
                json_encode(self::payload(), \JSON_THROW_ON_ERROR),
                ['response_headers' => ['content-type' => 'application/json']],
            ),
            'http://meilisearch.test',
        );

        return new KeyManager(new Client('http://meilisearch.test', 'masterKey', new Psr18Client($http)));
    }
}
