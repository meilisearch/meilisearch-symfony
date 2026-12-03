<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Integration;

use Matthias\SymfonyDependencyInjectionTest\PhpUnit\AbstractCompilerPassTestCase;
use Meilisearch\Bundle\DataCollector\MeilisearchDataCollector;
use Meilisearch\Bundle\Debug\TraceableMeilisearchManager;
use Meilisearch\Bundle\DependencyInjection\Compiler\ProfilerPass;
use Meilisearch\Bundle\MeilisearchBundle;
use Meilisearch\Bundle\Services\MeilisearchManager;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\Compiler\ProfilerPass as FrameworkProfilerPass;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Profiler\Profiler;

final class ProfilerRegistrationTest extends AbstractCompilerPassTestCase
{
    protected function registerCompilerPass(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new ProfilerPass());
    }

    public function testTheCollectorIsRegisteredWhenTheProfilerIs(): void
    {
        $this->setDefinition('profiler', new Definition(Profiler::class));
        $this->setDefinition('meilisearch.manager', new Definition(MeilisearchManager::class));

        $this->compile();

        $this->assertContainerBuilderHasServiceDefinitionWithTag('meilisearch.data_collector', 'data_collector', [
            'id' => 'meilisearch',
            'template' => '@Meilisearch/DataCollector/meilisearch.html.twig',
        ]);
        $this->assertContainerBuilderHasService('meilisearch.data_collector', MeilisearchDataCollector::class);
        $this->assertContainerBuilderHasService('meilisearch.debug.traceable_manager', TraceableMeilisearchManager::class);
        $this->assertContainerBuilderHasServiceDefinitionWithArgument('meilisearch.debug.traceable_manager', 0, new Reference('meilisearch.debug.traceable_manager.inner'));

        $decorated = $this->container->getDefinition('meilisearch.debug.traceable_manager')->getDecoratedService();

        self::assertNotNull($decorated);
        self::assertSame('meilisearch.manager', $decorated[0]);
    }

    public function testTheCollectorIsRegisteredBeforeTheTagsAreRead(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        (new FrameworkBundle())->build($container);
        (new MeilisearchBundle())->build($container);

        $positions = [];

        foreach ($container->getCompiler()->getPassConfig()->getBeforeOptimizationPasses() as $position => $pass) {
            if ($pass instanceof ProfilerPass) {
                $positions['ours'] = $position;
            }

            if ($pass instanceof FrameworkProfilerPass) {
                $positions['framework'] = $position;
            }
        }

        self::assertArrayHasKey('ours', $positions);
        self::assertArrayHasKey('framework', $positions);
        // FrameworkBundle's pass is what attaches a `data_collector` service to the profiler, so a
        // collector registered after it is never attached and is then removed as unused.
        self::assertLessThan($positions['framework'], $positions['ours']);
    }

    public function testNothingIsRegisteredWithoutAProfiler(): void
    {
        $this->setDefinition('meilisearch.manager', new Definition(MeilisearchManager::class));

        $this->compile();

        // Without a profiler the panel has no reader, so the manager is left undecorated and an
        // application that never opens the toolbar pays nothing for it.
        self::assertFalse($this->container->has('meilisearch.data_collector'));
        self::assertFalse($this->container->has('meilisearch.debug.traceable_manager'));
        self::assertNull($this->container->getDefinition('meilisearch.manager')->getDecoratedService());
    }
}
