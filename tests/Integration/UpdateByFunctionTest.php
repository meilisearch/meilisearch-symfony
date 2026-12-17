<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Contracts\Task;
use Meilisearch\Exceptions\ApiException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Nothing here waits on a task through the client.
 *
 * Meilisearch reports a `documentEdition` task made without a context as `context: null`, and
 * meilisearch-php's `DocumentEditionDetails` types that field as a plain array - so building the
 * finished task raises a `TypeError`, from `Task::wait()` and from any `Client::getTasks()`
 * listing alike. That is a client defect, not a bundle one, and it is why these tests poll the
 * task route themselves instead of calling `wait()` or `waitForAllTasks()` after an edit.
 */
final class UpdateByFunctionTest extends BaseKernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Editing documents by function is experimental on the Meilisearch side and off by
        // default, so without this every test here meets `feature_not_enabled` instead.
        $this->enableExperimentalFeature('editDocumentsByFunction');

        // The filter attributes have to be in the index's filterableAttributes, so the index is
        // created with its configured settings first.
        $application = new Application(self::createKernel());
        (new CommandTester($application->find('meilisearch:create')))->execute(['--indices' => 'posts']);
        $this->waitForAllTasks();
    }

    public function testEditsOnlyTheDocumentsMatchingTheFilter(): void
    {
        $edited = $this->createPost('a title that changes');
        $kept = $this->createPost('a title that stays');

        $this->searchManager->index([$edited, $kept]);
        $this->waitForAllTasks();

        $task = $this->searchManager->updateByFunction(
            Post::class,
            'doc.title = context.replacement',
            ['filter' => 'title = "a title that changes"', 'context' => ['replacement' => 'edited in place']],
        );

        self::assertSame('succeeded', $this->awaitTask($task)['status']);

        $titles = array_column($this->searchManager->rawSearch(Post::class, '')['hits'], 'title', 'id');

        self::assertSame('edited in place', $titles[$edited->getId()]);
        self::assertSame('a title that stays', $titles[$kept->getId()]);
    }

    /**
     * The reason the class filter is ADDED rather than left out on a shared index: with no
     * filter the function reaches every document of the index.
     */
    public function testLeavingTheFilterOutEditsEveryDocumentOfTheClass(): void
    {
        $this->searchManager->index([$this->createPost('one'), $this->createPost('two')]);
        $this->waitForAllTasks();

        $this->awaitTask($this->searchManager->updateByFunction(Post::class, 'doc.title = "all of them"'));

        self::assertSame(
            ['all of them', 'all of them'],
            array_column($this->searchManager->rawSearch(Post::class, '')['hits'], 'title'),
        );
    }

    /**
     * The caveat the method exists under, made visible: the function edits the DOCUMENT, so the
     * row it was built from never changes and the next reindex of that entity puts the old value
     * back. It is for values the database does not own.
     */
    public function testTheEditIsOnTheDocumentAndTheNextReindexOverwritesIt(): void
    {
        $post = $this->createPost('the original title');
        $this->searchManager->index($post);
        $this->waitForAllTasks();

        $this->awaitTask($this->searchManager->updateByFunction(Post::class, 'doc.title = "edited in place"'));

        self::assertSame('the original title', $post->getTitle());
        self::assertSame('edited in place', $this->firstIndexedTitle());

        $this->searchManager->index($post);
        $this->waitForAllTasks();

        self::assertSame('the original title', $this->firstIndexedTitle());
    }

    /**
     * A filter the engine refuses arrives as a failed task, the way `removeBy()` reports one.
     */
    public function testAFilterOnANonFilterableAttributeComesBackAsAFailedTask(): void
    {
        $this->searchManager->index($this->createPost('a title'));
        $this->waitForAllTasks();

        $task = $this->searchManager
            ->updateByFunction(Post::class, 'doc.title = "x"', ['filter' => 'content = "anything"']);

        $finished = $this->awaitTask($task);

        self::assertSame('failed', $finished['status']);
        self::assertStringContainsString('not filterable', (string) ($finished['error']['message'] ?? ''));
    }

    /**
     * The other half of the same pair: a function the engine cannot parse is refused before a
     * task exists, so it arrives as an exception rather than as a failed task.
     */
    public function testAFunctionTheEngineCannotParseIsRefusedOutright(): void
    {
        $this->expectException(ApiException::class);

        $this->searchManager->updateByFunction(Post::class, 'doc.title = (((');
    }

    private function firstIndexedTitle(): string
    {
        return $this->searchManager->rawSearch(Post::class, '')['hits'][0]['title'];
    }

    /**
     * Poll the task route until the task is over, reading the payload rather than building a
     * `Task` from it - see this class's docblock for why.
     *
     * @return array<mixed>
     */
    private function awaitTask(Task $task): array
    {
        $http = (new \ReflectionObject($this->client))->getProperty('http')->getValue($this->client);

        for ($i = 0; $i < 100; ++$i) {
            /** @var array{status: string} $payload */
            $payload = $http->get('/tasks/'.$task->getTaskUid());

            if (!\in_array($payload['status'], ['enqueued', 'processing'], true)) {
                return $payload;
            }

            usleep(50_000);
        }

        self::fail('the task did not finish');
    }

    private function createPost(string $title): Post
    {
        $post = new Post();
        $post->setTitle($title);

        $this->entityManager->persist($post);
        $this->entityManager->flush();

        return $post;
    }
}
