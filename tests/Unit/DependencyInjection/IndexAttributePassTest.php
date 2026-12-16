<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Meilisearch\Bundle\DependencyInjection\Compiler\IndexAttributePass;
use Meilisearch\Bundle\Tests\Entity\Attribute\Book;
use Meilisearch\Bundle\Tests\Entity\Attribute\Journal;
use Meilisearch\Bundle\Tests\Entity\Attribute\Leaflet;
use Meilisearch\Bundle\Tests\Entity\Attribute\Magazine;
use Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\DuplicateIndex\Ledger;
use Meilisearch\Bundle\Tests\Unit\DependencyInjection\Fixtures\Repeated\Catalogue;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\DirectoryResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Both routes the pass collects through: the resource tags a container offers them on, and the
 * configured paths, which are what a container without them has.
 */
final class IndexAttributePassTest extends TestCase
{
    public function testAClassFoundThroughTheConfiguredPathsBecomesAnIndex(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/../../Entity/Attribute']]);

        self::assertSame(['book', 'journals', 'periodicals'], array_column($config['indices'], 'name'));
        self::assertSame([Book::class, Journal::class, Magazine::class], array_column($config['indices'], 'class'), 'sorted, so a filesystem order cannot decide which declaration wins');
    }

    public function testTheNameDefaultsToTheShortClassNameAndTheAttributeOverridesIt(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/../../Entity/Attribute']]);
        $byClass = array_combine(array_column($config['indices'], 'class'), $config['indices']);

        self::assertSame('book', $byClass[Book::class]['name'], 'defaulted from the short class name');
        self::assertSame('periodicals', $byClass[Magazine::class]['name'], 'the attribute names it');
        self::assertSame('uuid', $byClass[Magazine::class]['primary_key']);
        self::assertSame('isPublished', $byClass[Magazine::class]['index_if']);
        self::assertSame(['stopWords' => ['the']], $byClass[Book::class]['settings']);
    }

    public function testAClassWithoutTheAttributeIsNotAnIndex(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/../../Entity/Attribute']]);

        self::assertNotContains(Leaflet::class, array_column($config['indices'], 'class'));
    }

    public function testThePrefixReachesTheEntryTheAttributeDeclares(): void
    {
        $config = $this->process($this->container(), [
            'prefix' => 'app_',
            'attribute_paths' => [__DIR__.'/../../Entity/Attribute'],
        ]);

        self::assertSame(['app_book', 'app_journals', 'app_periodicals'], array_column($config['indices'], 'prefixed_name'));
    }

    public function testTheAttributeReplacesTheSettingsOfTheYamlEntryForTheSameIndex(): void
    {
        $config = $this->process($this->container(), [
            'attribute_paths' => [__DIR__.'/../../Entity/Attribute'],
            'indices' => [[
                'name' => 'book',
                'class' => Book::class,
                'primary_key' => 'objectID',
                'index_if' => 'isPublic',
                'settings' => ['stopWords' => ['a'], 'searchableAttributes' => ['title']],
            ]],
        ]);

        $book = $config['indices'][0];

        self::assertSame(Book::class, $book['class'], 'the YAML entry is overridden, not duplicated');
        self::assertCount(3, $config['indices'], 'and the other attribute classes are appended beside it');
        self::assertSame(['stopWords' => ['the']], $book['settings'], 'settings are replaced WHOLE, not merged per key');
        self::assertSame('isPublic', $book['index_if'], 'a value the attribute does not carry is left alone');
    }

    public function testAClassTaggedAsAResourceBecomesAnIndexWithoutAnyPathConfigured(): void
    {
        $container = $this->container();

        // @phpstan-ignore function.alreadyNarrowedType (the guard the pass itself uses; where the API exists it is always true)
        if (!method_exists($container, 'findTaggedResourceIds')) {
            self::markTestSkipped('This symfony/dependency-injection has no resource tags.');
        }

        $definition = new Definition(Book::class);
        $definition->addResourceTag(IndexAttributePass::TAG);
        $container->setDefinition(Book::class, $definition);

        $config = $this->process($container, []);

        self::assertSame(['book'], array_column($config['indices'], 'name'));
        self::assertSame(['stopWords' => ['the']], $config['indices'][0]['settings']);
    }

    /**
     * Without this a class added to a scanned directory would not reach the index list until
     * something else happened to rebuild the container.
     */
    public function testAScannedDirectoryIsTrackedSoANewClassRebuildsTheContainer(): void
    {
        $container = $this->container();
        $container->setParameter('kernel.debug', true);

        $this->process($container, ['attribute_paths' => [__DIR__.'/../../Entity/Attribute']]);

        $tracked = array_filter(
            $container->getResources(),
            // `__toString()` is a hash, not the path - `getResource()` is what names the directory.
            static fn (object $resource): bool => $resource instanceof DirectoryResource
                && realpath($resource->getResource()) === realpath(__DIR__.'/../../Entity/Attribute'),
        );

        self::assertCount(1, $tracked, 'the scanned directory is a container resource');
    }

    public function testAClassNamedInAnAttributeAboveTheDeclarationIsNotMistakenForIt(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/../../Entity/Attribute']]);

        self::assertContains(Journal::class, array_column($config['indices'], 'class'), '`Post::class` in an attribute emits its own T_CLASS token');
        self::assertNotContains('Meilisearch\Bundle\Attribute\Index', array_column($config['indices'], 'class'));
    }

    public function testSerializerGroupsTheAttributeOmitsLeaveTheYamlEntryAlone(): void
    {
        $config = $this->process($this->container(), [
            'attribute_paths' => [__DIR__.'/../../Entity/Attribute'],
            'indices' => [[
                'name' => 'book',
                'class' => Book::class,
                'serializer_groups' => ['public'],
                'enable_serializer_groups' => true,
                'settings' => [],
            ]],
        ]);

        $book = $config['indices'][0];

        self::assertSame(['public'], $book['serializer_groups'], 'a settings-only attribute must not reset them');
        self::assertTrue($book['enable_serializer_groups']);
    }

    public function testNamingSerializerGroupsIsWhatTurnsThemOn(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/../../Entity/Attribute']]);
        $byClass = array_combine(array_column($config['indices'], 'class'), $config['indices']);

        self::assertSame(['searchable'], $byClass[Book::class]['serializer_groups'], 'the default, since Book names none');
        self::assertFalse($byClass[Book::class]['enable_serializer_groups']);
    }

    public function testANullSettingIsDroppedTheWayTheConfigTreeDropsIt(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/../../Entity/Attribute']]);
        $byClass = array_combine(array_column($config['indices'], 'class'), $config['indices']);

        self::assertSame(['stopWords' => ['the']], $byClass[Book::class]['settings'], 'no null survives to reach update*(null)');
    }

    public function testNothingIsTouchedWhenNoClassDeclaresAnIndex(): void
    {
        $config = $this->process($this->container(), [
            'indices' => [['name' => 'posts', 'class' => 'App\Post', 'settings' => []]],
        ]);

        self::assertSame(['posts'], array_column($config['indices'], 'name'));
    }

    public function testAnExcludedEntityDefinitionDoesNotBringTheContainerDown(): void
    {
        $container = $this->container();

        // @phpstan-ignore function.alreadyNarrowedType (the guard the pass itself uses; where the API exists it is always true)
        if (!method_exists($container, 'findTaggedResourceIds')) {
            self::markTestSkipped('This symfony/dependency-injection has no resource tags.');
        }

        // What an excluded entity really looks like: an abstract definition of a concrete class.
        $definition = new Definition(Book::class);
        $definition->setAbstract(true);
        $definition->addTag('container.excluded');
        $definition->addTag(IndexAttributePass::TAG);
        $container->setDefinition('excluded.book', $definition);

        $config = $this->process($container, []);

        self::assertSame([Book::class], array_column($config['indices'], 'class'));
    }

    public function testAnAttributeNamingNoIndexJoinsTheEntryTheClassAlreadyHas(): void
    {
        $config = $this->process($this->container(), [
            'attribute_paths' => [__DIR__.'/../../Entity/Attribute'],
            'indices' => [[
                'name' => 'books',
                'class' => Book::class,
                'settings' => [],
                'type' => 'orm',
                'data_provider' => null,
                'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                'serializer_groups' => ['public'],
                'enable_serializer_groups' => true,
            ]],
        ]);

        $forBook = array_values(array_filter($config['indices'], static fn (array $i): bool => Book::class === $i['class']));

        self::assertCount(1, $forBook, 'naming no index must not add a second one beside it');
        self::assertSame('books', $forBook[0]['name']);
        self::assertSame(['stopWords' => ['the']], $forBook[0]['settings']);
    }

    public function testAnAttributeNamingItsIndexFindsThatEntryRatherThanAddingASecond(): void
    {
        $config = $this->process($this->container(), [
            'attribute_paths' => [__DIR__.'/../../Entity/Attribute'],
            'indices' => [[
                // Journal declares #[Index(name: 'journals')], and the short name is 'journal'.
                'name' => 'journals',
                'class' => Journal::class,
                'settings' => [],
                'type' => 'orm',
                'data_provider' => null,
                'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
            ]],
        ]);

        $forJournal = array_values(array_filter($config['indices'], static fn (array $i): bool => Journal::class === $i['class']));

        self::assertCount(1, $forJournal, 'an explicit name must match the entry that carries it');
        self::assertSame(['stopWords' => ['a']], $forJournal[0]['settings']);
    }

    public function testAClassConfiguredAsTwoIndicesNeedsTheAttributeToSayWhichOne(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is configured as more than one index');

        $this->process($this->container(), [
            'attribute_paths' => [__DIR__.'/../../Entity/Attribute'],
            'indices' => [
                ['name' => 'books', 'class' => Book::class, 'settings' => []],
                ['name' => 'tomes', 'class' => Book::class, 'settings' => []],
            ],
        ]);
    }

    public function testAMisspeltSettingIsABuildErrorRatherThanAFailureAtIndexCreation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not valid');

        $this->process($this->container(), ['attribute_paths' => [__DIR__.'/Fixtures/BadSetting']]);
    }

    public function testTheServiceEscapeInAnAttributeBecomesTheReferenceTheYamlOneDoes(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/Fixtures/ServiceSetting']]);
        $settings = $config['indices'][0]['settings'];

        self::assertInstanceOf(Reference::class, $settings['filterableAttributes']['_service']);
        self::assertSame('app.provider', (string) $settings['filterableAttributes']['_service']);
        self::assertSame(['the'], $settings['stopWords'], 'a literal setting beside the escape is left as it is');
    }

    /**
     * `disableOnAttributes` is declared with `allowService: false`, so resolving the escape before
     * validating would turn a configuration the tree rejects into a container reference.
     */
    public function testASettingTheEscapeIsNotAllowedOnIsStillABuildError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not valid');

        $this->process($this->container(), ['attribute_paths' => [__DIR__.'/Fixtures/ServiceSettingRefused']]);
    }

    /**
     * The entry's own settings came through `load()`, which resolved them already: they hold
     * Reference objects, and a second pass would read one as the string naming a service.
     */
    public function testAReferenceTheExtensionResolvedIsNotResolvedASecondTime(): void
    {
        $reference = new Reference('app.provider');

        $config = $this->process($this->container(), [
            'attribute_paths' => [__DIR__.'/../../Entity/Attribute'],
            'indices' => [[
                // Magazine names this index and carries no settings of its own.
                'name' => 'periodicals',
                'class' => Magazine::class,
                'settings' => ['filterableAttributes' => ['_service' => $reference]],
                'type' => 'orm',
                'data_provider' => null,
                'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
            ]],
        ]);

        self::assertSame($reference, $config['indices'][0]['settings']['filterableAttributes']['_service']);
    }

    public function testAnOrmIndexWithoutDoctrineSaysSo(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('because `doctrine/doctrine-bundle` bundle is not installed');

        $this->process($container, ['attribute_paths' => [__DIR__.'/../../Entity/Attribute']]);
    }

    public function testEveryClassAScannedFileDeclaresIsCollected(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/Fixtures/MultipleClasses']]);

        self::assertSame(['product'], array_column($config['indices'], 'name'), 'the attributed class is the second one the file declares');
    }

    public function testAClassThatCannotBeLoadedIsReportedRatherThanSkippedInSilence(): void
    {
        $container = $this->container();

        $this->process($container, ['attribute_paths' => [__DIR__.'/Fixtures/Unloadable']]);

        self::assertStringContainsString('Fixtures\\Unloadable\\Orphan', implode("\n", $container->getCompiler()->getLog()));
    }

    /**
     * **A SECOND INCLUDE OF THE SAME FILE IS A FATAL ERROR, AND NO `catch` REACHES IT.**.
     *
     * Loading a file's first name declares it and then dies on the second one's absent parent, so
     * the first name is declared while `class_exists()` threw. Autoloading the second name then
     * includes the SAME file again and PHP exits on `Cannot redeclare class ...` - which is a fatal,
     * not a `Throwable`, so the loop's own `catch` never sees it and the build dies with it.
     *
     * **IT NEEDS A CLASSMAP, WHICH IS WHY THIS RUNS A SUBPROCESS.** Under PSR-4 only `Sibling`
     * resolves to that file, so the second include never happens and the suite's own autoloader
     * cannot reproduce it. And a fatal cannot be asserted in-process: it would take the test runner
     * with it. The exit status is the assertion.
     */
    public function testAFileIsNotIncludedASecondTimeAfterOneOfItsNamesFailedToLoad(): void
    {
        $script = \sprintf(
            <<<'PHP'
                <?php

                use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
                use Meilisearch\Bundle\DependencyInjection\Compiler\IndexAttributePass;
                use Symfony\Component\DependencyInjection\ContainerBuilder;
                use Symfony\Component\DependencyInjection\Definition;

                $loader = require %s;

                // THE PRECONDITION: a classmap resolves BOTH names to the one file, which is what
                // Composer's own classmap does for a file declaring more than one class.
                $loader->addClassMap([%s => %s]);

                $config = [
                    'prefix' => '',
                    'indices' => [],
                    'class_scoping' => ['enabled' => false, 'attribute' => '_meilisearch_class'],
                    'attribute_paths' => [%s],
                ];

                $container = new ContainerBuilder();
                $container->setParameter('kernel.bundles', ['DoctrineBundle' => DoctrineBundle::class]);
                $container->setDefinition('doctrine', new Definition(\stdClass::class));
                $container->setDefinition('meilisearch.manager', new Definition(\stdClass::class, [null, null, null, null, $config]));
                $container->setDefinition('meilisearch.service', new Definition(\stdClass::class, [null, null, $config]));

                (new IndexAttributePass())->process($container);

                echo 'RETURNED ', json_encode(array_column($container->getDefinition('meilisearch.manager')->getArgument(4)['indices'], 'name')), "\n";
                echo implode("\n", $container->getCompiler()->getLog()), "\n";
                PHP,
            var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true),
            var_export(__NAMESPACE__.'\\Fixtures\\ClassMapped\\Orphan', true),
            var_export(__DIR__.'/Fixtures/ClassMapped/Sibling.php', true),
            var_export(__DIR__.'/Fixtures/ClassMapped', true),
        );

        $file = tempnam(sys_get_temp_dir(), 'ms505').'.php';
        file_put_contents($file, $script);

        try {
            exec(escapeshellarg(\PHP_BINARY).' '.escapeshellarg($file).' 2>&1', $output, $status);
        } finally {
            unlink($file);
        }

        $printed = implode("\n", $output);

        self::assertSame(0, $status, 'the pass took the process down; a second include of a partly loaded file is a fatal error: '.$printed);
        self::assertStringContainsString('RETURNED []', $printed, 'the unloadable class declares no index');
        self::assertStringContainsString('ClassMapped/Sibling.php', $printed, 'and the file it stopped on is still reported rather than skipped in silence');
        self::assertStringContainsString('Fixtures\\ClassMapped\\AbsentBase', $printed, 'naming what was missing, which is the sibling\'s parent and not the name being autoloaded');
    }

    public function testAPathThatIsNotADirectoryIsReported(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a directory');

        $this->process($this->container(), ['attribute_paths' => [__DIR__.'/does-not-exist']]);
    }

    public function testClassScopingOnlyTouchesConfigurationsDeclaringFilterableAttributes(): void
    {
        $container = $this->container();

        // @phpstan-ignore function.alreadyNarrowedType (the guard the pass itself uses; where the API exists it is always true)
        if (!method_exists($container, 'findTaggedResourceIds')) {
            self::markTestSkipped('This symfony/dependency-injection has no resource tags.');
        }

        $definition = new Definition(Magazine::class);
        $definition->addResourceTag(IndexAttributePass::TAG);
        $container->setDefinition(Magazine::class, $definition);

        $config = $this->process($container, [
            'class_scoping' => ['enabled' => true, 'attribute' => '_meilisearch_class'],
            'indices' => [[
                'name' => 'periodicals',
                'prefixed_name' => 'periodicals',
                'class' => 'App\Publication',
                'class_scoping_attribute' => null,
                'settings' => ['filterableAttributes' => ['title']],
            ]],
        ]);

        $byClass = array_combine(array_column($config['indices'], 'class'), $config['indices']);

        self::assertSame(['title', '_meilisearch_class'], $byClass['App\Publication']['settings']['filterableAttributes']);
        self::assertSame([], $byClass[Magazine::class]['settings']);
        self::assertSame('_meilisearch_class', $byClass[Magazine::class]['class_scoping_attribute']);
    }

    public function testEveryIndexAClassDeclaresBecomesItsOwnEntry(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/Fixtures/Repeated']]);

        self::assertSame(['catalogues', 'archive'], array_column($config['indices'], 'name'), 'in the order the attributes are written');
        self::assertSame([Catalogue::class, Catalogue::class], array_column($config['indices'], 'class'));
        self::assertSame(['stopWords' => ['the']], $config['indices'][0]['settings']);
        self::assertSame(['filterableAttributes' => ['year']], $config['indices'][1]['settings'], 'each declaration keeps its own settings');
        self::assertSame('objectID', $config['indices'][0]['primary_key']);
        self::assertSame('uuid', $config['indices'][1]['primary_key']);
    }

    public function testEachDeclaredIndexGetsItsOwnDataProvider(): void
    {
        $container = $this->container();

        $this->process($container, ['attribute_paths' => [__DIR__.'/Fixtures/Repeated']]);

        $indices = [];

        foreach ($container->findTaggedServiceIds('meilisearch.data_provider') as $tags) {
            foreach ($tags as $tag) {
                $indices[] = $tag['index'];
            }
        }

        sort($indices);

        self::assertSame(['archive', 'catalogues'], $indices, 'an index with no provider indexes nothing');
    }

    /**
     * The trap in collecting every declaration: the entry the first one adds is in the list the
     * second one is matched against, so a declaration naming no index joins it and the two
     * collapse into one.
     */
    public function testADeclarationNamingNoIndexDoesNotJoinTheOneBesideItJustAdded(): void
    {
        $config = $this->process($this->container(), ['attribute_paths' => [__DIR__.'/Fixtures/RepeatedDefault']]);

        self::assertSame(['bulletins', 'bulletin'], array_column($config['indices'], 'name'));
        self::assertSame(['stopWords' => ['the']], $config['indices'][0]['settings']);
        self::assertSame(['filterableAttributes' => ['year']], $config['indices'][1]['settings']);
    }

    /**
     * `#[Index]` and `#[Index(name: 'ledger')]` on `Ledger`: the name the first one defaults to is
     * the one the second one spells out, and `settings` is replaced whole, so taking either
     * declaration over the other loses a whole settings array.
     */
    public function testAClassDeclaringOneIndexTwiceIsRejectedRatherThanLosingADeclaration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('declares the index "ledger" more than once');

        $this->process($this->container(), ['attribute_paths' => [__DIR__.'/Fixtures/DuplicateIndex']]);
    }

    /**
     * The same two attributes, and no collision: naming no index means the entry the class already
     * has rather than the short class name, so the default is resolved the way it is merged.
     */
    public function testTheDefaultNameIsResolvedAgainstTheEntryTheClassAlreadyHas(): void
    {
        $config = $this->process($this->container(), [
            'attribute_paths' => [__DIR__.'/Fixtures/DuplicateIndex'],
            'indices' => [[
                'name' => 'ledgers',
                'class' => Ledger::class,
                'settings' => [],
                'type' => 'orm',
                'data_provider' => null,
                'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
            ]],
        ]);

        self::assertSame(['ledgers', 'ledger'], array_column($config['indices'], 'name'));
        self::assertSame(['stopWords' => ['the']], $config['indices'][0]['settings']);
        self::assertSame(['filterableAttributes' => ['year']], $config['indices'][1]['settings']);
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        // A real container always carries these, and the pass needs them to register ORM providers.
        $container->setParameter('kernel.bundles', ['DoctrineBundle' => DoctrineBundle::class]);
        $container->setDefinition('doctrine', new Definition(\stdClass::class));

        return $container;
    }

    /**
     * @param array<mixed> $config
     *
     * @return array<mixed>
     */
    private function process(ContainerBuilder $container, array $config): array
    {
        $config += ['prefix' => '', 'indices' => [], 'class_scoping' => ['enabled' => false, 'attribute' => '_meilisearch_class']];

        $container->setDefinition('meilisearch.manager', new Definition(\stdClass::class, [null, null, null, null, $config]));
        $container->setDefinition('meilisearch.service', new Definition(\stdClass::class, [null, null, $config]));

        (new IndexAttributePass())->process($container);

        $processed = $container->getDefinition('meilisearch.manager')->getArgument(4);
        self::assertIsArray($processed);

        return $processed;
    }
}
