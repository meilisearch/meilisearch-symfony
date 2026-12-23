<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\EventListener;

use Meilisearch\Bundle\EventListener\DeprecatedCommandAliasListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * The warning is keyed on the name the user typed, not on the command it resolved to: an alias
 * and its canonical name reach the same object, so by the time the command runs the choice
 * between the two prefixes is no longer visible anywhere else.
 */
final class DeprecatedCommandAliasListenerTest extends TestCase
{
    public function testReachingACommandThroughItsAliasIsDeprecated(): void
    {
        $deprecations = $this->deprecationsOf('meilisearch:import', 'meili:import');

        self::assertCount(1, $deprecations);
        self::assertStringContainsString('`meili:import`', $deprecations[0]);
        self::assertStringContainsString('`meilisearch:import`', $deprecations[0]);
    }

    public function testTheCanonicalNameIsNotDeprecated(): void
    {
        self::assertSame([], $this->deprecationsOf('meilisearch:import', 'meilisearch:import'));
    }

    /**
     * Symfony resolves an abbreviation to the command before the listener sees it, and the
     * command it resolved to carries no record of what was typed, so matching the alias list
     * would let every abbreviated alias through unwarned.
     */
    public function testAnAbbreviatedAliasIsDeprecated(): void
    {
        self::assertCount(1, $this->deprecationsOf('meilisearch:import', 'meili:imp'));
    }

    public function testACommandOfTheApplicationsOwnUnderThatPrefixIsLeftAlone(): void
    {
        self::assertSame([], $this->deprecationsOf('meili:deploy', 'meili:deploy'));
    }

    public function testAnInvocationWithNoCommandNameIsLeftAlone(): void
    {
        self::assertSame([], $this->deprecationsOf('meilisearch:import', null));
    }

    /**
     * @return list<string>
     */
    private function deprecationsOf(string $resolvedName, ?string $typed): array
    {
        $event = new ConsoleCommandEvent(
            new Command($resolvedName),
            new ArgvInput(null === $typed ? ['bin/console'] : ['bin/console', $typed]),
            new NullOutput(),
        );

        $deprecations = [];

        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            (new DeprecatedCommandAliasListener())->onConsoleCommand($event);
        } finally {
            restore_error_handler();
        }

        return $deprecations;
    }
}
