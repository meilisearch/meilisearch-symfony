<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Command;

use Meilisearch\Bundle\Command\MeilisearchHealthCommand;
use Meilisearch\Bundle\Engine;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * `/health` is public, `/version` needs the `version` action. A key holding one and not the other
 * must not turn a reachable server into a failed health check.
 */
final class HealthCommandVersionLookupTest extends TestCase
{
    public function testAServerThatAnswersHealthIsAvailableEvenWhenTheVersionLookupIsRefused(): void
    {
        $tester = $this->tester(new MockResponse(
            '{"message":"The provided API key is invalid.","code":"invalid_api_key","type":"auth","link":"https://example.test"}',
            ['http_code' => 403, 'response_headers' => ['content-type' => 'application/json']],
        ));

        self::assertSame(0, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('is available', $display);
        self::assertStringNotContainsString('is not available', $display);
    }

    public function testTheVersionIsPrintedWhenTheLookupSucceeds(): void
    {
        $tester = $this->tester(self::jsonResponse('{"pkgVersion":"1.16.0"}'));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('(v1.16.0)', $tester->getDisplay());
    }

    /**
     * A reachable server that reports itself unhealthy is still a failed health check - the
     * request succeeds, so only the status distinguishes it.
     */
    public function testAServerReportingANonAvailableStatusFails(): void
    {
        $tester = $this->tester(self::jsonResponse('{"pkgVersion":"1.16.0"}'), '{"status":"unavailable"}');

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('reports status "unavailable"', $tester->getDisplay());
    }

    private static function jsonResponse(string $body): MockResponse
    {
        return new MockResponse($body, ['response_headers' => ['content-type' => 'application/json']]);
    }

    private function tester(MockResponse $versionResponse, string $healthBody = '{"status":"available"}'): CommandTester
    {
        $url = 'http://meilisearch.test';

        $http = new Psr18Client(new MockHttpClient(
            static fn (string $method, string $requested): MockResponse => str_contains($requested, '/version')
                ? $versionResponse
                : self::jsonResponse($healthBody),
            $url,
        ));

        return new CommandTester(new MeilisearchHealthCommand(new Engine(new Client($url, null, $http)), $url));
    }
}
