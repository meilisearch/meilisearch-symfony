<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Movie;
use Meilisearch\Contracts\SimilarDocumentsQuery;
use Meilisearch\Exceptions\ApiException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class SearchSimilarTest extends BaseKernelTestCase
{
    private Movie $origin;
    private Movie $near;
    private Movie $far;

    protected function setUp(): void
    {
        parent::setUp();

        $this->origin = new Movie('Pride and Prejudice', 'romance');
        $this->near = new Movie('Le Rouge et le Noir', 'romance');
        $this->far = new Movie('Le Petit Prince', 'adventure');

        foreach ([$this->origin, $this->near, $this->far] as $movie) {
            $this->entityManager->persist($movie);
        }

        $this->entityManager->flush();

        // Settings first, which is what makes `genre` filterable for the filter arm below.
        $application = new Application(self::createKernel());
        (new CommandTester($application->find('meilisearch:create')))->execute(['--indices' => 'movies']);
        $this->waitForAllTasks();

        $index = $this->client->index($this->getPrefix().'movies');

        // The flush above already indexed the three movies, and Meilisearch REFUSES a
        // userProvided embedder while a document in the index has no vector for it - the
        // settings task comes back failed, and the embedder is simply not there. So the index is
        // emptied first, then the embedder configured, then the documents written back with
        // their vectors.
        $index->deleteAllDocuments();
        $this->waitForAllTasks();

        // userProvided is the one embedder kind that needs no external service, so the ranking
        // below is arithmetic rather than a model's opinion: `near` sits beside `origin`, `far`
        // is orthogonal to both.
        $index->updateEmbedders(['manual' => ['source' => 'userProvided', 'dimensions' => 3]]);
        $this->waitForAllTasks();

        // Written through the client because `_vectors` is not something the bundle's normalizer
        // produces for the shared Movie fixture; what is under test here is searchSimilar().
        $index->addDocuments([
            self::document($this->origin, [1.0, 0.0, 0.0]),
            self::document($this->near, [0.9, 0.1, 0.0]),
            self::document($this->far, [0.0, 1.0, 0.0]),
        ]);
        $this->waitForAllTasks();
    }

    /**
     * The point of the method: hits come back as entities, ranked by the engine, with none of
     * the identifier-collecting and batch-loading a raw-client call leaves to the caller.
     */
    public function testTheNeighboursComeBackAsEntitiesInTheEnginesOrder(): void
    {
        $results = $this->searchManager->searchSimilar(
            Movie::class,
            new SimilarDocumentsQuery($this->origin->getId(), 'manual'),
        );

        self::assertContainsOnlyInstancesOf(Movie::class, $results->getHits());
        self::assertSame(
            [$this->near->getId(), $this->far->getId()],
            array_map(static fn (Movie $movie): ?int => $movie->getId(), $results->getHits()),
        );
        self::assertSame(2, $results->getEstimatedTotalHits());
    }

    /**
     * A similar-documents response names the document it started from rather than a query
     * string. SearchResults has no field for it, so it stays reachable through the raw response.
     */
    public function testTheDocumentTheSearchStartedFromStaysInTheRawResponse(): void
    {
        $results = $this->searchManager->searchSimilar(
            Movie::class,
            new SimilarDocumentsQuery($this->origin->getId(), 'manual'),
        );

        self::assertSame('', $results->getQuery());
        self::assertSame((string) $this->origin->getId(), (string) $results->getRaw()['id']);
    }

    public function testAFilterTheCallerPassesNarrowsTheNeighbours(): void
    {
        $results = $this->searchManager->searchSimilar(
            Movie::class,
            (new SimilarDocumentsQuery($this->origin->getId(), 'manual'))->setFilter(['genre = adventure']),
        );

        self::assertSame(
            [$this->far->getId()],
            array_map(static fn (Movie $movie): ?int => $movie->getId(), $results->getHits()),
        );
    }

    public function testLimitAndOffsetAreTheEnginesOwn(): void
    {
        $results = $this->searchManager->searchSimilar(
            Movie::class,
            (new SimilarDocumentsQuery($this->origin->getId(), 'manual'))->setLimit(1)->setOffset(1),
        );

        self::assertSame(1, $results->getLimit());
        self::assertSame(1, $results->getOffset());
        self::assertSame(
            [$this->far->getId()],
            array_map(static fn (Movie $movie): ?int => $movie->getId(), $results->getHits()),
        );
    }

    /**
     * @param list<float> $vector
     *
     * @return array<string, mixed>
     */
    private static function document(Movie $movie, array $vector): array
    {
        // objectID is the index's primary key - the movies index configures none, so the bundle's
        // default is what hydrate() reads each hit back by.
        return [
            'objectID' => $movie->getId(),
            'title' => $movie->getTitle(),
            'genre' => $movie->getGenre(),
            '_vectors' => ['manual' => $vector],
        ];
    }

    /**
     * The one prerequisite the method has, surfaced as the engine states it rather than
     * reshaped: an embedder that is not configured on the index is the engine's answer to give.
     */
    public function testAnEmbedderTheIndexDoesNotHaveIsRaisedAsTheEngineRefusesIt(): void
    {
        $this->expectException(ApiException::class);

        $this->searchManager->searchSimilar(
            Movie::class,
            new SimilarDocumentsQuery($this->origin->getId(), 'no-such-embedder'),
        );
    }
}
