<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Movie;
use Meilisearch\Contracts\FacetSearchQuery;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class FacetSearchTest extends BaseKernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->persist(new Movie('Pride and Prejudice', 'romance'));
        $this->entityManager->persist(new Movie('Le Rouge et le Noir', 'romance'));
        $this->entityManager->persist(new Movie('Le Petit Prince', 'adventure'));
        $this->entityManager->persist(new Movie('Harry Potter and the Half-Blood Prince', 'fantasy'));
        $this->entityManager->flush();

        // The import is what makes `genre` filterable, which facet search needs.
        $application = new Application(self::createKernel());
        $commandTester = new CommandTester($application->find('meilisearch:import'));
        $commandTester->execute(['--indices' => 'movies']);

        $this->waitForAllTasks();
    }

    public function testTheValuesOfAFacetComeBackWithTheirCounts(): void
    {
        $result = $this->searchManager->facetSearch(Movie::class, (new FacetSearchQuery())->setFacetName('genre'));

        $hits = $result->getFacetHits();
        usort($hits, static fn (array $a, array $b): int => $a['value'] <=> $b['value']);

        self::assertSame([
            ['value' => 'adventure', 'count' => 1],
            ['value' => 'fantasy', 'count' => 1],
            ['value' => 'romance', 'count' => 2],
        ], $hits);
    }

    public function testAFacetQueryNarrowsTheValuesReturned(): void
    {
        $result = $this->searchManager->facetSearch(Movie::class, (new FacetSearchQuery())
            ->setFacetName('genre')
            ->setFacetQuery('rom'));

        self::assertSame([['value' => 'romance', 'count' => 2]], $result->getFacetHits());
    }

    public function testASearchQueryCountsOnlyTheDocumentsItMatches(): void
    {
        $result = $this->searchManager->facetSearch(Movie::class, (new FacetSearchQuery())
            ->setFacetName('genre')
            ->setQuery('prince'));

        $hits = $result->getFacetHits();
        usort($hits, static fn (array $a, array $b): int => $a['value'] <=> $b['value']);

        self::assertSame([
            ['value' => 'adventure', 'count' => 1],
            ['value' => 'fantasy', 'count' => 1],
        ], $hits);
    }
}
