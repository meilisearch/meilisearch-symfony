<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit;

use Matthias\SymfonyConfigTest\PhpUnit\ConfigurationTestCaseTrait;
use Meilisearch\Bundle\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Config\Definition\Processor;

final class ConfigurationTest extends KernelTestCase
{
    use ConfigurationTestCaseTrait;
    use WordPositionSupport;

    /**
     * @param array<mixed> $inputConfig
     * @param array<mixed> $expectedConfig
     */
    #[DataProvider('dataTestConfigurationTree')]
    public function testValidConfig(array $inputConfig, array $expectedConfig): void
    {
        $this->assertProcessedConfigurationEquals($inputConfig, $expectedConfig);
    }

    #[DataProvider('dataTestSettingsDynamicCheckerInvalid')]
    public function testSettingsDynamicCheckerInvalid(mixed $value): void
    {
        $this->assertConfigurationIsInvalid([
            'meilisearch' => [
                'indices' => [
                    [
                        'name' => 'items',
                        'class' => 'App\Entity\Post',
                        'settings' => $value,
                    ],
                ],
            ],
        ], 'Settings must be an array.');
    }

    #[DataProvider('dataTestSettingsDynamicCheckerValid')]
    public function testSettingsDynamicCheckerValid(mixed $value): void
    {
        $this->assertConfigurationIsValid([
            'meilisearch' => [
                'indices' => [
                    [
                        'name' => 'items',
                        'class' => 'App\Entity\Post',
                        'settings' => $value,
                    ],
                ],
            ],
        ]);
    }

    /**
     * @param array<mixed> $settings
     */
    #[DataProvider('dataTestInvalidSettings')]
    public function testAnInvalidSettingIsRejected(array $settings, string $expectedMessage): void
    {
        $this->assertConfigurationIsInvalid(self::configWithSettings($settings), $expectedMessage);
    }

    /**
     * @param array<mixed> $settings
     * @param array<mixed> $expected
     */
    #[DataProvider('dataTestProcessedSettings')]
    public function testSettingsAreProcessedWithoutLeakingUnsetOnes(array $settings, array $expected): void
    {
        $processed = (new Processor())->processConfiguration(new Configuration(), self::configWithSettings($settings));

        self::assertSame($expected, $processed['indices'][0]['settings']);
    }

    public function testAnIndexThatConfiguresNoSettingsEmitsNone(): void
    {
        $processed = (new Processor())->processConfiguration(new Configuration(), [
            'meilisearch' => ['indices' => [['name' => 'items', 'class' => 'App\Entity\Post']]],
        ]);

        self::assertArrayNotHasKey('settings', $processed['indices'][0]);
    }

    public function testCrossFragmentSettingsOverrideReplacesInsteadOfDeepMerging(): void
    {
        $processed = (new Processor())->processConfiguration(new Configuration(), [
            [
                'indices' => [
                    'items' => [
                        'name' => 'items',
                        'class' => 'App\Entity\Post',
                        'settings' => [
                            'pagination' => ['maxTotalHits' => 10],
                        ],
                    ],
                ],
            ],
            [
                'indices' => [
                    'items' => [
                        'settings' => [
                            'pagination' => ['_service' => '@App\Pagination'],
                        ],
                    ],
                ],
            ],
        ]);

        self::assertSame(
            ['pagination' => ['_service' => '@App\Pagination']],
            $processed['indices']['items']['settings']
        );
    }

    /**
     * @param array<mixed> $base
     * @param array<mixed> $override
     * @param array<mixed> $expected
     */
    #[DataProvider('dataTestSettingsAcrossConfigurationFragments')]
    public function testALaterFragmentReplacesTheSettingsAnEarlierOneGave(array $base, array $override, array $expected): void
    {
        $processed = (new Processor())->processConfiguration(new Configuration(), [
            self::namedIndexWithSettings($base),
            self::namedIndexWithSettings($override),
        ]);

        self::assertSame($expected, $processed['indices']['items']['settings']);
    }

    /**
     * @param array<mixed> $settings
     * @param array<mixed> $expected
     */
    #[DataProvider('dataTestProcessedWordPosition')]
    public function testWordPositionIsProcessedWithoutLeakingUnsetOnes(array $settings, array $expected): void
    {
        self::skipUnlessTheClientCanUpdateWordPosition();

        $processed = (new Processor())->processConfiguration(new Configuration(), self::configWithSettings($settings));

        self::assertSame($expected, $processed['indices'][0]['settings']);
    }

    /**
     * @param array<mixed> $settings
     */
    #[DataProvider('dataTestInvalidWordPosition')]
    public function testAnInvalidWordPositionIsRejected(array $settings, string $expectedMessage): void
    {
        self::skipUnlessTheClientCanUpdateWordPosition();

        $this->assertConfigurationIsInvalid(self::configWithSettings($settings), $expectedMessage);
    }

    public function testWordPositionIsUnrecognizedOnAClientThatCannotUpdateIt(): void
    {
        self::skipIfTheClientCanUpdateWordPosition();

        $this->assertConfigurationIsInvalid(
            self::configWithSettings(['wordPosition' => ['enabled' => false]]),
            'Unrecognized option "wordPosition" under "meilisearch.indices.0.settings"'
        );
    }

    /**
     * @return iterable<array{settings: array<mixed>, expected: array<mixed>}>
     */
    public static function dataTestProcessedWordPosition(): iterable
    {
        yield 'a disabled word position is kept' => [
            'settings' => ['wordPosition' => ['enabled' => false]],
            'expected' => ['wordPosition' => ['enabled' => false]],
        ];
        yield 'an enabled word position is kept' => [
            'settings' => ['wordPosition' => ['enabled' => true]],
            'expected' => ['wordPosition' => ['enabled' => true]],
        ];
        yield 'a null child is omitted' => [
            'settings' => ['wordPosition' => ['enabled' => null]],
            'expected' => ['wordPosition' => []],
        ];
        yield 'word position may defer to a SettingsProvider' => [
            'settings' => ['wordPosition' => ['_service' => '@App\\WordPosition']],
            'expected' => ['wordPosition' => ['_service' => '@App\\WordPosition']],
        ];
    }

    /**
     * @return iterable<array{settings: array<mixed>, expectedMessage: string}>
     */
    public static function dataTestInvalidWordPosition(): iterable
    {
        yield 'a boolean where word position expects an array' => [
            'settings' => ['wordPosition' => false],
            'expectedMessage' => 'The "wordPosition" setting must be an array. Got: false.',
        ];
        yield 'a provider standing beside the word position it would provide' => [
            'settings' => ['wordPosition' => ['_service' => '@App\\WordPosition', 'enabled' => false]],
            'expectedMessage' => 'The "wordPosition" setting referencing a SettingsProvider holds "_service" alone',
        ];
        yield 'an unknown word position key' => [
            'settings' => ['wordPosition' => ['disabled' => true]],
            'expectedMessage' => 'Unrecognized option "disabled" under "meilisearch.indices.0.settings.wordPosition"',
        ];
        yield 'a word position enabled given something other than a boolean' => [
            'settings' => ['wordPosition' => ['enabled' => 'yes']],
            'expectedMessage' => 'Invalid type for path "meilisearch.indices.0.settings.wordPosition.enabled". Expected "bool"',
        ];
    }

    /**
     * @return iterable<array{settings: array<mixed>, expectedMessage: string}>
     */
    public static function dataTestInvalidSettings(): iterable
    {
        yield 'an unknown setting names the one it nearly matched' => [
            'settings' => ['filterableAttribute' => ['genre']],
            'expectedMessage' => 'Did you mean "filterableAttributes"?',
        ];
        yield 'a setting given the wrong type' => [
            'settings' => ['searchCutoffMs' => 'soon'],
            'expectedMessage' => 'Expected "int", but got "string"',
        ];
        yield 'a value outside an enum names the permissible ones' => [
            'settings' => ['proximityPrecision' => 'byWords'],
            'expectedMessage' => 'The value "byWords" is not allowed for path "meilisearch.indices.0.settings.proximityPrecision"',
        ];
        yield 'a scalar setting given a list' => [
            'settings' => ['distinctAttribute' => ['product_id']],
            'expectedMessage' => 'Expected "scalar", but got "array"',
        ];
        yield 'a list setting given a map' => [
            'settings' => ['stopWords' => ['a' => 'b']],
            'expectedMessage' => 'The "stopWords" setting must be a list of strings, or hold a single "_service" key',
        ];
        yield 'synonyms given a bare string instead of a list' => [
            'settings' => ['synonyms' => ['wolverine' => 'logan']],
            'expectedMessage' => 'The "synonyms" setting must be a map of each word to a list of synonyms',
        ];
        yield 'synonyms given a list holding something other than a word' => [
            'settings' => ['synonyms' => ['wolverine' => ['logan', 42]]],
            'expectedMessage' => 'The "synonyms" setting must be a map of each word to a list of synonyms',
        ];
        yield 'a list of scalars given a nested list' => [
            'settings' => ['stopWords' => [['the']]],
            'expectedMessage' => 'The "stopWords" setting must be a list of strings, or hold a single "_service" key',
        ];
        yield 'a list setting given a bare scalar' => [
            'settings' => ['stopWords' => 'the'],
            'expectedMessage' => 'The "stopWords" setting must be a list of strings, or hold a single "_service" key',
        ];
        yield 'a facet sorted by something the engine does not know' => [
            'settings' => ['faceting' => ['sortFacetValuesBy' => ['genre' => 'frequency']]],
            'expectedMessage' => 'The "sortFacetValuesBy" setting must be a map of each facet to "alpha", "count" or "sampledCount"',
        ];
        yield 'a list of strings given a boolean' => [
            'settings' => ['stopWords' => [false]],
            'expectedMessage' => 'The "stopWords" setting must be a list of strings, or hold a single "_service" key',
        ];
        yield 'an attribute name given a number' => [
            'settings' => ['distinctAttribute' => 42],
            'expectedMessage' => 'The "distinctAttribute" setting must be an attribute name',
        ];
        yield 'a provider standing beside the setting it would provide' => [
            'settings' => ['faceting' => ['_service' => '@App\\Faceting', 'maxValuesPerFacet' => 10]],
            'expectedMessage' => 'The "faceting" setting referencing a SettingsProvider holds "_service" alone',
        ];
        yield 'a provider standing beside the pagination setting it would provide' => [
            'settings' => ['pagination' => ['_service' => '@App\\Pagination', 'maxTotalHits' => 10]],
            'expectedMessage' => 'The "pagination" setting referencing a SettingsProvider holds "_service" alone',
        ];
        yield 'a nested _service on faceting.sortFacetValuesBy is rejected without advertising _service' => [
            'settings' => ['faceting' => ['sortFacetValuesBy' => ['_service' => '@App\\SortFacetValuesBy']]],
            'expectedMessage' => 'The "sortFacetValuesBy" setting must be a map of each facet to "alpha", "count" or "sampledCount". Got:',
        ];
        yield 'a nested _service on typoTolerance.disableOnWords is rejected without advertising _service' => [
            'settings' => ['typoTolerance' => ['disableOnWords' => ['_service' => '@App\\DisableOnWords']]],
            'expectedMessage' => 'The "disableOnWords" setting must be a list of strings. Got:',
        ];
        yield 'a nested _service on typoTolerance.disableOnAttributes is rejected without advertising _service' => [
            'settings' => ['typoTolerance' => ['disableOnAttributes' => ['_service' => '@App\\DisableOnAttributes']]],
            'expectedMessage' => 'The "disableOnAttributes" setting must be a list of strings. Got:',
        ];
        yield 'an integer _service on faceting is rejected' => [
            'settings' => ['faceting' => ['_service' => 123]],
            'expectedMessage' => 'The "_service" setting must be a non-empty string referencing a SettingsProvider',
        ];
        yield 'a boolean _service on pagination is rejected' => [
            'settings' => ['pagination' => ['_service' => true]],
            'expectedMessage' => 'The "_service" setting must be a non-empty string referencing a SettingsProvider',
        ];
        yield 'an integer _service on typoTolerance is rejected' => [
            'settings' => ['typoTolerance' => ['_service' => 123]],
            'expectedMessage' => 'The "_service" setting must be a non-empty string referencing a SettingsProvider',
        ];
        yield 'an empty string _service on faceting is rejected' => [
            'settings' => ['faceting' => ['_service' => '']],
            'expectedMessage' => 'cannot contain an empty value',
        ];
        yield 'an empty string _service on pagination is rejected' => [
            'settings' => ['pagination' => ['_service' => '']],
            'expectedMessage' => 'cannot contain an empty value',
        ];
        yield 'an empty string _service on typoTolerance is rejected' => [
            'settings' => ['typoTolerance' => ['_service' => '']],
            'expectedMessage' => 'cannot contain an empty value',
        ];
        yield 'an integer _service on a list setting is rejected' => [
            'settings' => ['stopWords' => ['_service' => 123]],
            'expectedMessage' => 'The "stopWords" setting must be a list of strings, or hold a single "_service" key',
        ];
        yield 'a boolean _service on a list setting is rejected' => [
            'settings' => ['filterableAttributes' => ['_service' => true]],
            'expectedMessage' => 'The "filterableAttributes" setting must be a list of attribute names or attribute-pattern objects, or hold a single "_service" key',
        ];
        yield 'an integer _service on a map setting is rejected' => [
            'settings' => ['synonyms' => ['_service' => 123]],
            'expectedMessage' => 'The "synonyms" setting must be a map of each word to a list of synonyms, or hold a single "_service" key',
        ];
        yield 'an empty string _service on a list setting is rejected' => [
            'settings' => ['stopWords' => ['_service' => '']],
            'expectedMessage' => 'The "stopWords" setting must be a list of strings, or hold a single "_service" key',
        ];
        yield 'an empty string _service on a map setting is rejected' => [
            'settings' => ['synonyms' => ['_service' => '']],
            'expectedMessage' => 'The "synonyms" setting must be a map of each word to a list of synonyms, or hold a single "_service" key',
        ];
        yield 'a boolean where faceting expects an array' => [
            'settings' => ['faceting' => true],
            'expectedMessage' => 'The "faceting" setting must be an array. Got: true.',
        ];
        yield 'a boolean where pagination expects an array' => [
            'settings' => ['pagination' => true],
            'expectedMessage' => 'The "pagination" setting must be an array. Got: true.',
        ];
        yield 'a boolean where typo tolerance expects an array' => [
            'settings' => ['typoTolerance' => false],
            'expectedMessage' => 'The "typoTolerance" setting must be an array. Got: false.',
        ];
        yield 'a boolean where the typo word size expects an array' => [
            'settings' => ['typoTolerance' => ['minWordSizeForTypos' => true]],
            'expectedMessage' => 'The "minWordSizeForTypos" setting must be an array. Got: true.',
        ];
        yield 'a filterable attribute given a number' => [
            'settings' => ['filterableAttributes' => [42]],
            'expectedMessage' => 'The "filterableAttributes" setting must be a list of attribute names or attribute-pattern objects',
        ];
        yield 'a filterable pattern missing its patterns' => [
            'settings' => ['filterableAttributes' => [['features' => ['facetSearch' => true, 'filter' => ['equality' => true, 'comparison' => false]]]]],
            'expectedMessage' => 'The "filterableAttributes" setting must be a list of attribute names or attribute-pattern objects',
        ];
        yield 'a localized attribute given a bare name' => [
            'settings' => ['localizedAttributes' => ['title']],
            'expectedMessage' => 'The "localizedAttributes" setting must be a list of objects with "locales" and "attributePatterns"',
        ];
        yield 'a localized attribute given an empty locale' => [
            'settings' => ['localizedAttributes' => [['locales' => [''], 'attributePatterns' => ['title']]]],
            'expectedMessage' => 'The "localizedAttributes" setting must be a list of objects with "locales" and "attributePatterns"',
        ];
    }

    /**
     * @return iterable<array{settings: array<mixed>, expected: array<mixed>}>
     */
    public static function dataTestProcessedSettings(): iterable
    {
        yield 'a setting nobody configured is absent, not an empty list' => [
            'settings' => ['stopWords' => ['the', 'a']],
            'expected' => ['stopWords' => ['the', 'a']],
        ];
        yield 'an explicitly empty list is kept, since Meilisearch reads it as a reset' => [
            'settings' => ['stopWords' => []],
            'expected' => ['stopWords' => []],
        ];
        yield 'an explicitly null setting is the same as leaving it out' => [
            'settings' => ['stopWords' => null, 'distinctAttribute' => 'sku'],
            'expected' => ['distinctAttribute' => 'sku'],
        ];
        yield 'a SettingsProvider reference is left for the extension to resolve' => [
            'settings' => ['stopWords' => ['_service' => '@App\StopWords']],
            'expected' => ['stopWords' => ['_service' => '@App\StopWords']],
        ];
        yield 'a dashed synonym keeps its key' => [
            'settings' => ['synonyms' => ['wi-fi' => ['wifi', 'wi fi']]],
            'expected' => ['synonyms' => ['wi-fi' => ['wifi', 'wi fi']]],
        ];
        yield 'a dashed facet keeps its key' => [
            'settings' => ['faceting' => ['sortFacetValuesBy' => ['wi-fi' => 'count']]],
            'expected' => ['faceting' => ['sortFacetValuesBy' => ['wi-fi' => 'count']]],
        ];
        yield 'a partly configured group carries only what was given' => [
            'settings' => ['faceting' => ['maxValuesPerFacet' => 10]],
            'expected' => ['faceting' => ['maxValuesPerFacet' => 10]],
        ];
        yield 'a filterable attribute may be a name or a pattern object' => [
            'settings' => ['filterableAttributes' => ['genre', ['attributePatterns' => ['genre*'], 'features' => ['facetSearch' => false, 'filter' => ['equality' => true, 'comparison' => false]]]]],
            'expected' => ['filterableAttributes' => ['genre', ['attributePatterns' => ['genre*'], 'features' => ['facetSearch' => false, 'filter' => ['equality' => true, 'comparison' => false]]]]],
        ];
        yield 'a localized attribute pairs locales with patterns' => [
            'settings' => ['localizedAttributes' => [['locales' => ['jpn'], 'attributePatterns' => ['*_ja']]]],
            'expected' => ['localizedAttributes' => [['locales' => ['jpn'], 'attributePatterns' => ['*_ja']]]],
        ];
        yield 'an explicit empty structured setting is kept' => [
            'settings' => ['pagination' => []],
            'expected' => ['pagination' => []],
        ];
        yield 'a null child is omitted and false and zero are kept' => [
            'settings' => ['typoTolerance' => ['enabled' => false, 'disableOnNumbers' => null, 'minWordSizeForTypos' => ['oneTypo' => 0, 'twoTypos' => null]]],
            'expected' => ['typoTolerance' => ['enabled' => false, 'minWordSizeForTypos' => ['oneTypo' => 0]]],
        ];
        yield 'typo tolerance nests without leaking the keys left out' => [
            'settings' => ['typoTolerance' => ['enabled' => true, 'minWordSizeForTypos' => ['oneTypo' => 5]]],
            'expected' => ['typoTolerance' => ['enabled' => true, 'minWordSizeForTypos' => ['oneTypo' => 5]]],
        ];
        yield 'a numeric word is a word, even though PHP makes its key an int' => [
            'settings' => ['synonyms' => ['1984' => ['nineteen eighty-four']]],
            'expected' => ['synonyms' => [1984 => ['nineteen eighty-four']]],
        ];
        yield 'a structured setting may defer to a SettingsProvider' => [
            'settings' => ['faceting' => ['_service' => '@App\\Faceting']],
            'expected' => ['faceting' => ['_service' => '@App\\Faceting']],
        ];
        yield 'so may pagination and typo tolerance' => [
            'settings' => ['pagination' => ['_service' => '@App\\Pagination'], 'typoTolerance' => ['_service' => '@App\\Typo']],
            'expected' => ['pagination' => ['_service' => '@App\\Pagination'], 'typoTolerance' => ['_service' => '@App\\Typo']],
        ];
    }

    /**
     * @return iterable<array{base: array<mixed>, override: array<mixed>, expected: array<mixed>}>
     */
    public static function dataTestSettingsAcrossConfigurationFragments(): iterable
    {
        yield 'a literal replaces the provider an earlier fragment gave' => [
            'base' => ['pagination' => ['_service' => '@App\\Pagination']],
            'override' => ['pagination' => ['maxTotalHits' => 10]],
            'expected' => ['pagination' => ['maxTotalHits' => 10]],
        ];
        yield 'the settings a later fragment leaves out are replaced too, not carried over' => [
            'base' => ['stopWords' => ['the']],
            'override' => ['pagination' => ['maxTotalHits' => 10]],
            'expected' => ['pagination' => ['maxTotalHits' => 10]],
        ];
    }

    /**
     * @param array<mixed> $settings
     *
     * @return array<mixed>
     */
    private static function configWithSettings(array $settings): array
    {
        return [
            'meilisearch' => [
                'indices' => [
                    [
                        'name' => 'items',
                        'class' => 'App\Entity\Post',
                        'settings' => $settings,
                    ],
                ],
            ],
        ];
    }

    /**
     * An index under a name rather than in a list. A prototyped array merges the elements that share
     * a key and appends the ones keyed by position, so only this form reaches the merge.
     *
     * @param array<mixed> $settings
     *
     * @return array<mixed>
     */
    private static function namedIndexWithSettings(array $settings): array
    {
        return [
            'indices' => [
                'items' => [
                    'name' => 'items',
                    'class' => 'App\Entity\Post',
                    'settings' => $settings,
                ],
            ],
        ];
    }

    /**
     * @return iterable<array{inputConfig: array<mixed>, expectedConfig: array<mixed>}>
     */
    public static function dataTestConfigurationTree(): iterable
    {
        yield 'test empty config for default value' => [
            'inputConfig' => [
                'meilisearch' => [],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => null,
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
                'indices' => [],
            ],
        ];

        yield 'simple config' => [
            'inputConfig' => [
                'meilisearch' => [
                    'url' => 'http://meilisearch:7700',
                    'prefix' => 'sf_',
                    'nbResults' => 40,
                    'batchSize' => 100,
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://meilisearch:7700',
                'api_key' => null,
                'prefix' => 'sf_',
                'nbResults' => 40,
                'batchSize' => 100,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
                'indices' => [],
            ],
        ];

        yield 'index config' => [
            'inputConfig' => [
                'meilisearch' => [
                    'prefix' => 'sf_',
                    'indices' => [
                        ['name' => 'posts', 'class' => 'App\Entity\Post', 'index_if' => null],
                        [
                            'name' => 'tags',
                            'class' => 'App\Entity\Tag',
                            'enable_serializer_groups' => true,
                            'index_if' => null,
                        ],
                    ],
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => 'sf_',
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
                'indices' => [
                    0 => [
                        'name' => 'posts',
                        'class' => 'App\Entity\Post',
                        'enable_serializer_groups' => false,
                        'serializer_groups' => ['searchable'],
                        'index_if' => null,
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                        'primary_key' => 'objectID',
                        'class_scoping' => null,
                    ],
                    1 => [
                        'name' => 'tags',
                        'class' => 'App\Entity\Tag',
                        'enable_serializer_groups' => true,
                        'serializer_groups' => ['searchable'],
                        'index_if' => null,
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                        'primary_key' => 'objectID',
                        'class_scoping' => null,
                    ],
                ],
            ],
        ];

        yield 'same index for multiple models' => [
            'inputConfig' => [
                'meilisearch' => [
                    'prefix' => 'sf_',
                    'indices' => [
                        [
                            'name' => 'items',
                            'class' => 'App\Entity\Post',
                            'enable_serializer_groups' => false,
                            'index_if' => null,
                            'settings' => [],
                        ],
                        [
                            'name' => 'items',
                            'class' => 'App\Entity\Tag',
                            'enable_serializer_groups' => false,
                            'index_if' => null,
                            'settings' => [],
                        ],
                    ],
                    'nbResults' => 20,
                    'batchSize' => 500,
                    'serializer' => 'serializer',
                    'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => 'sf_',
                'indices' => [
                    [
                        'name' => 'items',
                        'class' => 'App\Entity\Post',
                        'enable_serializer_groups' => false,
                        'serializer_groups' => ['searchable'],
                        'index_if' => null,
                        'settings' => [],
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                        'primary_key' => 'objectID',
                        'class_scoping' => null,
                    ],
                    [
                        'name' => 'items',
                        'class' => 'App\Entity\Tag',
                        'enable_serializer_groups' => false,
                        'serializer_groups' => ['searchable'],
                        'index_if' => null,
                        'settings' => [],
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                        'primary_key' => 'objectID',
                        'class_scoping' => null,
                    ],
                ],
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
            ],
        ];

        yield 'custom serializer groups' => [
            'inputConfig' => [
                'meilisearch' => [
                    'prefix' => 'sf_',
                    'indices' => [
                        [
                            'name' => 'items',
                            'class' => 'App\Entity\Post',
                            'enable_serializer_groups' => true,
                            'serializer_groups' => ['post.public', 'post.private'],
                            'index_if' => null,
                            'settings' => [],
                        ],
                    ],
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => 'sf_',
                'indices' => [
                    [
                        'name' => 'items',
                        'class' => 'App\Entity\Post',
                        'enable_serializer_groups' => true,
                        'serializer_groups' => ['post.public', 'post.private'],
                        'index_if' => null,
                        'settings' => [],
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                        'primary_key' => 'objectID',
                        'class_scoping' => null,
                    ],
                ],
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
            ],
        ];

        yield 'distinct attribute' => [
            'inputConfig' => [
                'meilisearch' => [
                    'prefix' => 'sf_',
                    'indices' => [
                        [
                            'name' => 'items',
                            'class' => 'App\Entity\Post',
                            'settings' => [
                                'distinctAttribute' => 'product_id',
                            ],
                        ],
                    ],
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => 'sf_',
                'indices' => [
                    [
                        'name' => 'items',
                        'class' => 'App\Entity\Post',
                        'enable_serializer_groups' => false,
                        'serializer_groups' => ['searchable'],
                        'index_if' => null,
                        'settings' => [
                            'distinctAttribute' => 'product_id',
                        ],
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                        'primary_key' => 'objectID',
                        'class_scoping' => null,
                    ],
                ],
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
            ],
        ];

        yield 'proximity precision' => [
            'inputConfig' => [
                'meilisearch' => [
                    'prefix' => 'sf_',
                    'indices' => [
                        [
                            'name' => 'items',
                            'class' => 'App\Entity\Post',
                            'settings' => [
                                'proximityPrecision' => 'byWord',
                            ],
                        ],
                    ],
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => 'sf_',
                'indices' => [
                    [
                        'name' => 'items',
                        'class' => 'App\Entity\Post',
                        'enable_serializer_groups' => false,
                        'serializer_groups' => ['searchable'],
                        'index_if' => null,
                        'settings' => [
                            'proximityPrecision' => 'byWord',
                        ],
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                        'primary_key' => 'objectID',
                        'class_scoping' => null,
                    ],
                ],
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
            ],
        ];

        yield 'custom http client' => [
            'inputConfig' => [
                'meilisearch' => [
                    'http_client' => 'acme.http_client',
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => null,
                'indices' => [],
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'acme.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
            ],
        ];

        yield 'custom primary key' => [
            'inputConfig' => [
                'meilisearch' => [
                    'prefix' => 'sf_',
                    'indices' => [
                        ['name' => 'posts', 'class' => 'App\Entity\Post', 'primary_key' => 'postId'],
                        ['name' => 'tags', 'class' => 'App\Entity\Tag', 'primary_key' => 'tagId'],
                    ],
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => 'sf_',
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
                'indices' => [
                    0 => [
                        'name' => 'posts',
                        'class' => 'App\Entity\Post',
                        'enable_serializer_groups' => false,
                        'serializer_groups' => ['searchable'],
                        'index_if' => null,
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                        'primary_key' => 'postId',
                        'class_scoping' => null,
                    ],
                    1 => [
                        'name' => 'tags',
                        'class' => 'App\Entity\Tag',
                        'enable_serializer_groups' => false,
                        'serializer_groups' => ['searchable'],
                        'index_if' => null,
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                        'primary_key' => 'tagId',
                        'class_scoping' => null,
                    ],
                ],
            ],
        ];

        yield 'custom id normalizer' => [
            'inputConfig' => [
                'meilisearch' => [
                    'prefix' => 'sf_',
                    'indices' => [
                        ['name' => 'posts', 'class' => 'App\Entity\Post', 'primary_key' => 'postId', 'id_normalizer' => 'acme.id_normalizer'],
                    ],
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => 'sf_',
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => false,
                    'bus' => null,
                ],
                'indices' => [
                    0 => [
                        'name' => 'posts',
                        'class' => 'App\Entity\Post',
                        'enable_serializer_groups' => false,
                        'serializer_groups' => ['searchable'],
                        'index_if' => null,
                        'type' => 'orm',
                        'data_provider' => null,
                        'id_normalizer' => 'acme.id_normalizer',
                        'primary_key' => 'postId',
                        'class_scoping' => null,
                    ],
                ],
            ],
        ];

        yield 'messenger enabled' => [
            'inputConfig' => [
                'meilisearch' => [
                    'messenger' => [
                        'enabled' => true,
                        'bus' => 'app.custom_bus',
                    ],
                ],
            ],
            'expectedConfig' => [
                'url' => 'http://localhost:7700',
                'api_key' => null,
                'prefix' => null,
                'nbResults' => 20,
                'batchSize' => 500,
                'serializer' => 'serializer',
                'doctrineSubscribedEvents' => ['postPersist', 'postUpdate', 'preRemove'],
                'http_client' => 'psr18.http_client',
                'attribute_paths' => [],
                'class_scoping' => [
                    'enabled' => false,
                    'attribute' => '_meilisearch_class',
                ],
                'messenger' => [
                    'enabled' => true,
                    'bus' => 'app.custom_bus',
                ],
                'indices' => [],
            ],
        ];
    }

    /**
     * @return iterable<array{value: mixed}>
     */
    public static function dataTestSettingsDynamicCheckerInvalid(): iterable
    {
        yield 'string is not acceptable' => [
            'value' => 'hello',
        ];
        yield 'int is not acceptable' => [
            'value' => 1,
        ];
        yield 'bool is not acceptable' => [
            'value' => true,
        ];
    }

    /**
     * @return iterable<array{value: mixed}>
     */
    public static function dataTestSettingsDynamicCheckerValid(): iterable
    {
        yield 'array is acceptable' => [
            'value' => [],
        ];
        yield 'null is acceptable' => [
            'value' => null,
        ];
    }

    protected function getConfiguration(): Configuration
    {
        return new Configuration();
    }
}
