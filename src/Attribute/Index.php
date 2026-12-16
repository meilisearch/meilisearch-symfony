<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Attribute;

use Meilisearch\Contracts\Index\Settings;

/**
 * Declares the class it marks as a Meilisearch index, as one entry of `meilisearch.indices`.
 *
 * Repeating it declares the class into several indices, one entry each. Two declarations on one
 * class must name two different indices, the one naming none taking the short class name: naming
 * one index twice is a container build error rather than a declaration silently lost.
 *
 * @phpstan-import-type RawSettings from Settings
 *
 * The values it carries override the ones a `meilisearch.indices` entry for the same class gives,
 * the way a later configuration fragment overrides an earlier one: `settings` is replaced whole
 * rather than merged per key, which is the rule `performNoDeepMerging()` already gives that node.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final class Index
{
    /**
     * @param non-empty-string|null                           $name             joins the configured entry matching the class when there is one, and defaults to the short class name, lowercased, only when none does
     * @param non-empty-string|null                           $primaryKey
     * @param list<non-empty-string>|null                     $serializerGroups null leaves whatever the YAML entry gives
     * @param RawSettings|array<non-empty-string, mixed>|null $settings         replaces the YAML settings of the same entry, whole - the shape
     *                                                                          `Configuration::settingsNode()` accepts, which is `RawSettings` and, in
     *                                                                          place of any one setting's value, the `_service` escape naming a
     *                                                                          SettingsProvider
     * @param non-empty-string|null                           $indexIf          property accessor path deciding whether an entry is indexed
     */
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $primaryKey = null,
        public readonly ?array $serializerGroups = null,
        public readonly ?array $settings = null,
        public readonly ?string $indexIf = null,
        public readonly ?bool $classScoping = null,
    ) {
    }
}
