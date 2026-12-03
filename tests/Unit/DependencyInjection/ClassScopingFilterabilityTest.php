<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Meilisearch\Bundle\DependencyInjection\MeilisearchExtension;
use Meilisearch\Bundle\Tests\Entity\Article;
use Meilisearch\Bundle\Tests\Entity\Podcast;
use Meilisearch\Bundle\Tests\Entity\Post;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Which configurations the class scoping attribute is made filterable on.
 */
final class ClassScopingFilterabilityTest extends TestCase
{
    public function testEveryConfigurationOfAScopedIndexCarriesTheAttribute(): void
    {
        [$sharingUnscoped, $sharingScoped, $alone] = $this->indices([
            // The unscoped one first, and with no settings of its own: it is the configuration
            // the settings update reads for the index both of them declare.
            ['name' => 'shared', 'class' => Post::class, 'class_scoping' => false],
            ['name' => 'shared', 'class' => Article::class, 'settings' => ['filterableAttributes' => ['title']]],
            ['name' => 'alone', 'class' => Podcast::class, 'class_scoping' => false],
        ]);

        self::assertSame(['_meilisearch_class'], $sharingUnscoped['settings']['filterableAttributes'] ?? null);
        self::assertSame(['title', '_meilisearch_class'], $sharingScoped['settings']['filterableAttributes'] ?? null);

        // Filterable is not scoped: the configuration that opted out writes its documents
        // without the attribute, and its own searches stay unfiltered.
        self::assertNull($sharingUnscoped['class_scoping_attribute']);
        self::assertSame('_meilisearch_class', $sharingScoped['class_scoping_attribute']);

        // An index no scoped configuration declares is left exactly as it was.
        self::assertSame([], $alone['settings']);
        self::assertNull($alone['class_scoping_attribute']);
    }

    public function testAServiceProvidedListIsLeftAloneForTheSettingsUpdateToMerge(): void
    {
        [$scoped] = $this->indices([
            [
                'name' => 'dynamic',
                'class' => Article::class,
                'settings' => ['filterableAttributes' => ['_service' => '@App\\Search\\FilterableAttributes']],
            ],
        ]);

        // Only a Reference exists at this point, so an attribute appended beside it would be
        // thrown away the moment SettingsUpdater resolves the service and takes its return.
        self::assertSame(['_service'], array_keys($scoped['settings']['filterableAttributes']));
        self::assertSame('_meilisearch_class', $scoped['class_scoping_attribute']);
    }

    /**
     * @param list<array<string, mixed>> $indices
     *
     * @return list<array<string, mixed>>
     */
    private function indices(array $indices): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['DoctrineBundle' => DoctrineBundle::class]);
        $container->setParameter('kernel.environment', 'test');

        (new MeilisearchExtension())->load([[
            'url' => 'http://localhost:7700',
            'api_key' => 'masterKey',
            'prefix' => 'app_',
            'class_scoping' => ['enabled' => true],
            'indices' => $indices,
        ]], $container);

        return $container->getDefinition('meilisearch.manager')->getArgument(4)['indices'];
    }
}
