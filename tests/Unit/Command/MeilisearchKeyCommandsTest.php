<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Command;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Command\MeilisearchKeyCreateCommand;
use Meilisearch\Bundle\Command\MeilisearchKeyDeleteCommand;
use Meilisearch\Bundle\Command\MeilisearchKeyListCommand;
use Meilisearch\Bundle\Command\MeilisearchKeyUpdateCommand;
use Meilisearch\Bundle\KeyManager;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * These drive a real `Client` over a mocked transport, so they run against whichever
 * meilisearch-php the job installed and the compatibility layer is exercised either way.
 */
final class MeilisearchKeyCommandsTest extends TestCase
{
    private const CONFIGURED_INDICES = [
        ['name' => 'posts', 'prefixed_name' => 'app_posts', 'class' => \stdClass::class],
        ['name' => 'products', 'prefixed_name' => 'app_products', 'class' => \stdClass::class],
    ];

    /**
     * @var list<array{method: string, url: string, body: string}>
     */
    private array $requests = [];

    public function testTheListingNamesEveryKey(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:list']);

        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode(), $display);
        self::assertStringContainsString('Default Search', $display);
        self::assertStringContainsString('search', $display);
        self::assertStringContainsString('never', $display, 'a key with no expiry says so rather than showing an empty cell');
    }

    public function testAnEmptyListingSaysSoRatherThanPrintingAnEmptyTable(): void
    {
        $tester = $this->createApplicationTester(keys: []);
        $tester->run(['command' => 'meilisearch:key:list']);

        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode(), $display);
        self::assertStringContainsString('No API keys', $display);
        self::assertStringNotContainsString('UID', $display);
    }

    public function testCreateScopesTheKeyToThePrefixedIndexNames(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run([
            'command' => 'meilisearch:key:create',
            '--actions' => 'search',
            '--indices' => 'posts,products',
            '--name' => 'Frontend search',
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $payload = json_decode($this->requestBodyFor('POST', 'http://meilisearch.test/keys'), true);

        self::assertIsArray($payload);
        self::assertSame(['app_posts', 'app_products'], $payload['indexes'], 'the prefix is the step this command exists to get right');
        self::assertSame(['search'], $payload['actions']);
        self::assertSame('Frontend search', $payload['name']);
    }

    public function testTheCreatedKeyIsPrintedWithTheWarningToStoreItNow(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:create', '--actions' => 'search', '--indices' => 'posts']);

        $display = $tester->getDisplay();

        self::assertStringContainsString('9a1c0000-0000-4000-8000-000000000002', $display);
        self::assertStringContainsString('secret-9a1c0000-0000-4000-8000-000000000002', $display, 'the credential itself, which is not the uid');
        self::assertStringContainsString(
            'Store this key now; meilisearch:key:list does not display key secrets.',
            preg_replace('/\s+/', ' ', $display) ?? $display,
        );
    }

    public function testAKeyWithoutAnExpiryIsCalledOut(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:create', '--actions' => 'search', '--indices' => 'posts']);

        self::assertStringContainsString('never expires', $tester->getDisplay());
    }

    public function testAnUnknownActionIsRefusedBeforeAnyRequestIsSent(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:create', '--actions' => 'serch', '--indices' => 'posts']);

        self::assertSame(2, $tester->getStatusCode());
        self::assertSame([], $this->requests, 'a typo must not reach the server');
    }

    public function testCreateWithoutActionsIsRefused(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:create', '--indices' => 'posts']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame([], $this->requests);
    }

    public function testCreateWithoutIndicesIsRefused(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:create', '--actions' => 'search']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--indices', $tester->getDisplay());
        self::assertSame([], $this->requests);
    }

    public function testCreateWithEmptyIndicesIsRefused(): void
    {
        foreach (['', '   ', ' , '] as $indices) {
            $tester = $this->createApplicationTester();
            $tester->run(['command' => 'meilisearch:key:create', '--actions' => 'search', '--indices' => $indices]);

            self::assertSame(Command::INVALID, $tester->getStatusCode());
            self::assertStringContainsString('--indices', $tester->getDisplay());
            self::assertSame([], $this->requests);
        }
    }

    public function testCreateTrimsWhitespaceAroundCommasInIndices(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run([
            'command' => 'meilisearch:key:create',
            '--actions' => 'search',
            '--indices' => 'posts, products, ',
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $payload = json_decode($this->requestBodyFor('POST', 'http://meilisearch.test/keys'), true);

        self::assertIsArray($payload);
        self::assertSame(['app_posts', 'app_products'], $payload['indexes']);
    }

    public function testCreateKeepsConfiguredPrefixPatternWithoutDoublePrefixing(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run([
            'command' => 'meilisearch:key:create',
            '--actions' => 'search',
            '--indices' => 'app_*',
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $payload = json_decode($this->requestBodyFor('POST', 'http://meilisearch.test/keys'), true);

        self::assertIsArray($payload);
        self::assertSame(['app_*'], $payload['indexes']);
    }

    public function testAStarScopesTheKeyToEveryIndex(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:create', '--actions' => 'search', '--indices' => '*']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $payload = json_decode($this->requestBodyFor('POST', 'http://meilisearch.test/keys'), true);

        self::assertIsArray($payload);
        self::assertSame(['*'], $payload['indexes'], 'a star is passed through rather than prefixed');
    }

    public function testEveryPageOfTheListingIsRead(): void
    {
        $listing = [];

        for ($i = 1; $i <= 21; ++$i) {
            $listing[] = self::key(\sprintf('7f8e0000-0000-4000-8000-%012d', $i), \sprintf('Key %d', $i));
        }

        $tester = $this->createApplicationTester($listing);
        $tester->run(['command' => 'meilisearch:key:list']);

        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode(), $display);
        self::assertStringContainsString('Key 21', $display, 'the engine answers 20 at a time');
    }

    public function testAnIndexNameThatMerelyContainsThePrefixIsStillPrefixed(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:create', '--actions' => 'search', '--indices' => 'my_app_posts']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $payload = json_decode($this->requestBodyFor('POST', 'http://meilisearch.test/keys'), true);

        self::assertIsArray($payload);
        self::assertSame(['app_my_app_posts'], $payload['indexes'], 'the prefix is resolved at the start of the name, not anywhere in it');
    }

    public function testTheExpiryIsSentAsUtcRatherThanRelabelledWallClockTime(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run([
            'command' => 'meilisearch:key:create',
            '--actions' => 'search',
            '--indices' => '*',
            '--expires-at' => '2030-01-01T10:00:00+02:00',
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $payload = json_decode($this->requestBodyFor('POST', 'http://meilisearch.test/keys'), true);

        self::assertIsArray($payload);
        self::assertIsString($payload['expiresAt']);
        self::assertStringStartsWith('2030-01-01T08:00:00', $payload['expiresAt'], 'a key must not outlive the moment it was given');
    }

    public function testDeleteWithAnEmptyKeyIsRefused(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:delete', 'key' => '']);

        self::assertSame(2, $tester->getStatusCode());
        self::assertSame([], $this->requests, 'an empty uid must not reach the server');
    }

    public function testUpdateWithAnEmptyKeyIsRefused(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:update', 'key' => '', '--name' => 'Renamed']);

        self::assertSame(2, $tester->getStatusCode());
        self::assertSame([], $this->requests);
    }

    public function testAnApiRejectionSurfacesRatherThanBeingSwallowed(): void
    {
        $tester = $this->createApplicationTester(reject: true);
        $status = $tester->run(['command' => 'meilisearch:key:list']);

        // The exception carries the HTTP status as its code, and the application uses it; a real
        // CLI clamps it, which only happens when the application exits on its own.
        self::assertNotSame(0, $status, 'a refused request must not read as a successful listing');
        self::assertStringContainsString('invalid', $tester->getDisplay());
    }

    public function testUpdateSendsOnlyTheFieldsThatCanBeUpdated(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run([
            'command' => 'meilisearch:key:update',
            'key' => '7f8e0000-0000-4000-8000-000000000001',
            '--name' => 'Renamed',
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $payload = json_decode($this->requestBodyFor('PATCH', 'http://meilisearch.test/keys/7f8e0000-0000-4000-8000-000000000001'), true);

        self::assertIsArray($payload);
        self::assertSame(['name', 'description'], array_keys($payload), 'actions and indexes are not updatable');
    }

    public function testAnUpdateKeepsTheFieldItWasNotGiven(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run([
            'command' => 'meilisearch:key:update',
            'key' => '7f8e0000-0000-4000-8000-000000000001',
            '--name' => 'Renamed',
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $payload = json_decode($this->requestBodyFor('PATCH', 'http://meilisearch.test/keys/7f8e0000-0000-4000-8000-000000000001'), true);

        self::assertIsArray($payload);
        self::assertSame('Original description', $payload['description'], 'the engine reads a null as a request to clear the field');
    }

    public function testAnUpdateGivingBothFieldsDoesNotReadTheKeyFirst(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run([
            'command' => 'meilisearch:key:update',
            'key' => '7f8e0000-0000-4000-8000-000000000001',
            '--name' => 'Renamed',
            '--description' => 'Rewritten',
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['PATCH'], array_column($this->requests, 'method'), 'nothing to carry over, so the update must not demand keys.get');
    }

    public function testAnEmptyValueClearsTheField(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run([
            'command' => 'meilisearch:key:update',
            'key' => '7f8e0000-0000-4000-8000-000000000001',
            '--description' => '',
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $payload = json_decode($this->requestBodyFor('PATCH', 'http://meilisearch.test/keys/7f8e0000-0000-4000-8000-000000000001'), true);

        self::assertIsArray($payload);
        self::assertNull($payload['description'], 'an empty value is how a field is cleared on purpose');
        self::assertSame('Default Search', $payload['name'], 'the field that was not named is untouched');
    }

    public function testUpdateWithNothingToChangeIsRefused(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:update', 'key' => '7f8e0000-0000-4000-8000-000000000001']);

        self::assertSame(2, $tester->getStatusCode());
        self::assertSame([], $this->requests);
    }

    public function testDeleteRemovesTheKey(): void
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'meilisearch:key:delete', 'key' => '7f8e0000-0000-4000-8000-000000000001']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('DELETE', $this->requests[0]['method']);
    }

    private function requestBodyFor(string $method, string $url): string
    {
        foreach ($this->requests as $request) {
            if ($request['method'] === $method && $request['url'] === $url) {
                return $request['body'];
            }
        }

        self::fail(\sprintf('No "%s %s" request was sent.', $method, $url));
    }

    /**
     * One page of the listing, as the engine answers it: 20 at a time unless asked otherwise.
     *
     * @param list<array<string, mixed>> $listing
     */
    private static function page(array $listing, int $offset): MockResponse
    {
        $limit = 20;

        return new MockResponse(json_encode([
            'results' => \array_slice($listing, $offset, $limit),
            'offset' => $offset,
            'limit' => $limit,
            'total' => \count($listing),
        ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function key(string $uid, string $name, ?string $expiresAt = null, ?string $description = null): array
    {
        return [
            'uid' => $uid,
            // Deliberately not the uid: an assertion on the uid alone passes just as well with
            // the credential missing from the output.
            'key' => 'secret-'.$uid,
            'name' => $name,
            'description' => $description,
            'actions' => ['search'],
            'indexes' => ['*'],
            'expiresAt' => $expiresAt,
            'createdAt' => '2026-01-01T00:00:00Z',
            'updatedAt' => '2026-01-01T00:00:00Z',
        ];
    }

    /**
     * @param list<array<string, mixed>>|null $keys the listing's contents; null for the default one
     */
    private function createApplicationTester(?array $keys = null, bool $reject = false): ApplicationTester
    {
        $this->requests = [];
        $listing = $keys ?? [self::key('7f8e0000-0000-4000-8000-000000000001', 'Default Search')];

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($listing, $reject): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => (string) ($options['body'] ?? '')];

            if ($reject) {
                return new MockResponse(
                    '{"message":"The provided API key is invalid.","code":"invalid_api_key","type":"auth","link":"https://example.test"}',
                    ['http_code' => 403, 'response_headers' => ['content-type' => 'application/json']],
                );
            }

            // The client spells the collection URL with a trailing slash, and the listing carries
            // its page in the query string.
            $path = rtrim((string) parse_url($url, \PHP_URL_PATH), '/');
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

            return match ($method.' '.$path) {
                'GET /keys' => self::page($listing, isset($query['offset']) ? (int) $query['offset'] : 0),
                'GET /keys/7f8e0000-0000-4000-8000-000000000001' => new MockResponse(json_encode(
                    self::key('7f8e0000-0000-4000-8000-000000000001', 'Default Search', null, 'Original description'),
                    \JSON_THROW_ON_ERROR,
                ), ['response_headers' => ['content-type' => 'application/json']]),
                'POST /keys' => new MockResponse(json_encode(
                    self::key('9a1c0000-0000-4000-8000-000000000002', 'Frontend search'),
                    \JSON_THROW_ON_ERROR,
                ), ['http_code' => 201, 'response_headers' => ['content-type' => 'application/json']]),
                'PATCH /keys/7f8e0000-0000-4000-8000-000000000001' => new MockResponse(json_encode(
                    self::key('7f8e0000-0000-4000-8000-000000000001', 'Renamed'),
                    \JSON_THROW_ON_ERROR,
                ), ['response_headers' => ['content-type' => 'application/json']]),
                'DELETE /keys/7f8e0000-0000-4000-8000-000000000001' => new MockResponse('', ['http_code' => 204]),
                default => throw new \LogicException(\sprintf('Unexpected request "%s %s".', $method, $url)),
            };
        });

        $searchManager = $this->createStub(SearchManagerInterface::class);
        $searchManager->method('getConfiguration')->willReturn(new Collection([
            'prefix' => 'app_',
            'indices' => self::CONFIGURED_INDICES,
        ]));

        $keys = new KeyManager(new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient)));

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCommandLoader(new FactoryCommandLoader([
            'meilisearch:key:list' => static fn () => new MeilisearchKeyListCommand($keys),
            'meilisearch:key:create' => static fn () => new MeilisearchKeyCreateCommand($searchManager, $keys),
            'meilisearch:key:update' => static fn () => new MeilisearchKeyUpdateCommand($keys),
            'meilisearch:key:delete' => static fn () => new MeilisearchKeyDeleteCommand($keys),
        ]));

        return new ApplicationTester($application);
    }
}
