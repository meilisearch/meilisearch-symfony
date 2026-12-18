<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\EventListener;

use Symfony\Component\Console\Event\ConsoleCommandEvent;

/**
 * Warns when one of the bundle's commands is reached through its `meili:` alias.
 *
 * It reads the name the user typed rather than the command it resolved to, because that is the
 * only place the choice between the two prefixes survives: by the time the command runs, an alias
 * and its canonical name are the same object. Listening also covers every command at once, which
 * matters here - the commands do not share a base class, so a hook on one would silently miss the
 * six that extend `Command` directly.
 */
final class DeprecatedCommandAliasListener
{
    private const DEPRECATED_PREFIX = 'meili:';
    private const CANONICAL_PREFIX = 'meilisearch:';

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $invoked = $event->getInput()->getFirstArgument();

        // An abbreviation Symfony resolved for the user - `meili:imp` - is still the deprecated
        // prefix, so the prefix is what is matched, not membership of the alias list.
        if (null === $invoked || !str_starts_with($invoked, self::DEPRECATED_PREFIX)) {
            return;
        }

        $name = $event->getCommand()?->getName();

        // An application of its own may well have a `meili:` command that is nobody's alias here.
        if (null === $name || !str_starts_with($name, self::CANONICAL_PREFIX)) {
            return;
        }

        trigger_deprecation('meilisearch/meilisearch-symfony', '0.18', 'Reaching `%s` through the `%s` alias is deprecated. Use `%s` instead.', $name, $invoked, $name);
    }
}
