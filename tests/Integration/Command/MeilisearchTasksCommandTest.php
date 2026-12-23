<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration\Command;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Post;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MeilisearchTasksCommandTest extends BaseKernelTestCase
{
    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->application = new Application(self::createKernel());
    }

    public function testTasksAreListedForTheIndexTheShortNameRefersTo(): void
    {
        $this->givenAnIndexedPost();

        // The short name, not the prefixed one - resolving it is what the bundle adds here.
        $display = $this->display('meilisearch:tasks', ['--indices' => 'posts']);

        self::assertStringContainsString($this->getPrefix().'posts', $display);
        self::assertStringContainsString('documentAdditionOrUpdate', $display);
    }

    public function testAnIndexNothingHasEverTouchedListsNothing(): void
    {
        $this->givenAnIndexedPost();

        // Not a configured index: the base class deletes each of those during set up, and a
        // deletion is itself a task, so every configured name has tasks whether it was used or not.
        $display = $this->display('meilisearch:tasks', ['--indices' => 'nothing_has_touched_this']);

        self::assertStringContainsString('No tasks match.', $display);
    }

    public function testTheStatusFilterExcludesTheTasksItDoesNotName(): void
    {
        $this->givenAFailedDeletionOfThePostsIndex();
        $this->givenAnIndexedPost();

        // The index carries both: the document write succeeded and the deletion above failed.
        // Asserting the filter KEEPS what it names would pass just as well with the filter
        // dropped, so this asserts what it leaves out.
        $display = $this->display('meilisearch:tasks', ['--indices' => 'posts', '--status' => 'failed']);

        self::assertStringContainsString('indexDeletion', $display);
        self::assertStringNotContainsString('documentAdditionOrUpdate', $display);
    }

    public function testTheTypeFilterExcludesTheTasksItDoesNotName(): void
    {
        $this->givenAnIndexedPost();

        $display = $this->display('meilisearch:tasks', ['--indices' => 'posts', '--type' => 'snapshotCreation']);

        self::assertStringContainsString('No tasks match.', $display);
    }

    public function testTheUidFilterExcludesTheTasksItDoesNotName(): void
    {
        $this->givenAnIndexedPost();

        $display = $this->display('meilisearch:tasks', ['--uid' => '999999999']);

        self::assertStringContainsString('No tasks match.', $display);
    }

    public function testTheListingSaysHowManyOfTheWholeQueueItShowed(): void
    {
        $this->givenAnIndexedPost();

        $display = $this->display('meilisearch:tasks', ['--indices' => 'posts', '--limit' => '1']);

        self::assertMatchesRegularExpression('/Showing 1 of [\d,]+ task\(s\)\./', $display);
    }

    public function testATruncatedListingSaysWhereTheNextPageStarts(): void
    {
        $this->givenAnIndexedPost();
        $this->givenAnIndexedPost();

        $display = $this->display('meilisearch:tasks', ['--indices' => 'posts', '--limit' => '1']);

        self::assertMatchesRegularExpression('/Continue with --from=\d+\./', $display);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function writingCommands(): iterable
    {
        yield 'cancel' => ['meilisearch:tasks:cancel'];
        yield 'delete' => ['meilisearch:tasks:delete'];
    }

    #[DataProvider('writingCommands')]
    public function testAnUnfilteredRequestIsRefusedBeforeItReachesTheEngine(string $command): void
    {
        $tester = new CommandTester($this->application->find($command));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Give at least one of --indices, --status, --type or --uid', $tester->getDisplay());
    }

    #[DataProvider('writingCommands')]
    public function testAFilteredRequestIsEnqueued(string $command): void
    {
        $this->givenAnIndexedPost();

        $display = $this->display($command, ['--indices' => 'posts', '--status' => 'succeeded']);

        self::assertMatchesRegularExpression('/Enqueued as task \d+\./', $display);
    }

    /**
     * Deleting an index that is already gone fails, which is the only failed task these tests
     * have to work with. Set up produces one on a fresh engine by deleting an index nothing has
     * created yet - but only there, so the test makes its own rather than inheriting whatever
     * ran before it.
     */
    private function givenAFailedDeletionOfThePostsIndex(): void
    {
        $index = $this->getPrefix().'posts';

        $this->client->deleteIndex($index);
        $this->waitForAllTasks();

        // Certainly absent now, so this one fails with index_not_found.
        $this->client->deleteIndex($index);
        $this->waitForAllTasks();
    }

    private function givenAnIndexedPost(): void
    {
        $this->entityManager->persist(new Post());
        $this->entityManager->flush();
        $this->waitForAllTasks();
    }

    /**
     * @param array<string, string> $input
     */
    private function display(string $command, array $input = []): string
    {
        $tester = new CommandTester($this->application->find($command));
        $tester->execute($input);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }
}
