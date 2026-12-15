<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Contracts\TaskStatus;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class RemoveByTest extends BaseKernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The filter attributes have to be in the index's filterableAttributes, so the index is
        // created with its configured settings first.
        $application = new Application(self::createKernel());
        (new CommandTester($application->find('meilisearch:create')))->execute(['--indices' => 'posts']);
        $this->waitForAllTasks();
    }

    public function testRemovesOnlyTheDocumentsMatchingTheFilter(): void
    {
        $kept = $this->createPost('a title that stays');
        $removed = $this->createPost('a title that goes');

        $this->searchManager->index([$kept, $removed]);
        $this->waitForAllTasks();

        $task = $this->searchManager->removeBy(Post::class, 'title = "a title that goes"')->wait();

        self::assertSame(TaskStatus::Succeeded, $task->getStatus());

        $ids = array_column($this->searchManager->rawSearch(Post::class, '')['hits'], 'id');

        self::assertContains($kept->getId(), $ids);
        self::assertNotContains($removed->getId(), $ids);
    }

    /**
     * The entity does not have to exist any more: deleting by filter is the point of this method.
     *
     * The row goes through DQL rather than `EntityManager::remove()`, because `preRemove` calls
     * `remove()` on the search manager and would delete the document itself - leaving an
     * assertion that passes with `removeBy()` doing nothing at all.
     */
    public function testRemovesDocumentsWhoseEntitiesAreAlreadyGone(): void
    {
        $post = $this->createPost('an orphan document');
        $this->searchManager->index($post);
        $this->waitForAllTasks();

        $id = $post->getId();
        $this->entityManager->createQuery('DELETE FROM Meilisearch\\Bundle\\Tests\\Entity\\Post p WHERE p.id = :id')
            ->setParameter('id', $id)
            ->execute();
        $this->entityManager->clear();

        // The state this test needs: no row, and the document still indexed.
        self::assertNull($this->entityManager->getRepository(Post::class)->find($id));
        self::assertCount(1, $this->searchManager->rawSearch(Post::class, 'orphan')['hits']);

        $this->searchManager->removeBy(Post::class, 'title = "an orphan document"')->wait();

        self::assertSame([], $this->searchManager->rawSearch(Post::class, 'orphan')['hits']);
    }

    public function testAcceptsAnArrayFilter(): void
    {
        $post = $this->createPost('an array filtered title');
        $this->searchManager->index($post);
        $this->waitForAllTasks();

        $this->searchManager->removeBy(Post::class, [['title = "an array filtered title"']])->wait();

        self::assertSame([], $this->searchManager->rawSearch(Post::class, 'array filtered')['hits']);
    }

    /**
     * The engine rejects a filter on an attribute that is not filterable, and the refusal arrives
     * as a failed task rather than as an exception, the way `clear()` and `delete()` report one.
     */
    public function testAFilterOnANonFilterableAttributeComesBackAsAFailedTask(): void
    {
        $this->searchManager->index($this->createPost('a title'));
        $this->waitForAllTasks();

        $task = $this->searchManager->removeBy(Post::class, 'content = "anything"')->wait();

        self::assertSame(TaskStatus::Failed, $task->getStatus());
        self::assertStringContainsString('not filterable', (string) $task->getError()?->message);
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
