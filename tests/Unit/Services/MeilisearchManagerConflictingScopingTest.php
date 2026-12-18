<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Meilisearch\Bundle\DataProvider\DataProviderInterface;
use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\DependencyInjection\MeilisearchExtension;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Exception\LogicException;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\ObjectId\DummyObjectId;
use Meilisearch\Bundle\Tests\Entity\Page;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * What two configurations of one physical index do when they disagree on class scoping, read off
 * the wire through the extension that resolves it (`meilisearch/meilisearch-symfony#510`).
 *
 * `class_scoping` is resolved per configuration entry, so neither entry wins and neither is
 * discarded: each class is scoped exactly as its own entry asked. The two agreeing arms are the
 * controls - without them, the asymmetry below reads as something sharing an index causes.
 */
final class MeilisearchManagerConflictingScopingTest extends TestCase
{
    private const ARTICLE_FILTER = '_meilisearch_class = "Meilisearch\\\\Bundle\\\\Tests\\\\Entity\\\\Article"';
    private const PAGE_FILTER = '_meilisearch_class = "Meilisearch\\\\Bundle\\\\Tests\\\\Entity\\\\Page"';

    /**
     * @var list<non-empty-string>
     */
    private array $sentRequests = [];

    /**
     * @var list<array<mixed>>
     */
    private array $sentBodies = [];

    public function testEachConfigurationSearchesTheSharedIndexThroughItsOwnScoping(): void
    {
        $manager = $this->manager(scopeArticle: true, scopePage: false);

        $manager->search(Article::class, 'anything');
        $manager->search(Page::class, 'anything');

        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[0]['filter'] ?? null);

        // The cost of opting out of a shared index, stated: nothing narrows this search, so it
        // answers with the sibling's documents as well.
        self::assertArrayNotHasKey('filter', $this->sentBodies[1]);
    }

    public function testTheConfigurationThatOptedOutWritesItsDocumentsWithoutTheAttribute(): void
    {
        $manager = $this->manager(scopeArticle: true, scopePage: false);

        $manager->index(new Article());
        $manager->index(new Page(new DummyObjectId(1)));

        self::assertSame(
            [Article::class, 'Meilisearch\Bundle\Tests\Entity\ContentItem'],
            $this->sentBodies[0][0]['_meilisearch_class'] ?? null,
        );
        self::assertArrayNotHasKey('_meilisearch_class', $this->sentBodies[1][0]);
    }

    /**
     * Control: sharing an index is not what produces the asymmetry above. When both
     * configurations ask for scoping, both searches are narrowed to their own class.
     */
    public function testTwoScopedConfigurationsEachSearchOnlyTheirOwnClass(): void
    {
        $manager = $this->manager(scopeArticle: true, scopePage: true);

        $manager->search(Article::class, 'anything');
        $manager->search(Page::class, 'anything');

        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[0]['filter'] ?? null);
        self::assertSame(self::PAGE_FILTER, $this->sentBodies[1]['filter'] ?? null);
    }

    /**
     * The other control: when neither asks for scoping, neither search is narrowed. Only the
     * disagreement makes one of the two configurations differ from the other.
     */
    public function testTwoUnscopedConfigurationsNarrowNeitherSearch(): void
    {
        $manager = $this->manager(scopeArticle: false, scopePage: false);

        $manager->search(Article::class, 'anything');
        $manager->search(Page::class, 'anything');

        self::assertArrayNotHasKey('filter', $this->sentBodies[0]);
        self::assertArrayNotHasKey('filter', $this->sentBodies[1]);
    }

    /**
     * The guard, and the asymmetry it closes: `Article` is stopped from touching its sibling's
     * documents, so `Page` must not be free to destroy `Article`'s.
     */
    public function testTheConfigurationThatOptedOutCannotClearAnIndexItsSiblingScopes(): void
    {
        $manager = $this->manager(scopeArticle: true, scopePage: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot clear "'.Page::class.'": its index is shared with "'.Article::class.'"');

        $manager->clear(Page::class);
    }

    public function testTheConfigurationThatOptedOutCannotDeleteAnIndexItsSiblingScopes(): void
    {
        $manager = $this->manager(scopeArticle: true, scopePage: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot delete the index of "'.Page::class.'"');

        $manager->delete(Page::class);
    }

    /**
     * The same hole as `removeBy()`, and wider: `updateByFunction()` with no filter edits every
     * document of the index, so an unscoped configuration would rewrite its scoped sibling's
     * documents without naming them.
     */
    public function testTheConfigurationThatOptedOutCannotEditByFunctionOnAnIndexItsSiblingScopes(): void
    {
        $manager = $this->manager(scopeArticle: true, scopePage: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot edit documents by function for "'.Page::class.'"');

        $manager->updateByFunction(Page::class, 'doc.title = "rewritten"');
    }

    /**
     * Control: the scoped side is not refused, and its edit carries its own class filter, so it
     * never reaches the sibling it is protected from.
     */
    public function testTheScopedConfigurationEditsOnlyItsOwnDocuments(): void
    {
        $manager = $this->manager(scopeArticle: true, scopePage: false);

        $manager->updateByFunction(Article::class, 'doc.title = "rewritten"');

        self::assertSame(['POST /indexes/app_content/documents/edit'], $this->sentRequests);
        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[0]['filter'] ?? null);
    }

    public function testTheConfigurationThatOptedOutCannotRemoveByFilterFromAnIndexItsSiblingScopes(): void
    {
        $manager = $this->manager(scopeArticle: true, scopePage: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot remove documents by filter for "'.Page::class.'"');

        $manager->removeBy(Page::class, 'title = "a"');
    }

    /**
     * The scoped side is unchanged: it can already name its own documents, so it never reached
     * its sibling's.
     */
    public function testTheScopedConfigurationStillRemovesOnlyItsOwnDocuments(): void
    {
        $manager = $this->manager(scopeArticle: true, scopePage: false);

        $manager->clear(Article::class);

        self::assertSame(['POST /indexes/app_content/documents/delete'], $this->sentRequests);
        self::assertSame(self::ARTICLE_FILTER, $this->sentBodies[0]['filter'] ?? null);
    }

    /**
     * The boundary, deliberately not moved: on an index no configuration scopes, nobody was
     * promised isolation, so clearing and dropping it whole stays what it has always been. The
     * guard keys on a scoped SIBLING, which is why this arm reaches the engine untouched.
     */
    public function testTwoUnscopedConfigurationsStillEmptyAndDropTheSharedIndexWhole(): void
    {
        $manager = $this->manager(scopeArticle: false, scopePage: false);

        $manager->clear(Page::class);
        $manager->delete(Page::class);
        $manager->removeBy(Page::class, 'title = "a"');

        self::assertSame([
            'DELETE /indexes/app_content/documents',
            'DELETE /indexes/app_content',
            'POST /indexes/app_content/documents/delete',
        ], $this->sentRequests);
        self::assertSame(['filter' => 'title = "a"'], $this->sentBodies[2]);
    }

    private function manager(bool $scopeArticle, bool $scopePage): MeilisearchManager
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['DoctrineBundle' => DoctrineBundle::class]);
        $container->setParameter('kernel.environment', 'test');

        (new MeilisearchExtension())->load([[
            'url' => 'http://meilisearch.test',
            'api_key' => 'masterKey',
            'prefix' => 'app_',
            'class_scoping' => ['enabled' => true],
            'indices' => [
                ['name' => 'content', 'class' => Article::class, 'class_scoping' => $scopeArticle],
                ['name' => 'content', 'class' => Page::class, 'class_scoping' => $scopePage],
            ],
        ]], $container);

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $body = $options['body'] ?? '';
            $this->sentRequests[] = $method.' '.$path;
            $this->sentBodies[] = \is_string($body) && '' !== $body
                ? json_decode($body, true, 512, \JSON_THROW_ON_ERROR)
                : [];

            $payload = str_ends_with($path, '/search')
                ? ['indexUid' => 'app_content', 'hits' => [], 'query' => '', 'processingTimeMs' => 1, 'limit' => 20, 'offset' => 0, 'estimatedTotalHits' => 0]
                : ['taskUid' => 1, 'indexUid' => 'app_content', 'status' => 'enqueued', 'type' => 'documentAdditionOrUpdate', 'enqueuedAt' => '2026-01-01T00:00:00Z'];

            return new MockResponse(json_encode($payload, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $provider = $this->createStub(DataProviderInterface::class);
        $provider->method('getIdentifierValues')->willReturn(['id' => 1]);
        $provider->method('normalizeIdentifiers')->willReturn(1);

        $registry = $this->createStub(DataProviderRegistryInterface::class);
        $registry->method('getDataProvider')->willReturn($provider);

        $normalizer = $this->createStub(NormalizerInterface::class);
        $normalizer->method('normalize')->willReturn(['title' => 'A document']);

        return new MeilisearchManager(
            $normalizer,
            new Engine(new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient))),
            $this->createStub(PropertyAccessorInterface::class),
            $registry,
            $container->getDefinition('meilisearch.manager')->getArgument(4),
        );
    }
}
