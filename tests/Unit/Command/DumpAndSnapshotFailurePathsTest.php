<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Command;

use Meilisearch\Bundle\Command\MeilisearchDumpCreateCommand;
use Meilisearch\Bundle\Command\MeilisearchSnapshotCreateCommand;
use Meilisearch\Bundle\Engine;
use Meilisearch\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The paths a real instance will not produce on demand: a refused request, a wait that runs out,
 * and a task that finishes in a status other than Succeeded.
 *
 * The transport is mocked rather than the client, because `createDump()` returns an array on the
 * oldest supported client and a Task on the newest - a doubled client would pin one of the two and
 * fail on the other.
 */
final class DumpAndSnapshotFailurePathsTest extends TestCase
{
    /**
     * @return iterable<string, array{non-empty-string, \Closure(Engine): Command}>
     */
    public static function commands(): iterable
    {
        yield 'dump' => ['dump', static fn (Engine $engine): Command => new MeilisearchDumpCreateCommand($engine)];
        yield 'snapshot' => ['snapshot', static fn (Engine $engine): Command => new MeilisearchSnapshotCreateCommand($engine)];
    }

    /**
     * @param \Closure(Engine): Command $factory
     */
    #[DataProvider('commands')]
    public function testARefusedRequestIsReportedAndFails(string $noun, \Closure $factory): void
    {
        $tester = $this->tester($factory, static fn (string $method, string $url): MockResponse => new MockResponse(
            '{"message":"The provided API key is invalid.","code":"invalid_api_key","type":"auth","link":"https://example.test"}',
            ['http_code' => 403, 'response_headers' => ['content-type' => 'application/json']],
        ));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString(\sprintf('Cannot create the %s', $noun), $tester->getDisplay());
    }

    /**
     * @param \Closure(Engine): Command $factory
     */
    #[DataProvider('commands')]
    public function testAWaitThatRunsOutSaysTheTaskIsStillRunning(string $noun, \Closure $factory): void
    {
        // The task never leaves `enqueued`, so the wait runs out instead of returning.
        $tester = $this->tester($factory, static fn (string $method, string $url): MockResponse => self::taskResponse('enqueued', 42));

        self::assertSame(1, $tester->execute(['--response-timeout' => '100']));

        $display = $tester->getDisplay();
        $normalized = preg_replace('/\s+/', ' ', $display);
        self::assertIsString($normalized);
        self::assertStringContainsString('[WARNING]', $display);
        self::assertStringContainsString(
            \sprintf('Timed out after 100ms waiting for %s task 42; it is still running on Meilisearch.', $noun),
            $normalized
        );
    }

    /**
     * @param \Closure(Engine): Command $factory
     */
    #[DataProvider('commands')]
    public function testAFailedTaskIsReportedWithItsMessage(string $noun, \Closure $factory): void
    {
        $tester = $this->tester($factory, static fn (string $method, string $url): MockResponse => self::isTaskPoll($url)
            ? self::taskResponse('failed')
            : self::taskResponse('enqueued'));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('could not write to disk', $tester->getDisplay());
    }

    /**
     * A canceled task is TERMINAL, so `wait()` returns it like any other. Reporting success here
     * would tell a deploy script a backup exists when it does not.
     *
     * @param \Closure(Engine): Command $factory
     */
    #[DataProvider('commands')]
    public function testACanceledTaskIsNotReportedAsCreated(string $noun, \Closure $factory): void
    {
        $tester = $this->tester($factory, static fn (string $method, string $url): MockResponse => self::isTaskPoll($url)
            ? self::taskResponse('canceled')
            : self::taskResponse('enqueued'));

        self::assertSame(1, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('canceled', $display);
        self::assertStringNotContainsString('[OK]', $display);
    }

    private static function isTaskPoll(string $url): bool
    {
        return str_contains($url, '/tasks/');
    }

    private static function taskResponse(string $status, int $taskUid = 1): MockResponse
    {
        $task = [
            'taskUid' => $taskUid,
            'uid' => $taskUid,
            'indexUid' => null,
            'status' => $status,
            'type' => 'dumpCreation',
            'enqueuedAt' => '2026-12-10T00:00:00Z',
        ];

        if ('failed' === $status) {
            $task['error'] = [
                'message' => 'could not write to disk',
                'code' => 'internal',
                'type' => 'internal',
                'link' => 'https://example.test',
            ];
        }

        return new MockResponse(json_encode($task, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * @param \Closure(Engine): Command              $factory
     * @param \Closure(string, string): MockResponse $answer
     */
    private function tester(\Closure $factory, \Closure $answer): CommandTester
    {
        $http = new Psr18Client(new MockHttpClient($answer, 'http://meilisearch.test'));

        return new CommandTester($factory(new Engine(new Client('http://meilisearch.test', null, $http))));
    }
}
