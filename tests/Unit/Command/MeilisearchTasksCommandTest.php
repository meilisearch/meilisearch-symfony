<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Command;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Command\MeilisearchTasksCancelCommand;
use Meilisearch\Bundle\Command\MeilisearchTasksCommand;
use Meilisearch\Bundle\Command\MeilisearchTasksDeleteCommand;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MeilisearchTasksCommandTest extends TestCase
{
    private const CONFIGURED_INDICES = [
        ['name' => 'posts', 'prefixed_name' => 'app_posts', 'class' => Post::class],
    ];

    /**
     * @var list<string>
     */
    private array $requests = [];

    /**
     * @return iterable<string, array{\Closure(SearchManagerInterface, Engine): Command}>
     */
    public static function taskCommands(): iterable
    {
        yield 'list' => [static fn (SearchManagerInterface $m, Engine $e): Command => new MeilisearchTasksCommand($m, $e)];
        yield 'cancel' => [static fn (SearchManagerInterface $m, Engine $e): Command => new MeilisearchTasksCancelCommand($m, $e)];
        yield 'delete' => [static fn (SearchManagerInterface $m, Engine $e): Command => new MeilisearchTasksDeleteCommand($m, $e)];
    }

    /**
     * A cast would send uid 0, which is a real task - and for the delete command that is not
     * recoverable. The assertion is that NOTHING was dispatched, not merely that it failed.
     *
     * @param \Closure(SearchManagerInterface, Engine): Command $factory
     */
    #[DataProvider('taskCommands')]
    public function testAUidThatIsNotAUidNeverReachesTheEngine(\Closure $factory): void
    {
        $commandTester = new CommandTester($this->createCommand($factory, '{"results":[],"total":0,"limit":20,"from":0,"next":null}'));

        try {
            $commandTester->execute(['--uid' => 'abc']);
            self::fail('Expected the command to refuse a --uid that is not a task uid.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('--uid', $e->getMessage());
            self::assertStringContainsString('abc', $e->getMessage());
        }

        self::assertSame([], $this->requests, 'A refused --uid must not reach the engine.');
    }

    /**
     * An empty --indices is usually a shell variable that did not expand. Dropping the
     * restriction silently widens a deletion from one index to every index, so it is refused
     * even when another filter would carry the request on its own.
     *
     * @param \Closure(SearchManagerInterface, Engine): Command $factory
     */
    #[DataProvider('taskCommands')]
    public function testAnExplicitlyEmptyRestrictionNeverReachesTheEngine(\Closure $factory): void
    {
        $commandTester = new CommandTester($this->createCommand($factory, '{"results":[],"total":0,"limit":20,"from":0,"next":null}'));

        try {
            $commandTester->execute(['--indices' => '', '--status' => 'succeeded']);
            self::fail('Expected the command to refuse an empty --indices.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('--indices', $e->getMessage());
        }

        self::assertSame([], $this->requests, 'A refused --indices must not reach the engine.');
    }

    /**
     * @param \Closure(SearchManagerInterface, Engine): Command $factory
     */
    #[DataProvider('taskCommands')]
    public function testAUidListOfRealUidsIsPassedOn(\Closure $factory): void
    {
        $commandTester = new CommandTester($this->createCommand($factory, '{"results":[],"total":0,"limit":20,"from":0,"next":null,"taskUid":7,"indexUid":null,"status":"enqueued","type":"taskDeletion","enqueuedAt":"2026-12-18T10:00:00.000000Z"}'));

        $commandTester->execute(['--uid' => '0,12']);

        self::assertCount(1, $this->requests);
        self::assertStringContainsString('uids=0%2C12', $this->requests[0]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidOptionValues(): iterable
    {
        yield 'a uid that is not a number' => ['uid', 'abc'];
        yield 'a limit that is not a number' => ['limit', 'abc'];
        yield 'a limit that is negative' => ['limit', '-5'];

        // The nastier shape: a cast keeps the numeric prefix, so this one would succeed
        // plausibly - a different page, with nothing to say it was not the page asked for.
        yield 'a cursor with a numeric prefix' => ['from', '12garbage'];
    }

    #[DataProvider('invalidOptionValues')]
    public function testAnOptionValueThatIsNotANonNegativeIntegerNeverReachesTheEngine(string $option, string $value): void
    {
        $commandTester = new CommandTester($this->createCommand(static fn (SearchManagerInterface $m, Engine $e): Command => new MeilisearchTasksCommand($m, $e), '{"results":[],"total":0,"limit":20,"from":0,"next":null}'));

        try {
            $commandTester->execute(['--'.$option => $value]);
            self::fail(\sprintf('Expected the command to refuse --%s=%s.', $option, $value));
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('--'.$option, $e->getMessage());
            self::assertStringContainsString($value, $e->getMessage());
        }

        self::assertSame([], $this->requests, 'A refused option must not reach the engine.');
    }

    /**
     * Zero is a real page size and a real cursor, so the guard must not round it up with the
     * values it refuses.
     */
    public function testZeroIsAValidCursor(): void
    {
        $commandTester = new CommandTester($this->createCommand(static fn (SearchManagerInterface $m, Engine $e): Command => new MeilisearchTasksCommand($m, $e), '{"results":[],"total":0,"limit":20,"from":0,"next":null}'));

        $commandTester->execute(['--from' => '0']);

        self::assertCount(1, $this->requests);
        self::assertStringContainsString('from=0', $this->requests[0]);
    }

    /**
     * --limit=0 returns an empty page of a query that matches: the engine's own `total` counts
     * the matches whatever the page holds, so an empty page is not an empty result set.
     */
    public function testAnEmptyPageOfAMatchingQueryReportsTheTotalRatherThanNoMatches(): void
    {
        $commandTester = new CommandTester($this->createCommand(static fn (SearchManagerInterface $m, Engine $e): Command => new MeilisearchTasksCommand($m, $e), '{"results":[],"total":3,"limit":0,"from":0,"next":2}'));

        $commandTester->execute(['--limit' => '0']);

        $display = $commandTester->getDisplay();

        self::assertStringContainsString('Showing 0 of 3 task(s).', $display);
        self::assertStringNotContainsString('No tasks match.', $display);
    }

    public function testAQueryThatMatchesNothingStillSaysSo(): void
    {
        $commandTester = new CommandTester($this->createCommand(static fn (SearchManagerInterface $m, Engine $e): Command => new MeilisearchTasksCommand($m, $e), '{"results":[],"total":0,"limit":20,"from":0,"next":null}'));

        $commandTester->execute([]);

        self::assertStringContainsString('No tasks match.', $commandTester->getDisplay());
    }

    /**
     * @param \Closure(SearchManagerInterface, Engine): Command $factory
     */
    private function createCommand(\Closure $factory, string $responseBody): Command
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) use ($responseBody): MockResponse {
            $this->requests[] = $method.' '.$url;

            return new MockResponse($responseBody, ['response_headers' => ['content-type' => 'application/json']]);
        });

        $searchManager = $this->createStub(SearchManagerInterface::class);
        $searchManager->method('getConfiguration')->willReturn(new Collection([
            'prefix' => 'app_',
            'indices' => self::CONFIGURED_INDICES,
        ]));

        $client = new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient));

        return $factory($searchManager, new Engine($client));
    }
}
