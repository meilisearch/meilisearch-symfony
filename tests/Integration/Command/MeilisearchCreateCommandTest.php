<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration\Command;

use Meilisearch\Bundle\Collection;
use Meilisearch\Bundle\Tests\BaseKernelTestCase;
use Meilisearch\Bundle\Tests\Entity\ContentAggregator;
use Meilisearch\Bundle\Tests\Entity\DynamicSettings;
use Meilisearch\Bundle\Tests\Entity\Post;
use Meilisearch\Contracts\TaskType;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class MeilisearchCreateCommandTest extends BaseKernelTestCase
{
    protected Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->application = new Application(self::createKernel());
    }

    public function testExecuteIndexCreation(): void
    {
        $createCommand = $this->application->find('meilisearch:create');
        $createCommandTester = new CommandTester($createCommand);
        $createCommandTester->execute([]);

        $task = $this->client->getTasks()[0];

        if (\is_array($task)) {
            $this->assertSame('indexCreation', $task['type']);
        } else {
            $this->assertSame(TaskType::IndexCreation, $task->getType());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testWithoutIndices(bool $updateSettings): void
    {
        $createCommand = $this->application->find('meilisearch:create');
        $createCommandTester = new CommandTester($createCommand);
        $createCommandTester->execute($updateSettings ? [] : ['--no-update-settings' => true]);

        $createOutput = $createCommandTester->getDisplay();

        if ($updateSettings) {
            $this->assertSame(<<<'EOD'
Creating index sf_phpunit__posts for Meilisearch\Bundle\Tests\Entity\Post
Setting "stopWords" updated of "sf_phpunit__posts".
Setting "filterableAttributes" updated of "sf_phpunit__posts".
Setting "searchCutoffMs" updated of "sf_phpunit__posts".
Setting "typoTolerance" updated of "sf_phpunit__posts".
Creating index sf_phpunit__comments for Meilisearch\Bundle\Tests\Entity\Comment
Creating index sf_phpunit__tags for Meilisearch\Bundle\Tests\Entity\Tag
Creating index sf_phpunit__tags for Meilisearch\Bundle\Tests\Entity\Link
Creating index sf_phpunit__discriminator_map for Meilisearch\Bundle\Tests\Entity\ContentItem
Creating index sf_phpunit__pages for Meilisearch\Bundle\Tests\Entity\Page
Creating index sf_phpunit__self_normalizable for Meilisearch\Bundle\Tests\Entity\SelfNormalizable
Creating index sf_phpunit__dummy_custom_groups for Meilisearch\Bundle\Tests\Entity\DummyCustomGroups
Creating index sf_phpunit__dynamic_settings for Meilisearch\Bundle\Tests\Entity\DynamicSettings
Setting "filterableAttributes" updated of "sf_phpunit__dynamic_settings".
Setting "searchableAttributes" updated of "sf_phpunit__dynamic_settings".
Setting "stopWords" updated of "sf_phpunit__dynamic_settings".
Setting "synonyms" updated of "sf_phpunit__dynamic_settings".
Creating index sf_phpunit__actor for Meilisearch\Bundle\Tests\Entity\Actor
Creating index sf_phpunit__cars for Meilisearch\Bundle\Tests\Entity\Car
Creating index sf_phpunit__movies for Meilisearch\Bundle\Tests\Entity\Movie
Setting "filterableAttributes" updated of "sf_phpunit__movies".
Creating index sf_phpunit__aggregated for Meilisearch\Bundle\Tests\Entity\Post
Creating index sf_phpunit__aggregated for Meilisearch\Bundle\Tests\Entity\Tag
Done!

EOD, $createOutput);
        } else {
            $this->assertSame(<<<'EOD'
Creating index sf_phpunit__posts for Meilisearch\Bundle\Tests\Entity\Post
Creating index sf_phpunit__comments for Meilisearch\Bundle\Tests\Entity\Comment
Creating index sf_phpunit__tags for Meilisearch\Bundle\Tests\Entity\Tag
Creating index sf_phpunit__tags for Meilisearch\Bundle\Tests\Entity\Link
Creating index sf_phpunit__discriminator_map for Meilisearch\Bundle\Tests\Entity\ContentItem
Creating index sf_phpunit__pages for Meilisearch\Bundle\Tests\Entity\Page
Creating index sf_phpunit__self_normalizable for Meilisearch\Bundle\Tests\Entity\SelfNormalizable
Creating index sf_phpunit__dummy_custom_groups for Meilisearch\Bundle\Tests\Entity\DummyCustomGroups
Creating index sf_phpunit__dynamic_settings for Meilisearch\Bundle\Tests\Entity\DynamicSettings
Creating index sf_phpunit__actor for Meilisearch\Bundle\Tests\Entity\Actor
Creating index sf_phpunit__cars for Meilisearch\Bundle\Tests\Entity\Car
Creating index sf_phpunit__movies for Meilisearch\Bundle\Tests\Entity\Movie
Creating index sf_phpunit__aggregated for Meilisearch\Bundle\Tests\Entity\Post
Creating index sf_phpunit__aggregated for Meilisearch\Bundle\Tests\Entity\Tag
Done!

EOD, $createOutput);
        }
    }

    public function testWithIndices(): void
    {
        $createCommand = $this->application->find('meilisearch:create');
        $createCommandTester = new CommandTester($createCommand);
        $createCommandTester->execute([
            '--indices' => 'posts',
        ]);

        $createOutput = $createCommandTester->getDisplay();

        $this->assertSame(<<<'EOD'
Creating index sf_phpunit__posts for Meilisearch\Bundle\Tests\Entity\Post
Setting "stopWords" updated of "sf_phpunit__posts".
Setting "filterableAttributes" updated of "sf_phpunit__posts".
Setting "searchCutoffMs" updated of "sf_phpunit__posts".
Setting "typoTolerance" updated of "sf_phpunit__posts".
Done!

EOD, $createOutput);
    }

    public function testWithDynamicSettings(): void
    {
        for ($i = 0; $i <= 5; ++$i) {
            $this->entityManager->persist(new DynamicSettings($i, "Dynamic $i"));
        }

        $this->entityManager->flush();

        $importCommand = $this->application->find('meilisearch:create');
        $importCommandTester = new CommandTester($importCommand);
        $importCommandTester->execute(['--indices' => 'dynamic_settings']);

        $importOutput = $importCommandTester->getDisplay();

        $this->assertSame(<<<'EOD'
Creating index sf_phpunit__dynamic_settings for Meilisearch\Bundle\Tests\Entity\DynamicSettings
Setting "filterableAttributes" updated of "sf_phpunit__dynamic_settings".
Setting "searchableAttributes" updated of "sf_phpunit__dynamic_settings".
Setting "stopWords" updated of "sf_phpunit__dynamic_settings".
Setting "synonyms" updated of "sf_phpunit__dynamic_settings".
Done!

EOD, $importOutput);

        $settings = $this->get('meilisearch.client')->index('sf_phpunit__dynamic_settings')->getSettings();

        $getSetting = static fn ($value) => $value instanceof \IteratorAggregate ? iterator_to_array($value) : $value;

        $filterableAttributes = $getSetting($settings['filterableAttributes']);
        sort($filterableAttributes);
        $expected = ['publishedAt', 'title'];
        sort($expected);
        self::assertSame($expected, $filterableAttributes);
        self::assertSame(['title'], $getSetting($settings['searchableAttributes']));
        self::assertSame(['a', 'n', 'the'], $getSetting($settings['stopWords']));
        self::assertSame(['fantastic' => ['great'], 'great' => ['fantastic']], $getSetting($settings['synonyms']));
    }

    /**
     * The primary key is otherwise set by the first batch of documents, so an index that has been
     * created and not yet imported into is the only place this shows. `aggregated` is covered
     * because its entries are rebuilt per aggregated class before the index is created.
     */
    #[TestWith(['posts', Post::class])]
    #[TestWith(['aggregated', ContentAggregator::class])]
    public function testACreatedIndexCarriesItsConfiguredPrimaryKeyWhileStillEmpty(string $name, string $className): void
    {
        $createCommand = $this->application->find('meilisearch:create');
        (new CommandTester($createCommand))->execute(['--indices' => $name]);

        self::assertSame(0, $this->searchManager->count($className), 'nothing has been imported, so the key below was set when the index was created');

        $configured = (new Collection($this->searchManager->getConfiguration()->get('indices')))
            ->firstWhere('name', $name)['primary_key'];

        self::assertSame($configured, $this->client->getRawIndex($this->getPrefix().$name)['primaryKey']);
    }

    public function testAlias(): void
    {
        $command = $this->application->find('meilisearch:create');

        self::assertSame(['meili:create'], $command->getAliases());
    }
}
