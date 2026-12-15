<?php

declare(strict_types=1);

namespace Meilisearch\Bundle;

use Meilisearch\Bundle\DependencyInjection\Compiler\DataProviderPass;
use Meilisearch\Bundle\DependencyInjection\Compiler\IndexAttributePass;
use Meilisearch\Bundle\DependencyInjection\Compiler\ProfilerPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class MeilisearchBundle extends Bundle
{
    public const VERSION = '0.17.0';

    public static function qualifiedVersion(): string
    {
        return \sprintf('Meilisearch Symfony (v%s)', self::VERSION);
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Before DataProviderPass, which collects the `meilisearch.data_provider` tags this adds
        // for the indices an attribute declares. Equal priority, so registration order decides.
        $container->addCompilerPass(new IndexAttributePass());
        $container->addCompilerPass(new DataProviderPass());
        // Ahead of FrameworkBundle's own ProfilerPass, which is what reads the `data_collector`
        // tags: a collector registered after it is never attached, and is then removed as unused.
        $container->addCompilerPass(new ProfilerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    }

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
