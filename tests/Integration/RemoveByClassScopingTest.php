<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\ClassScopingKernel;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\Podcast;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The scoped half of RemoveByTest: a filter must not reach the documents of a sibling class
 * sharing the index.
 */
final class RemoveByClassScopingTest extends BaseKernelTestCase
{
    protected static function getKernelClass(): string
    {
        return ClassScopingKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The filter needs the attributes to be filterable, which only applying the settings does.
        (new CommandTester((new Application(self::createKernel()))->find('meilisearch:create')))->execute([]);
        $this->waitForAllTasks();
    }

    /**
     * SAME TITLE ON BOTH, so only the class filter can tell them apart: without it the podcast goes
     * too, and the test would pass for the wrong reason if the titles differed.
     */
    public function testAFilterDoesNotReachASiblingClassSharingTheIndex(): void
    {
        $this->entityManager->persist(new Article('A shared title'));
        $this->entityManager->persist(new Podcast('A shared title'));
        $this->entityManager->flush();

        $this->searchManager->index($this->entityManager->getRepository(Article::class)->findAll());
        $this->searchManager->index($this->entityManager->getRepository(Podcast::class)->findAll());
        $this->waitForAllTasks();

        $this->searchManager->removeBy(Article::class, 'title = "A shared title"')->wait();

        self::assertSame([], $this->searchManager->rawSearch(Article::class, 'shared title')['hits']);
        self::assertCount(1, $this->searchManager->rawSearch(Podcast::class, 'shared title')['hits']);
    }

    /**
     * A top-level array is an AND. Two contradictory terms must therefore match NOTHING - if the
     * class filter were composed by nesting the caller's array inside a new one, that array would
     * become an OR GROUP and both documents would be deleted.
     */
    public function testAnArrayFilterKeepsItsAndSemanticsWhenTheClassFilterIsAdded(): void
    {
        $this->entityManager->persist(new Article('alpha'));
        $this->entityManager->persist(new Article('beta'));
        $this->entityManager->flush();

        $this->searchManager->index($this->entityManager->getRepository(Article::class)->findAll());
        $this->waitForAllTasks();

        $this->searchManager->removeBy(Article::class, ['title = "alpha"', 'title = "beta"'])->wait();

        self::assertCount(2, $this->searchManager->rawSearch(Article::class, '')['hits']);
    }
}
