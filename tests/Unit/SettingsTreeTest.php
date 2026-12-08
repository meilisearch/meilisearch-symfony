<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit;

use Meilisearch\Bundle\DependencyInjection\Configuration;
use Meilisearch\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The settings tree is a hand-written copy of what meilisearch-php can update. These arms are what
 * makes the copy fail loudly instead of drifting: a setting added to the client, or one removed from
 * it, names itself here rather than surfacing as a rejected configuration key in an application.
 */
final class SettingsTreeTest extends TestCase
{
    public function testEverySettingTheClientCanUpdateIsDeclared(): void
    {
        $missing = array_values(array_diff(self::clientSettings(), self::declaredSettings()));

        self::assertSame([], $missing, \sprintf(
            'meilisearch-php can update "%s", which the settings tree does not declare. Add it to Configuration::settingsNode().',
            implode('", "', $missing)
        ));
    }

    public function testEveryDeclaredSettingIsOneTheClientCanUpdate(): void
    {
        $unknown = array_values(array_diff(self::declaredSettings(), self::clientSettings()));

        self::assertSame([], $unknown, \sprintf(
            'The settings tree declares "%s", which meilisearch-php cannot update. SettingsUpdater would refuse it at runtime.',
            implode('", "', $unknown)
        ));
    }

    /**
     * @return list<string>
     */
    private static function clientSettings(): array
    {
        $endpoint = (new Client('http://meilisearch.test', 'masterKey', new Psr18Client(new MockHttpClient(
            static fn (): MockResponse => throw new \LogicException('deriving the setting names sent a request')
        ))))->index('_');

        // The class an index endpoint is moved between the supported clients - Indexes on 1.16,
        // Index on 2.0 - so the settings are read off the object the client returns, and the trait
        // carrying them is found by a method it must have rather than by its name. updateSettings()
        // is not among them: it is declared by the endpoint itself and writes the whole object.
        foreach ((new \ReflectionObject($endpoint))->getTraits() as $trait) {
            if (!$trait->hasMethod('updateStopWords')) {
                continue;
            }

            $settings = [];

            foreach ($trait->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $name = $method->getName();

                if (str_starts_with($name, 'update')) {
                    $settings[] = lcfirst(substr($name, 6));
                }
            }

            sort($settings);

            return $settings;
        }

        self::fail(\sprintf(
            'No trait of %s declares updateStopWords(). meilisearch-php moved its settings methods, so this guard has to be revisited.',
            $endpoint::class
        ));
    }

    /**
     * @return list<string>
     */
    private static function declaredSettings(): array
    {
        $tree = (new Configuration())->getConfigTreeBuilder()->buildTree();
        self::assertInstanceOf(ArrayNode::class, $tree);

        $indices = $tree->getChildren()['indices'];
        self::assertInstanceOf(PrototypedArrayNode::class, $indices);

        $index = $indices->getPrototype();
        self::assertInstanceOf(ArrayNode::class, $index);

        $settings = $index->getChildren()['settings'];
        self::assertInstanceOf(ArrayNode::class, $settings);

        $declared = array_keys($settings->getChildren());
        sort($declared);

        return $declared;
    }
}
