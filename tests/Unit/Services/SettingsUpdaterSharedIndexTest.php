<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Services\SettingsUpdater;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The settings of a physical index declared by several configurations.
 *
 * `update()` resolved the index with `firstWhere('prefixed_name', ...)`, so only the first
 * declaration's settings were ever sent and every other one was dropped without a word.
 */
final class SettingsUpdaterSharedIndexTest extends TestCase
{
    /**
     * @var list<array{string, array<mixed>}>
     */
    private array $sent = [];

    public function testASettingOnlyALaterConfigurationDeclaresReachesTheIndex(): void
    {
        $this->updater([
            $this->index('shared', Post::class, ['searchableAttributes' => ['title']]),
            $this->index('shared', Article::class, ['stopWords' => ['the']]),
        ])->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/searchable-attributes', ['title']],
            ['PUT /indexes/app_shared/settings/stop-words', ['the']],
        ], $this->sent);
    }

    public function testTheEarlierDeclarationWinsOnASettingBothCarry(): void
    {
        $this->updater([
            $this->index('shared', Post::class, ['stopWords' => ['the']]),
            $this->index('shared', Article::class, ['stopWords' => ['a']]),
        ])->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/stop-words', ['the']],
        ], $this->sent);
    }

    public function testAConfigurationWithNoSettingsContributesNothingAndBlocksNothing(): void
    {
        $this->updater([
            $this->index('shared', Post::class, []),
            $this->index('shared', Article::class, ['stopWords' => ['the']]),
        ])->update('app_shared');

        self::assertSame([
            ['PUT /indexes/app_shared/settings/stop-words', ['the']],
        ], $this->sent);
    }

    public function testAnIndexDeclaredOnceIsUnaffected(): void
    {
        $this->updater([
            $this->index('solo', Post::class, ['stopWords' => ['the']]),
            $this->index('other', Article::class, ['stopWords' => ['a']]),
        ])->update('app_solo');

        self::assertSame([
            ['PUT /indexes/app_solo/settings/stop-words', ['the']],
        ], $this->sent);
    }

    /**
     * @param non-empty-string     $name
     * @param class-string         $class
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private function index(string $name, string $class, array $settings): array
    {
        return [
            'name' => $name,
            'prefixed_name' => 'app_'.$name,
            'class' => $class,
            'class_scoping_attribute' => null,
            'settings' => $settings,
        ];
    }

    /**
     * @param list<array<string, mixed>> $indices
     */
    private function updater(array $indices): SettingsUpdater
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ('PUT' === $method) {
                $this->sent[] = [$method.' '.parse_url($url, \PHP_URL_PATH), json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR)];
            }

            return new MockResponse(json_encode([
                'taskUid' => 1,
                'uid' => 1,
                'indexUid' => 'app_shared',
                'status' => 'succeeded',
                'type' => 'settingsUpdate',
                'enqueuedAt' => '2026-01-01T00:00:00Z',
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $searchManager = $this->createStub(SearchManagerInterface::class);
        $searchManager->method('getConfiguration')->willReturn(new Collection(['indices' => $indices]));

        return new SettingsUpdater(
            $searchManager,
            new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient)),
            $this->createStub(EventDispatcherInterface::class),
        );
    }
}
