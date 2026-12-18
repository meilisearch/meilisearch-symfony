<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Command;

use Meilisearch\Bundle\EventListener\DeprecatedCommandAliasListener;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The `meili:` prefix is retired, so the set of commands carrying one is closed: a new command
 * must declare its canonical name only, and adding an alias turns this red.
 *
 * An alias is declared in two places and only one of them takes effect. The `console.command`
 * tag in config/services.php is the live one: `LazyCommand::getCommand()` calls `setAliases()`
 * with the tag's value, so it overwrites whatever `#[AsCommand]` declared. The attribute is
 * therefore unobservable at runtime, and the last test here compares the two by reflection so
 * that an alias added to - or removed from - the inert half cannot pass for a change.
 */
final class CommandAliasSurfaceTest extends KernelTestCase
{
    /**
     * Canonical name => its one legacy alias, or null where there is none.
     */
    private const ALIASES = [
        'meilisearch:clear' => 'meili:clear',
        'meilisearch:compact' => 'meili:compact',
        'meilisearch:create' => 'meili:create',
        'meilisearch:delete' => 'meili:delete',
        'meilisearch:dump:create' => 'meili:dump:create',
        'meilisearch:health' => 'meili:health',
        'meilisearch:import' => 'meili:import',
        'meilisearch:key:create' => 'meili:key:create',
        'meilisearch:key:delete' => 'meili:key:delete',
        'meilisearch:key:list' => 'meili:key:list',
        'meilisearch:key:update' => 'meili:key:update',
        'meilisearch:reset-settings' => 'meili:reset-settings',
        'meilisearch:snapshot:create' => 'meili:snapshot:create',
        'meilisearch:stats' => 'meili:stats',
        'meilisearch:update-settings' => null,
    ];

    public function testTheCommandLoaderRegistersExactlyTheseNames(): void
    {
        $expected = [];

        foreach (self::ALIASES as $name => $alias) {
            $expected[] = $name;

            if (null !== $alias) {
                $expected[] = $alias;
            }
        }

        sort($expected);

        self::assertSame($expected, $this->registeredNames());
    }

    public function testEveryCommandDeclaresTheAliasItIsRegisteredUnder(): void
    {
        $declared = [];

        foreach ($this->application()->all() as $name => $command) {
            if (!str_starts_with($name, 'meili')) {
                continue;
            }

            if ($command instanceof LazyCommand) {
                $command = $command->getCommand();
            }

            $canonical = $command->getName();
            self::assertIsString($canonical);

            $aliases = $command->getAliases();
            $declared[$canonical] = [] === $aliases ? null : implode(', ', $aliases);
        }

        ksort($declared);

        $expected = self::ALIASES;
        ksort($expected);

        self::assertSame($expected, $declared);
    }

    /**
     * @return list<string>
     */
    private function registeredNames(): array
    {
        $names = [];

        foreach (array_keys($this->application()->all()) as $name) {
            if (str_starts_with($name, 'meili')) {
                $names[] = $name;
            }
        }

        sort($names);

        return $names;
    }

    /**
     * The attribute is read for its declared text, not for what the command reports: by then
     * the tag has already overwritten it, so the two would agree no matter what was written.
     */
    public function testTheAttributeDeclaresTheSameAliasesAsTheTag(): void
    {
        $declared = [];

        foreach ($this->application()->all() as $name => $command) {
            if (!str_starts_with($name, 'meili')) {
                continue;
            }

            if ($command instanceof LazyCommand) {
                $command = $command->getCommand();
            }

            $attributes = (new \ReflectionClass($command))->getAttributes(AsCommand::class);
            self::assertCount(1, $attributes, $command::class.' carries no #[AsCommand]');

            $arguments = $attributes[0]->getArguments();
            $aliases = $arguments['aliases'] ?? [];

            $canonical = $arguments['name'] ?? null;
            self::assertIsString($canonical, $command::class.' declares no name in #[AsCommand]');

            $declared[$canonical] = [] === $aliases ? null : implode(', ', $aliases);
        }

        ksort($declared);

        $expected = self::ALIASES;
        ksort($expected);

        self::assertSame($expected, $declared);
    }

    /**
     * Without this the warning could be unreachable and every other test here would still pass:
     * they call the listener directly, which says nothing about whether anything invokes it.
     */
    public function testTheWarningIsWiredToTheConsoleCommandEvent(): void
    {
        self::bootKernel();

        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $listeners = [];

        foreach ($dispatcher->getListeners('console.command') as $listener) {
            if (\is_array($listener)) {
                $listeners[] = \is_object($listener[0]) ? $listener[0]::class : $listener[0];
            }
        }

        self::assertContains(DeprecatedCommandAliasListener::class, $listeners);
    }

    private function application(): Application
    {
        self::bootKernel();

        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        return $application;
    }
}
