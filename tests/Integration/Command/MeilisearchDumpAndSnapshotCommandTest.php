<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration\Command;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class MeilisearchDumpAndSnapshotCommandTest extends BaseKernelTestCase
{
    protected Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->application = new Application(self::createKernel());
    }

    public function testCreatesADumpAndReportsItsUid(): void
    {
        $commandTester = new CommandTester($this->application->find('meilisearch:dump:create'));

        self::assertSame(0, $commandTester->execute([]));
        self::assertMatchesRegularExpression('/\[OK\] Dump \S+ created/', $commandTester->getDisplay());
    }

    /**
     * A snapshot task carries no details object, so the output names no uid.
     */
    public function testCreatesASnapshot(): void
    {
        $commandTester = new CommandTester($this->application->find('meilisearch:snapshot:create'));

        self::assertSame(0, $commandTester->execute([]));
        self::assertStringContainsString('[OK] Snapshot created', $commandTester->getDisplay());
    }

    public function testTheDumpCommandTakesTheResponseTimeoutOption(): void
    {
        $command = $this->application->find('meilisearch:dump:create');

        self::assertTrue($command->getDefinition()->hasOption('response-timeout'));
        self::assertSame('t', $command->getDefinition()->getOption('response-timeout')->getShortcut());
    }

    public function testNeitherCommandTakesIndices(): void
    {
        foreach (['meilisearch:dump:create', 'meilisearch:snapshot:create'] as $name) {
            self::assertFalse(
                $this->application->find($name)->getDefinition()->hasOption('indices'),
                $name.' is instance-wide, so it must not offer --indices'
            );
        }
    }
}
