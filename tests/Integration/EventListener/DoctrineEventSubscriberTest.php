<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration\EventListener;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\ObjectId\DummyObjectId;
use Meilisearch\Bundle\Tests\Entity\Page;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Bundle\Tests\Entity\Tag;

final class DoctrineEventSubscriberTest extends BaseKernelTestCase
{
    public function testPostPersist(): void
    {
        $post = new Post('Test Post');

        $this->entityManager->persist($post);
        $this->entityManager->flush();

        $this->waitForAllTasks();

        $result = $this->searchManager->search(Post::class, $post->getTitle());

        $this->assertCount(1, $result);
        $this->assertSame($post->getId(), $result[0]->getId());
    }

    public function testPostPersistWithObjectId(): void
    {
        $page = new Page(new DummyObjectId(1));

        $this->entityManager->persist($page);
        $this->entityManager->flush();

        $this->waitForAllTasks();

        $result = $this->searchManager->search(Page::class, $page->getTitle());

        $this->assertCount(1, $result);
        $this->assertEquals(new DummyObjectId(1), $result[0]->getId());
    }

    /**
     * An entity that was indexed and is then updated so that `index_if` no longer holds must leave
     * the index. Skipping the write keeps the stale document searchable until a full reimport.
     */
    public function testPostUpdateRemovesAnEntityThatNoLongerPassesIndexIf(): void
    {
        $tag = new Tag(1);

        $this->entityManager->persist($tag);
        $this->entityManager->flush();
        $this->waitForAllTasks();

        self::assertCount(1, $this->searchManager->search(Tag::class, 'correct'), 'the tag must be indexed before the update, or this test proves nothing');

        $tag->setPublic(false);

        $this->entityManager->flush();
        $this->waitForAllTasks();

        self::assertCount(0, $this->searchManager->search(Tag::class, 'correct'));
    }

    public function testPostUpdate(): void
    {
        $post = new Post();

        $this->entityManager->persist($post);
        $this->entityManager->flush();

        $this->waitForAllTasks();

        $post->setTitle('Better post');

        $this->entityManager->flush();

        $this->waitForAllTasks();

        $result = $this->searchManager->search(Post::class, 'better');

        $this->assertCount(1, $result);
        $this->assertSame($post->getId(), $result[0]->getId());
        $this->assertSame('Better post', $result[0]->getTitle());
    }

    public function testPostUpdateWithObjectId(): void
    {
        $page = new Page(new DummyObjectId(1));

        $this->entityManager->persist($page);
        $this->entityManager->flush();

        $this->waitForAllTasks();

        $page->setTitle('Better page');

        $this->entityManager->flush();

        $this->waitForAllTasks();

        $result = $this->searchManager->search(Page::class, 'better');

        $this->assertCount(1, $result);
        $this->assertEquals(new DummyObjectId(1), $result[0]->getId());
        $this->assertSame('Better page', $result[0]->getTitle());
    }

    public function testPreRemove(): void
    {
        $post = new Post('Test Post');

        $this->entityManager->persist($post);
        $this->entityManager->flush();

        $this->waitForAllTasks();

        $result = $this->searchManager->search(Post::class, $post->getTitle());

        $this->assertCount(1, $result);
        $this->assertSame($post->getId(), $result[0]->getId());

        $this->entityManager->remove($post);
        $this->entityManager->flush();

        $this->waitForAllTasks();

        $result = $this->searchManager->search(Post::class, $post->getTitle());

        $this->assertCount(0, $result);
    }

    public function testPreRemoveWithObjectId(): void
    {
        $page = new Page(new DummyObjectId(1));

        $this->entityManager->persist($page);
        $this->entityManager->flush();

        $this->waitForAllTasks();

        $result = $this->searchManager->search(Page::class, $page->getTitle());

        $this->assertCount(1, $result);
        $this->assertEquals($page->getId(), $result[0]->getId());

        $this->entityManager->remove($page);
        $this->entityManager->flush();

        $this->waitForAllTasks();

        $result = $this->searchManager->search(Page::class, $page->getTitle());

        $this->assertCount(0, $result);
    }
}
