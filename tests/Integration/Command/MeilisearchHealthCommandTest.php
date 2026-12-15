<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration\Command;

use Meilisearch\Bundle\Command\MeilisearchHealthCommand;
use Meilisearch\Bundle\Engine;
use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Client;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class MeilisearchHealthCommandTest extends BaseKernelTestCase
{
    protected Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->application = new Application(self::createKernel());
    }

    public function testReportsTheServerAsAvailable(): void
    {
        $commandTester = new CommandTester($this->application->find('meilisearch:health'));

        self::assertSame(0, $commandTester->execute([]));
        self::assertStringContainsString('is available', $commandTester->getDisplay());
    }

    public function testTheOutputCarriesTheUrlAndTheServerVersion(): void
    {
        $commandTester = new CommandTester($this->application->find('meilisearch:health'));
        $commandTester->execute([]);

        $display = $commandTester->getDisplay();

        self::assertStringContainsString($_ENV['MEILISEARCH_URL'], $display);
        self::assertMatchesRegularExpression('/\(v\d+\.\d+\.\d+/', $display);
    }

    /**
     * The exit code is the point: a deploy step gates on it.
     */
    public function testExitsNonZeroWhenTheServerCannotBeReached(): void
    {
        $url = 'http://127.0.0.1:1';
        $command = new MeilisearchHealthCommand(new Engine(new Client($url)), $url);
        $commandTester = new CommandTester($command);

        self::assertSame(1, $commandTester->execute([]));
        self::assertStringContainsString('is not available', $commandTester->getDisplay());
    }
}
