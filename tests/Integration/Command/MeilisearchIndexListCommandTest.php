<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration\Command;

use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Exceptions\ApiException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The base class cleans up the indexes the configuration names, so an index created here to
 * stand for an unclaimed one outlives the test unless it is deleted by name.
 */
final class MeilisearchIndexListCommandTest extends BaseKernelTestCase
{
    private Application $application;

    /**
     * @var list<string>
     */
    private array $createdOnTheServer = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->application = new Application(self::createKernel());
    }

    protected function tearDown(): void
    {
        foreach ($this->createdOnTheServer as $uid) {
            try {
                $this->client->deleteIndex($uid);
            } catch (ApiException) {
                // Already gone - the assertion, not the cleanup, is what this test reports on.
            }
        }

        $this->createdOnTheServer = [];

        parent::tearDown();
    }

    public function testAConfiguredIndexIsMarkedConfigured(): void
    {
        $this->createConfiguredIndexes();

        $this->assertRow($this->listIndexes(), $this->getPrefix().'posts', '0', 'yes');
    }

    public function testAnIndexNoConfigurationDeclaresIsMarkedAsSuch(): void
    {
        $this->createConfiguredIndexes();
        $this->createOnTheServer('an_index_nothing_declares');

        $this->assertRow($this->listIndexes(), 'an_index_nothing_declares', '0', 'NO - no configuration declares this index');
    }

    public function testASwapLeftoverIsNamedAsOneRatherThanAsAStrayIndex(): void
    {
        $this->createConfiguredIndexes();
        $this->createOnTheServer('_tmp_'.$this->getPrefix().'posts');

        $this->assertRow($this->listIndexes(), '_tmp_'.$this->getPrefix().'posts', '0', 'NO - leftover from an interrupted --swap-indices');
    }

    public function testATempIndexWhoseTargetNothingDeclaresIsNotCalledALeftover(): void
    {
        $this->createConfiguredIndexes();
        $this->createOnTheServer('_tmp_an_index_nothing_declares');

        $this->assertRow($this->listIndexes(), '_tmp_an_index_nothing_declares', '0', 'NO - no configuration declares this index');
    }

    public function testTheWarningCountsExactlyTheIndexesTheTableMarkedUnclaimed(): void
    {
        $this->createConfiguredIndexes();
        $this->createOnTheServer('an_index_nothing_declares');
        $this->createOnTheServer('another_index_nothing_declares');

        $display = $this->listIndexes();
        $marked = substr_count($display, 'NO - ');

        self::assertGreaterThanOrEqual(2, $marked);
        self::assertSame(1, preg_match('/(\\d+) index(es)? on the server (is|are) not declared/', $display, $matches));
        self::assertSame($marked, (int) $matches[1]);
        // More than one, so the sentence has to agree with itself.
        self::assertSame('es', $matches[2]);
        self::assertSame('are', $matches[3]);
    }

    public function testTheDocumentCountIsListed(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->entityManager->persist(new Post());
        }

        $this->entityManager->flush();
        $this->waitForAllTasks();

        $this->assertRow($this->listIndexes(), $this->getPrefix().'posts', '3', 'yes');
    }

    private function assertRow(string $display, string $uid, string $documents, string $configured): void
    {
        self::assertMatchesRegularExpression(
            '/^\\s+'.preg_quote($uid, '/').'\\s+'.preg_quote($documents, '/').'\\s+'.preg_quote($configured, '/').'\\s*$/m',
            $display,
        );
    }

    private function listIndexes(): string
    {
        $tester = new CommandTester($this->application->find('meilisearch:index:list'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    private function createConfiguredIndexes(): void
    {
        (new CommandTester($this->application->find('meilisearch:create')))->execute([]);
        $this->waitForAllTasks();
    }

    private function createOnTheServer(string $uid): void
    {
        $this->createdOnTheServer[] = $uid;
        $this->client->createIndex($uid);
        $this->waitForAllTasks();
    }
}
