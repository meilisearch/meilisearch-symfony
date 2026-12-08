<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\Bundle\DoctrineBundle\Dbal\BlacklistSchemaAssetFilter;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\ORM\Mapping\LegacyReflectionFields;
use Meilisearch\Bundle\MeilisearchBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as HttpKernel;

/**
 * Test kernel whose indices are class scoped, so integration tests can exercise the opt-in
 * end-to-end against a real Meilisearch instance. Its index of ContentItem is the same shared
 * index SearchBySubclassTest exercises unscoped, which keeps the two halves comparable.
 */
final class ClassScopingKernel extends HttpKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new MeilisearchBundle();
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/class_scoping_'.$this->environment;
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $loader->load(__DIR__.'/config/framework.yaml');

        $doctrineBundleV3 = !class_exists(BlacklistSchemaAssetFilter::class);

        if ($doctrineBundleV3) {
            $loader->load(__DIR__.'/config/doctrine.yaml');
        } elseif (class_exists(LegacyReflectionFields::class) && PHP_VERSION_ID >= 80400) {
            $loader->load(__DIR__.'/config/doctrine_v2.yaml');
        } else {
            $loader->load(__DIR__.'/config/doctrine_old_proxy.yaml');
        }

        $loader->load(__DIR__.'/config/class_scoping.yaml');

        if (\defined(ConnectionFactory::class.'::DEFAULT_SCHEME_MAP') && !$doctrineBundleV3) {
            $container->prependExtensionConfig('doctrine', [
                'orm' => [
                    'report_fields_where_declared' => true,
                    'validate_xml_mapping' => true,
                ],
            ]);
        }

        if (HttpKernel::VERSION_ID >= 70300) {
            $container->prependExtensionConfig('framework', [
                'property_info' => ['with_constructor_extractor' => false],
            ]);
        }
    }
}
