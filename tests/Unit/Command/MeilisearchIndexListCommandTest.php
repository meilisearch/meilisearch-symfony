<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Command;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Command\MeilisearchIndexListCommand;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MeilisearchIndexListCommandTest extends TestCase
{
    private const CONFIGURED_INDICES = [
        ['name' => 'posts', 'prefixed_name' => 'app_posts', 'class' => Post::class],
    ];

    private const STATS = [
        'numberOfDocuments' => 3,
        'isIndexing' => false,
        'fieldDistribution' => ['id' => 3],
    ];

    public function testEachIndexIsMarkedByWhetherAConfigurationDeclaresIt(): void
    {
        $display = $this->list([
            'app_posts' => self::STATS,
            'an_index_nothing_declares' => self::STATS,
            '_tmp_app_posts' => self::STATS,
        ]);

        self::assertMatchesRegularExpression('/\s app_posts\s+3\s+yes\s/', $display);
        self::assertStringContainsString('NO - no configuration declares this index', $display);
        self::assertStringContainsString('NO - leftover from an interrupted --swap-indices', $display);
    }

    /**
     * An all-digit UID is a legitimate index name, and `/stats` is decoded into an associative
     * array, so PHP hands that key back as an int. Under strict_types the classification call
     * then fails on the type, and the failure is the whole table rather than the one row.
     */
    public function testAnIndexWhoseNameIsAllDigitsIsListedLikeAnyOther(): void
    {
        $display = $this->list([
            'app_posts' => self::STATS,
            '123' => self::STATS,
        ]);

        self::assertMatchesRegularExpression('/\s123\s+3\s+NO - no configuration declares this index\s/', $display);
        self::assertMatchesRegularExpression('/\s app_posts\s+3\s+yes\s/', $display);
    }

    /**
     * @param array<int|string, array<string, mixed>> $indexes the int arm is the point: an all-digit UID is already an int key here
     */
    private function list(array $indexes): string
    {
        $body = json_encode(['databaseSize' => 1024, 'usedDatabaseSize' => 512, 'indexes' => $indexes], \JSON_THROW_ON_ERROR);

        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse($body, ['response_headers' => ['content-type' => 'application/json']]));

        $searchManager = $this->createStub(SearchManagerInterface::class);
        $searchManager->method('getConfiguration')->willReturn(new Collection([
            'prefix' => 'app_',
            'indices' => self::CONFIGURED_INDICES,
        ]));

        $client = new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient));

        $commandTester = new CommandTester(new MeilisearchIndexListCommand($searchManager, new Engine($client)));
        $commandTester->execute([]);

        return $commandTester->getDisplay();
    }
}
