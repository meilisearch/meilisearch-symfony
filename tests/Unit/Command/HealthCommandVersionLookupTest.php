<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Command;

use Meilisearch\Bundle\Command\MeilisearchHealthCommand;
use Meilisearch\Bundle\Engine;
use Meilisearch\Client;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `/health` is public, `/version` needs the `version` action. A key holding one and not the other
 * must not turn a reachable server into a failed health check.
 */
final class HealthCommandVersionLookupTest extends TestCase
{
    public function testAServerThatAnswersHealthIsAvailableEvenWhenTheVersionLookupIsRefused(): void
    {
        $tester = $this->tester(new Response(403, ['Content-Type' => 'application/json'], '{"message":"The provided API key is invalid.","code":"invalid_api_key","type":"auth","link":"https://example.test"}'));

        self::assertSame(0, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('is available', $display);
        self::assertStringNotContainsString('is not available', $display);
    }

    public function testTheVersionIsPrintedWhenTheLookupSucceeds(): void
    {
        $tester = $this->tester(new Response(200, ['Content-Type' => 'application/json'], '{"pkgVersion":"1.16.0"}'));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('(v1.16.0)', $tester->getDisplay());
    }

    /**
     * A reachable server that reports itself unhealthy is still a failed health check - the
     * request succeeds, so only the status distinguishes it.
     */
    public function testAServerReportingANonAvailableStatusFails(): void
    {
        $tester = $this->tester(
            new Response(200, ['Content-Type' => 'application/json'], '{"pkgVersion":"1.16.0"}'),
            '{"status":"unavailable"}'
        );

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('reports status "unavailable"', $tester->getDisplay());
    }

    private function tester(ResponseInterface $versionResponse, string $healthBody = '{"status":"available"}'): CommandTester
    {
        $http = $this->createMock(ClientInterface::class);
        $http->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request) use ($versionResponse, $healthBody): ResponseInterface {
                if (str_contains($request->getUri()->getPath(), '/version')) {
                    return $versionResponse;
                }

                return new Response(200, ['Content-Type' => 'application/json'], $healthBody);
            }
        );

        $url = 'http://meilisearch.test';

        return new CommandTester(new MeilisearchHealthCommand(new Engine(new Client($url, null, $http)), $url));
    }
}
