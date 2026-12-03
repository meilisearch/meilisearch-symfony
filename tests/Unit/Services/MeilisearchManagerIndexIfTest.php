<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\DataProvider\DataProviderInterface;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Meilisearch\Bundle\Tests\Entity\Tag;
use Meilisearch\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The removal is covered end to end, against a running Meilisearch, by
 * {@see \Meilisearch\Bundle\Tests\Integration\EventListener\DoctrineEventSubscriberTest::testPostUpdateRemovesAnEntityThatNoLongerPassesIndexIf}.
 * What is pinned here is which requests the manager makes and in which shape it reports them:
 * an index nobody asked to delete from has no observable symptom until its documents are gone.
 *
 * Requests are observed at the PSR-18 client rather than at the Meilisearch one, because the
 * SDK's own return types differ across the versions this bundle supports - `deleteDocuments()`
 * answers with an array on 1.x and with a `Task` on 2.x - so no single mocked return value is
 * valid on both.
 */
final class MeilisearchManagerIndexIfTest extends TestCase
{
    /**
     * @var list<non-empty-string>
     */
    private array $sentRequests = [];

    /**
     * A first persist has nothing in the index yet, so deleting its document would be the
     * wasted request #410 removed. The single-argument call is that case and must keep
     * skipping the entity rather than removing it.
     */
    public function testAnEntityThatDoesNotQualifyIsSkippedWhenRemovalIsNotRequested(): void
    {
        $responses = $this->createManager()->index($this->privateTag());

        self::assertSame([], $responses);
        self::assertSame([], $this->sentRequests);
    }

    /**
     * An update of an entity that stopped qualifying must delete its document.
     */
    public function testAnEntityThatDoesNotQualifyIsRemovedWhenRemovalIsRequested(): void
    {
        $this->createManager()->index($this->privateTag(), true);

        self::assertSame(['POST /indexes/app_tags/documents/delete-batch'], $this->sentRequests);
    }

    /**
     * An entity can belong to several indices and each carries its own `index_if`, so failing
     * one says nothing about the others. Resolving the entity's indices again at removal time
     * deletes it from all of them, which drops a live document from an index that accepted it.
     */
    public function testAnEntityIsRemovedOnlyFromTheIndexThatRejectedIt(): void
    {
        $this->createManagerWithAnIndexThatAccepts()->index($this->privateTag(), true);

        self::assertSame([
            'POST /indexes/app_tags/documents',
            'POST /indexes/app_public_tags/documents/delete-batch',
        ], $this->sentRequests);
    }

    /**
     * `index()` answers with a list of single-index maps. The engine reports a removal the
     * other way round - every task of an index under that index's name - so a removal merged
     * in unconverted replaces the list with a map keyed by index uid.
     */
    public function testARemovalIsReportedInTheShapeIndexAnswersIn(): void
    {
        $responses = $this->createManager()->index($this->privateTag(), true);

        self::assertSame([0], array_keys($responses));
        self::assertSame(['app_tags'], array_keys($responses[0]));
        // Reading the uid off the entry is the half array_keys() cannot see: under the engine's
        // own shape the entry is a LIST of tasks, and this call would not reach a task at all.
        self::assertSame(1, $responses[0]['app_tags']->getTaskUid());
    }

    /**
     * A mixed call reports the indexing and the removal in the same shape, in that order.
     */
    public function testAnIndexingAndARemovalAreReportedInOneList(): void
    {
        $responses = $this->createManagerWithAnIndexThatAccepts()->index($this->privateTag(), true);

        self::assertSame([0, 1], array_keys($responses));
        self::assertSame(['app_tags'], array_keys($responses[0]));
        self::assertSame(['app_public_tags'], array_keys($responses[1]));
        self::assertSame(1, $responses[0]['app_tags']->getTaskUid());
        self::assertSame(2, $responses[1]['app_public_tags']->getTaskUid());
    }

    private function privateTag(): Tag
    {
        $tag = new Tag(1);
        $tag->setPublic(false);

        return $tag;
    }

    /**
     * One index, which this tag fails.
     */
    private function createManager(): MeilisearchManager
    {
        return $this->createManagerFor([self::indexConfig('tags', 'isPublic')]);
    }

    /**
     * Two indices for the same class: one that takes every tag, and one that takes public ones.
     */
    private function createManagerWithAnIndexThatAccepts(): MeilisearchManager
    {
        return $this->createManagerFor([
            self::indexConfig('tags', null),
            self::indexConfig('public_tags', 'isPublic'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function indexConfig(string $name, ?string $indexIf): array
    {
        return [
            'name' => $name,
            'prefixed_name' => 'app_'.$name,
            'class' => Tag::class,
            'enable_serializer_groups' => false,
            'serializer_groups' => [],
            'primary_key' => 'id',
            'index_if' => $indexIf,
        ];
    }

    /**
     * @param list<array<string, mixed>> $indices
     */
    private function createManagerFor(array $indices): MeilisearchManager
    {
        $dataProvider = $this->createStub(DataProviderInterface::class);
        $dataProvider->method('getIdentifierValues')->willReturn(['id' => 1]);
        $dataProvider->method('normalizeIdentifiers')->willReturn(1);

        $registry = $this->createStub(DataProviderRegistryInterface::class);
        $registry->method('getDataProvider')->willReturn($dataProvider);

        return new MeilisearchManager(
            $this->createStub(NormalizerInterface::class),
            $this->createEngine(),
            PropertyAccess::createPropertyAccessor(),
            $registry,
            [
                'prefix' => 'app_',
                'batchSize' => 100,
                'nbResults' => 20,
                'indices' => $indices,
            ],
        );
    }

    private function createEngine(): Engine
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')->willReturnCallback(function (RequestInterface $request): Response {
            $this->sentRequests[] = $request->getMethod().' '.$request->getUri()->getPath();

            return new Response(202, ['Content-Type' => 'application/json'], json_encode([
                'taskUid' => \count($this->sentRequests),
                'indexUid' => 'app_tags',
                'status' => 'enqueued',
                'type' => 'documentDeletion',
                'enqueuedAt' => '2026-01-01T00:00:00Z',
            ], \JSON_THROW_ON_ERROR));
        });

        $factory = new Psr17Factory();

        return new Engine(new Client('http://meilisearch.test', 'masterKey', $httpClient, $factory, [], $factory));
    }
}
