<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Command;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Command\MeilisearchResetSettingsCommand;
use Meilisearch\Bundle\Exception\InvalidSettingName;
use Meilisearch\Bundle\Exception\TaskException;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Tests\Entity\Comment;
use Meilisearch\Bundle\Tests\Entity\Page;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Bundle\Tests\Entity\Tag;
use Meilisearch\Client;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MeilisearchResetSettingsCommandTest extends TestCase
{
    private const CONFIGURED_INDICES = [
        ['name' => 'comments', 'prefixed_name' => 'app_comments', 'class' => Comment::class],
        ['name' => 'pages', 'prefixed_name' => 'app_pages', 'class' => Page::class],
        ['name' => 'tags', 'prefixed_name' => 'app_tags', 'class' => Tag::class],
        ['name' => 'posts', 'prefixed_name' => 'app_posts', 'class' => Post::class],
    ];

    /**
     * @var list<string>
     */
    private array $requests = [];

    /**
     * @var array<string, mixed>
     */
    private array $configuration = [];

    protected function setUp(): void
    {
        $this->requests = [];
        $this->configuration = ['prefix' => 'app_', 'indices' => self::CONFIGURED_INDICES];
    }

    public function testAnUnknownSettingNameIsRefusedBeforeAnyRequestIsSent(): void
    {
        // A valid name is given first: the refusal has to come from resolving them all up front,
        // not from reaching the invalid one after the valid one was already reset.
        self::assertStringStartsWith(
            'Invalid setting name: "stopwords".',
            $this->refusalFor(['stopWords', 'stopwords'])
        );

        self::assertSame([], $this->requests);
    }

    public function testTheRefusalListsNamesThatMeilisearchPhpActuallyResets(): void
    {
        $listed = $this->listedSettingNames($this->refusalFor(['nope']));

        self::assertNotSame([], $listed);

        // Whatever class the installed client returns here, every listed name has to resolve on it.
        // Building it must send no request, which the throwing transport below asserts.
        $endpoint = (new Client('http://meilisearch.test', 'masterKey', new Psr18Client(new MockHttpClient(
            static fn (): MockResponse => throw new \LogicException('deriving the setting names sent a request')
        ))))->index('_');

        foreach ($listed as $name) {
            self::assertTrue(
                method_exists($endpoint, 'reset'.ucfirst($name)),
                \sprintf('"%s" is listed as valid but %s::reset%s() does not exist', $name, $endpoint::class, ucfirst($name))
            );
        }

        // resetSettings() is what the command calls with no --setting, so it is not a value for it.
        self::assertNotContains('settings', $listed);
    }

    public function testASingleSettingIsResetOnTheGivenIndex(): void
    {
        $applicationTester = $this->createApplicationTester();
        $applicationTester->run([
            'command' => 'meilisearch:reset-settings',
            '--indices' => 'posts',
            '--setting' => ['stopWords'],
        ]);

        self::assertSame([
            'DELETE http://meilisearch.test/indexes/app_posts/settings/stop-words',
            'GET http://meilisearch.test/tasks/1',
        ], $this->requests);

        self::assertSame(<<<'EOD'
Reset "stopWords" of app_posts
Done!

EOD, $applicationTester->getDisplay());
        $applicationTester->assertCommandIsSuccessful();
    }

    public function testSeveralSettingsAreResetInTheOrderTheyWereGiven(): void
    {
        $applicationTester = $this->createApplicationTester();
        $applicationTester->run([
            'command' => 'meilisearch:reset-settings',
            '--indices' => 'posts',
            '--setting' => ['typoTolerance', 'stopWords'],
        ]);

        self::assertSame([
            'DELETE http://meilisearch.test/indexes/app_posts/settings/typo-tolerance',
            'GET http://meilisearch.test/tasks/1',
            'DELETE http://meilisearch.test/indexes/app_posts/settings/stop-words',
            'GET http://meilisearch.test/tasks/2',
        ], $this->requests);

        self::assertSame(<<<'EOD'
Reset "typoTolerance" of app_posts
Reset "stopWords" of app_posts
Done!

EOD, $applicationTester->getDisplay());
        $applicationTester->assertCommandIsSuccessful();
    }

    public function testEverySettingIsResetAtOnceWhenNoSettingIsGiven(): void
    {
        $applicationTester = $this->createApplicationTester();
        $applicationTester->run([
            'command' => 'meilisearch:reset-settings',
            '--indices' => 'posts',
        ]);

        self::assertSame([
            'DELETE http://meilisearch.test/indexes/app_posts/settings',
            'GET http://meilisearch.test/tasks/1',
        ], $this->requests);

        self::assertSame(<<<'EOD'
Reset all settings of app_posts
Done!

EOD, $applicationTester->getDisplay());
        $applicationTester->assertCommandIsSuccessful();
    }

    public function testEveryConfiguredIndexIsResetWhenNoIndexIsGiven(): void
    {
        $applicationTester = $this->createApplicationTester();
        $applicationTester->run(['command' => 'meilisearch:reset-settings']);

        self::assertSame([
            'DELETE http://meilisearch.test/indexes/app_comments/settings',
            'GET http://meilisearch.test/tasks/1',
            'DELETE http://meilisearch.test/indexes/app_pages/settings',
            'GET http://meilisearch.test/tasks/2',
            'DELETE http://meilisearch.test/indexes/app_tags/settings',
            'GET http://meilisearch.test/tasks/3',
            'DELETE http://meilisearch.test/indexes/app_posts/settings',
            'GET http://meilisearch.test/tasks/4',
        ], $this->requests);

        self::assertSame(<<<'EOD'
Reset all settings of app_comments
Reset all settings of app_pages
Reset all settings of app_tags
Reset all settings of app_posts
Done!

EOD, $applicationTester->getDisplay());
        $applicationTester->assertCommandIsSuccessful();
    }

    public function testAnIndexNameThatMatchesNothingIsReportedAndFailsWithoutAnyRequest(): void
    {
        $applicationTester = $this->createApplicationTester();
        $applicationTester->run([
            'command' => 'meilisearch:reset-settings',
            '--indices' => 'typo',
        ]);

        self::assertSame([], $this->requests);

        self::assertSame(<<<'EOD'
Cannot reset settings of app_typo. Not found.

EOD, $applicationTester->getDisplay());
        self::assertSame(1, $applicationTester->getStatusCode());
    }

    public function testAMatchedIndexIsResetWhileAnUnmatchedOneStillFailsTheCommand(): void
    {
        $applicationTester = $this->createApplicationTester();
        $applicationTester->run([
            'command' => 'meilisearch:reset-settings',
            '--indices' => 'posts,typo',
        ]);

        // The matched index is reset: one unknown name does not cost the work that was asked for.
        self::assertSame([
            'DELETE http://meilisearch.test/indexes/app_posts/settings',
            'GET http://meilisearch.test/tasks/1',
        ], $this->requests);

        self::assertSame(<<<'EOD'
Cannot reset settings of app_typo. Not found.
Reset all settings of app_posts

EOD, $applicationTester->getDisplay());
        self::assertSame(1, $applicationTester->getStatusCode());
    }

    /**
     * @param list<string> $settings
     */
    private function refusalFor(array $settings): string
    {
        $applicationTester = $this->createApplicationTester(false);

        try {
            $applicationTester->run([
                'command' => 'meilisearch:reset-settings',
                '--indices' => 'posts',
                '--setting' => $settings,
            ]);
        } catch (InvalidSettingName $e) {
            return $e->getMessage();
        }

        self::fail('the command did not refuse the setting names '.implode(', ', $settings));
    }

    public function testAFailedResetIsReportedRatherThanPassedOver(): void
    {
        $applicationTester = $this->createApplicationTester(false, 'app_tags');

        try {
            $applicationTester->run(['command' => 'meilisearch:reset-settings', '--indices' => 'tags']);
            self::fail('the command did not report the failed task');
        } catch (TaskException $e) {
            self::assertSame('Index `app_tags` not found.', $e->getMessage());
        }

        self::assertSame([
            'DELETE http://meilisearch.test/indexes/app_tags/settings',
            'GET http://meilisearch.test/tasks/1',
        ], $this->requests);
    }

    public function testACanceledResetIsReportedRatherThanCountedAsDone(): void
    {
        // A canceled task is terminal, so wait() returns it: the reset never ran and saying it did
        // would be the one thing the output must not claim.
        $applicationTester = $this->createApplicationTester(false, null, 'app_tags');

        try {
            $applicationTester->run(['command' => 'meilisearch:reset-settings', '--indices' => 'tags']);
            self::fail('the command did not report the canceled task');
        } catch (TaskException $e) {
            self::assertSame('Resetting all settings of "app_tags" was canceled.', $e->getMessage());
        }

        self::assertSame([
            'DELETE http://meilisearch.test/indexes/app_tags/settings',
            'GET http://meilisearch.test/tasks/1',
        ], $this->requests);
    }

    public function testIndexNamesThatAreOnlyLooselyEqualAreBothReset(): void
    {
        // '1' == '01' is true: PHP compares two numeric strings numerically, so a non-strict
        // uniqueness check keeps only one of them and the command still reports Done!.
        $this->configuration = ['prefix' => '', 'indices' => [
            ['name' => '1', 'prefixed_name' => '1', 'class' => Post::class],
            ['name' => '01', 'prefixed_name' => '01', 'class' => Page::class],
        ]];

        $applicationTester = $this->createApplicationTester();
        $applicationTester->run(['command' => 'meilisearch:reset-settings']);

        self::assertSame([
            'DELETE http://meilisearch.test/indexes/1/settings',
            'GET http://meilisearch.test/tasks/1',
            'DELETE http://meilisearch.test/indexes/01/settings',
            'GET http://meilisearch.test/tasks/2',
        ], $this->requests);

        self::assertSame(<<<'EOD'
Reset all settings of 1
Reset all settings of 01
Done!

EOD, $applicationTester->getDisplay());
        $applicationTester->assertCommandIsSuccessful();
    }

    public function testWhitespaceAroundCommasInIndicesIsTrimmed(): void
    {
        $applicationTester = $this->createApplicationTester();
        $applicationTester->run([
            'command' => 'meilisearch:reset-settings',
            '--indices' => 'posts, tags, ',
        ]);

        self::assertSame([
            'DELETE http://meilisearch.test/indexes/app_tags/settings',
            'GET http://meilisearch.test/tasks/1',
            'DELETE http://meilisearch.test/indexes/app_posts/settings',
            'GET http://meilisearch.test/tasks/2',
        ], $this->requests);

        $applicationTester->assertCommandIsSuccessful();
    }

    #[TestWith([''])]
    #[TestWith(['   '])]
    #[TestWith([' , '])]
    public function testAnEmptyIndicesOptionIsRejectedWithoutResettingAnyIndex(string $indices): void
    {
        $applicationTester = $this->createApplicationTester();
        $applicationTester->run([
            'command' => 'meilisearch:reset-settings',
            '--indices' => $indices,
        ]);

        self::assertSame([], $this->requests);
        self::assertSame(1, $applicationTester->getStatusCode());
        self::assertStringContainsString('--indices', $applicationTester->getDisplay());
        self::assertStringNotContainsString('Done!', $applicationTester->getDisplay());
    }

    private function createApplicationTester(bool $catchExceptions = true, ?string $failingIndex = null, ?string $canceledIndex = null): ApplicationTester
    {
        $taskUid = 0;
        $taskIndexes = [];

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$taskUid, &$taskIndexes, $failingIndex, $canceledIndex): MockResponse {
            $this->requests[] = $method.' '.$url;

            if ('DELETE' === $method && 1 === preg_match('#/indexes/([^/]+)/settings#', $url, $matches)) {
                $taskIndexes[++$taskUid] = $matches[1];

                return self::jsonResponse(202, self::task($taskUid, $matches[1], 'enqueued'));
            }

            if ('GET' === $method && 1 === preg_match('#/tasks/(\d+)$#', $url, $matches)) {
                $uid = (int) $matches[1];
                $indexUid = $taskIndexes[$uid];

                return self::jsonResponse(200, self::task($uid, $indexUid, match ($indexUid) {
                    $failingIndex => 'failed',
                    $canceledIndex => 'canceled',
                    default => 'succeeded',
                }));
            }

            throw new \LogicException(\sprintf('Unexpected request "%s %s".', $method, $url));
        });

        $searchManager = $this->createStub(SearchManagerInterface::class);
        $searchManager->method('getConfiguration')->willReturn(new Collection($this->configuration));

        $client = new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient));
        $command = new MeilisearchResetSettingsCommand($searchManager, $client);

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions($catchExceptions);
        $application->setCommandLoader(new FactoryCommandLoader(['meilisearch:reset-settings' => fn () => $command]));

        return new ApplicationTester($application);
    }

    /**
     * @return list<string>
     */
    private function listedSettingNames(string $message): array
    {
        if (1 !== preg_match('/Valid settings are: ([^.]+)\./', $message, $matches)) {
            self::fail('the refusal does not list the valid settings: '.$message);
        }

        return array_map(trim(...), explode(',', $matches[1]));
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function jsonResponse(int $statusCode, array $body): MockResponse
    {
        return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR), [
            'http_code' => $statusCode,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function task(int $taskUid, string $indexUid, string $status): array
    {
        return [
            'taskUid' => $taskUid,
            'uid' => $taskUid,
            'batchUid' => $taskUid,
            'indexUid' => $indexUid,
            'status' => $status,
            'type' => 'settingsUpdate',
            'canceledBy' => null,
            'details' => [],
            'error' => 'failed' === $status ? [
                'message' => 'Index `'.$indexUid.'` not found.',
                'code' => 'index_not_found',
                'type' => 'invalid_request',
                'link' => 'https://docs.meilisearch.com/errors#index_not_found',
            ] : null,
            'duration' => 'PT0.000455668S',
            'enqueuedAt' => '2026-12-03T10:01:29.520465955Z',
            'startedAt' => '2026-12-03T10:01:29.529280744Z',
            'finishedAt' => '2026-12-03T10:01:29.529736412Z',
        ];
    }
}
