<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Services;

use Meilisearch\Bundle\DataProvider\DataProviderRegistryInterface;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Exception\NotSearchableException;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Meilisearch\Bundle\Tests\Entity\Comment;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * What `updateByFunction()` asks the engine for on an index no class scoping applies to, and what
 * it does with the engine's refusals, read off the wire.
 */
final class MeilisearchManagerUpdateByFunctionTest extends TestCase
{
    /**
     * @var list<non-empty-string>
     */
    private array $sentRequests = [];

    /**
     * @var list<array<mixed>>
     */
    private array $sentBodies = [];

    public function testTheFunctionAndItsOptionsReachTheIndexOfTheClass(): void
    {
        $this->manager()->updateByFunction(
            Post::class,
            'doc.viewCount = doc.viewCount + 1',
            ['filter' => 'title = "a"', 'context' => ['step' => 1]],
        );

        self::assertSame(['POST /indexes/app_posts/documents/edit'], $this->sentRequests);
        self::assertSame([
            'function' => 'doc.viewCount = doc.viewCount + 1',
            'filter' => 'title = "a"',
            'context' => ['step' => 1],
        ], $this->sentBodies[0]);
    }

    public function testAClassThatIsNotSearchableIsRefusedBeforeAnythingIsSent(): void
    {
        $manager = $this->manager();

        try {
            $manager->updateByFunction(Comment::class, 'doc.a = 1');
            self::fail('an unsearchable class was accepted');
        } catch (NotSearchableException) {
        }

        self::assertSame([], $this->sentRequests);
    }

    /**
     * The feature is experimental on the Meilisearch side and off by default, so the first thing
     * a caller meets is this refusal. It is raised rather than swallowed, with the engine's own
     * code and message intact - the bundle has nothing to add to it and nothing to half-do.
     */
    public function testTheEnginesRefusalOfADisabledExperimentalFeatureIsRaisedAsItIs(): void
    {
        $manager = $this->manager(new MockResponse(
            '{"message":"Using the documents edit route requires enabling the `edit documents by function` experimental feature. See https://github.com/orgs/meilisearch/discussions/762","code":"feature_not_enabled","type":"invalid_request","link":"https://docs.meilisearch.com/errors#feature_not_enabled"}',
            ['http_code' => 400, 'response_headers' => ['content-type' => 'application/json']],
        ));

        try {
            $manager->updateByFunction(Post::class, 'doc.a = 1');
            self::fail('a refused request was reported as a success');
        } catch (ApiException $e) {
            self::assertSame('feature_not_enabled', $e->errorCode);
            self::assertStringContainsString('experimental feature', $e->getMessage());
        }
    }

    private function manager(?MockResponse $response = null): MeilisearchManager
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $body = $options['body'] ?? '';
            $this->sentRequests[] = $method.' '.$path;
            $this->sentBodies[] = \is_string($body) && '' !== $body
                ? json_decode($body, true, 512, \JSON_THROW_ON_ERROR)
                : [];

            return $response ?? new MockResponse(json_encode([
                'taskUid' => 1,
                'indexUid' => 'app_posts',
                'status' => 'enqueued',
                'type' => 'documentEdition',
                'enqueuedAt' => '2026-01-01T00:00:00Z',
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        return new MeilisearchManager(
            $this->createStub(NormalizerInterface::class),
            new Engine(new Client('http://meilisearch.test', 'masterKey', new Psr18Client($httpClient))),
            $this->createStub(PropertyAccessorInterface::class),
            $this->createStub(DataProviderRegistryInterface::class),
            [
                'prefix' => 'app_',
                'batchSize' => 100,
                'nbResults' => 20,
                'indices' => [[
                    'name' => 'posts',
                    'prefixed_name' => 'app_posts',
                    'class' => Post::class,
                    'index_if' => null,
                    'enable_serializer_groups' => false,
                    'serializer_groups' => [],
                    'primary_key' => 'id',
                    'class_scoping_attribute' => null,
                ]],
            ],
        );
    }
}
