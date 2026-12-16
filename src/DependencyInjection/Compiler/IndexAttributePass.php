<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\DependencyInjection\Compiler;

use Meilisearch\Bundle\Attribute\Index;
use Meilisearch\Bundle\DataProvider\OrmEntityProvider;
use Meilisearch\Bundle\DependencyInjection\Configuration;
use Meilisearch\Bundle\DependencyInjection\MeilisearchExtension;
use Meilisearch\Bundle\Model\Aggregator;
use Meilisearch\Bundle\SearchableObject;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Resource\DirectoryResource;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Collects the classes marked with {@see Index} into `meilisearch.indices`.
 *
 * Two routes, because resource tags are not available on every supported Symfony:
 *
 * - **resource tags**, where the bundle registers the attribute for autoconfiguration and this reads
 *   back what the container tagged. Both calls are guarded, so this route is simply skipped where the
 *   container does not offer it.
 * - **configured paths**, scanned here at container build. This works everywhere, and is also the
 *   explicit route for classes the container never sees at all.
 *
 * Both run: a class found twice is collected once.
 */
final class IndexAttributePass implements CompilerPassInterface
{
    public const TAG = 'meilisearch.index';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('meilisearch.manager')) {
            return;
        }

        $manager = $container->getDefinition('meilisearch.manager');
        $config = $manager->getArgument(4);

        if (!\is_array($config)) {
            return;
        }

        $declared = $this->declaredIndices($container, $config);

        if ([] === $declared) {
            return;
        }

        $targets = self::targets($config, $declared);
        $existing = $this->classesAlreadyConfigured($config);
        $config['indices'] = $this->merge($config, $declared, $targets);
        MeilisearchExtension::shareClassScopingFilterability($config);
        $this->registerDataProviders($container, $config, $existing);

        $manager->replaceArgument(4, $config);
        $container->getDefinition('meilisearch.service')->replaceArgument(2, $config);
    }

    /**
     * Every declaration, in one order: the classes sorted, and each class's attributes in the order
     * they are written. A class declaring several indices appears once per declaration, which is
     * what keeps them distinct - keying by class would collapse them.
     *
     * @param array<mixed> $config
     *
     * @return list<array{class-string, Index}>
     */
    private function declaredIndices(ContainerBuilder $container, array $config): array
    {
        $found = [];

        // @phpstan-ignore function.alreadyNarrowedType (not every supported Symfony has resource tags)
        if (method_exists($container, 'findTaggedResourceIds')) {
            foreach ($container->findTaggedResourceIds(self::TAG, false) as $id => $tags) {
                $class = $container->hasDefinition($id) ? ($container->getDefinition($id)->getClass() ?? $id) : $id;

                if (class_exists($class)) {
                    $found[$class] = true;
                }
            }
        }

        foreach ($config['attribute_paths'] ?? [] as $path) {
            foreach ($this->scan($container, $path) as $class) {
                $found[$class] = true;
            }
        }

        $declared = [];
        $classes = array_keys($found);
        // Sorted, because the order of these entries decides which declaration a shared index takes
        // a setting from, and a directory iterator's order is the filesystem's, not the author's.
        sort($classes);

        foreach ($classes as $class) {
            foreach ((new \ReflectionClass($class))->getAttributes(Index::class) as $attribute) {
                $declared[] = [$class, $attribute->newInstance()];
            }
        }

        return $declared;
    }

    /**
     * The entry each declaration belongs to: the name it carries, and the key of the `indices`
     * entry it joins, or null for one it adds.
     *
     * Resolved against the entries CONFIGURED, never against the ones the merge appends as it
     * goes: a declaration naming no index would otherwise join the entry the declaration beside
     * it had just added, and the two would collapse into one.
     *
     * @param array<mixed>                     $config
     * @param list<array{class-string, Index}> $declared
     *
     * @return list<array{string, array-key|null}>
     */
    private static function targets(array $config, array $declared): array
    {
        $indices = $config['indices'];
        $targets = [];
        $taken = [];

        foreach ($declared as [$class, $attribute]) {
            $matches = [];

            foreach ($indices as $key => $indice) {
                if (($indice['class'] ?? null) !== $class) {
                    continue;
                }

                // Naming no index means "the entry this class already has", whatever it is called;
                // matching on the short-name default instead would add a second index beside it.
                // Naming one means that entry, so the name to compare is the attribute's own.
                if (null === $attribute->name || ($indice['name'] ?? null) === $attribute->name) {
                    $matches[] = $key;
                }
            }

            if (\count($matches) > 1) {
                throw new InvalidArgumentException(\sprintf('The class "%s" is configured as more than one index, so #[Index] cannot tell which one it declares. Give the attribute the name of the index it belongs to.', $class));
            }

            $existing = $matches[0] ?? null;
            // Naming no index keeps the name of the entry it joined; the short name is only the
            // default for a class no entry configures.
            $name = $attribute->name
                ?? (null !== $existing ? ($indices[$existing]['name'] ?? null) : null)
                ?? strtolower((new \ReflectionClass($class))->getShortName());

            // `settings` is replaced whole, so a declaration a second one took the place of would
            // lose a whole settings array rather than a key of one.
            if (isset($taken[$class][$name])) {
                throw new InvalidArgumentException(\sprintf('The class "%s" declares the index "%s" more than once, so one of the declarations would be lost. Two #[Index] attributes on one class must name two different indices; the one naming none takes the short class name, lowercased.', $class, $name));
            }

            $taken[$class][$name] = true;
            $targets[] = [$name, $existing];
        }

        return $targets;
    }

    /**
     * The directory is tracked as a container resource, so adding or changing a class in it
     * rebuilds the container rather than leaving a stale index list behind.
     *
     * @return list<class-string>
     */
    private function scan(ContainerBuilder $container, string $path): array
    {
        $path = $container->getParameterBag()->resolveValue($path);

        if (!is_dir($path)) {
            throw new InvalidArgumentException(\sprintf('The "meilisearch.attribute_paths" entry "%s" is not a directory.', $path));
        }

        $container->addResource(new DirectoryResource($path, '/\.php$/'));

        $classes = [];
        $files = new \RegexIterator(
            new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)),
            '/\.php$/',
        );

        foreach ($files as $file) {
            $declared = self::classesOf((string) $file);
            $loaded = [];

            foreach ($declared as $class) {
                // Autoloading can fail on a class whose optional parent is not installed, and a
                // compiler pass must not take the build down for a file it merely walked past.
                // The failure is logged rather than swallowed: a class carrying the attribute
                // loses its index here, and the compiler log is where that is visible.
                try {
                    if (class_exists($class)) {
                        $loaded[$class] = true;
                        $classes[] = $class;
                    }
                } catch (\Throwable $e) {
                    // AND NOTHING ELSE FROM THIS FILE IS AUTOLOADED. The include that failed got
                    // as far as declaring the names ahead of the one that broke, so autoloading a
                    // later name includes the same file a second time and PHP exits on
                    // `Cannot redeclare class ...` - a fatal error, which this `catch` cannot
                    // reach. The loop below collects whatever the partial include did declare.
                    //
                    // IT NAMES THE FILE AND THE NAME BEING AUTOLOADED, which is not necessarily
                    // the broken one: where a file declares several names, it is a later one's
                    // missing parent that raises. The raised message names the missing symbol,
                    // which is what a reader needs to find it.
                    $container->log($this, \sprintf('Stopped loading "%s" after autoloading "%s" raised: %s', $file, $class, $e->getMessage()));

                    break;
                }
            }

            // Only one of the names a file declares resolves to that file through PSR-4, and
            // loading it declares the rest: a name that did not resolve on its own is here once
            // a sibling has brought the file in. It is also what collects the names a partial
            // include declared before it failed, which is why it must not autoload.
            foreach ($declared as $class) {
                if (!isset($loaded[$class]) && class_exists($class, false)) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }

    /**
     * The fully qualified names a PHP file declares, read from its tokens: the file itself is never
     * included, so a file holding no class the bundle wants is never executed.
     *
     * @return list<class-string>
     */
    private static function classesOf(string $file): array
    {
        $tokens = token_get_all((string) file_get_contents($file));
        $namespace = '';
        $count = \count($tokens);
        $classes = [];

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];

            if (!\is_array($token)) {
                continue;
            }

            if (\T_NAMESPACE === $token[0]) {
                $namespace = '';

                for ($j = $i + 1; $j < $count; ++$j) {
                    if (\is_string($tokens[$j]) && (';' === $tokens[$j] || '{' === $tokens[$j])) {
                        break;
                    }

                    if (\is_array($tokens[$j]) && \in_array($tokens[$j][0], [\T_STRING, \T_NAME_QUALIFIED], true)) {
                        $namespace .= $tokens[$j][1];
                    }
                }
            }

            // `Foo::class`, `new class` and the named argument `class:` all emit T_CLASS, so most
            // of them are not declarations. A declaration is the only place the keyword is
            // followed straight away by the name, which is what this requires.
            if (\T_CLASS === $token[0]) {
                if (!self::isClassKeywordOfADeclaration($tokens, $i)) {
                    continue;
                }

                for ($j = $i + 1; $j < $count; ++$j) {
                    if (\is_array($tokens[$j]) && \in_array($tokens[$j][0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT, \T_ATTRIBUTE], true)) {
                        continue;
                    }

                    if (!\is_array($tokens[$j]) || \T_STRING !== $tokens[$j][0]) {
                        break;
                    }

                    /** @var class-string $name */
                    $name = '' === $namespace ? $tokens[$j][1] : $namespace.'\\'.$tokens[$j][1];
                    $classes[] = $name;

                    break;
                }
            }
        }

        return $classes;
    }

    /**
     * @param array<mixed> $entry
     *
     * @return array<mixed>
     */
    private static function validated(array $entry, string $class): array
    {
        try {
            $processed = (new Processor())->processConfiguration(new Configuration(), [['indices' => [$entry]]]);
        } catch (InvalidConfigurationException $e) {
            throw new InvalidArgumentException(\sprintf('The #[Index] attribute on "%s" is not valid: %s', $class, $e->getMessage()), 0, $e);
        }

        return $processed['indices'][0];
    }

    /**
     * An attribute holds literals, so it cannot carry the service reference the YAML `_service`
     * escape resolves - the array would reach the engine as it stands.
     *
     * @param array<mixed> $settings
     */
    private static function rejectServiceReferences(array $settings, string $class): void
    {
        foreach ($settings as $key => $value) {
            if ('_service' === $key) {
                throw new InvalidArgumentException(\sprintf('The #[Index] attribute on "%s" cannot use the "_service" setting. Configure that index in YAML instead.', $class));
            }

            if (\is_array($value)) {
                self::rejectServiceReferences($value, $class);
            }
        }
    }

    /**
     * The classes the extension has already registered a provider for, by index name.
     *
     * @param array<mixed> $config
     *
     * @return array<string, true>
     */
    private function classesAlreadyConfigured(array $config): array
    {
        $seen = [];

        foreach ($config['indices'] as $indice) {
            $seen[$indice['name'].'|'.$indice['class']] = true;
        }

        return $seen;
    }

    /**
     * An index the extension never saw has no data provider: `registerDataProviders()` runs while
     * the extension loads, over the entries configured then. Without this, indexing a class that
     * declares itself only by attribute fails for want of a provider.
     *
     * @param array<mixed>        $config
     * @param array<string, true> $existing
     */
    private function registerDataProviders(ContainerBuilder $container, array $config, array $existing): void
    {
        $doctrineEnabled = $container->hasParameter('kernel.bundles')
            && \array_key_exists('DoctrineBundle', (array) $container->getParameter('kernel.bundles'));

        foreach ($config['indices'] as $indice) {
            if (isset($existing[$indice['name'].'|'.$indice['class']])
                || 'orm' !== ($indice['type'] ?? 'orm')
                || null !== ($indice['data_provider'] ?? null)
            ) {
                continue;
            }

            // The same signal, and the same message, the extension uses for a YAML entry.
            if (!$doctrineEnabled) {
                throw new \LogicException(\sprintf('Cannot use "ORM" type for index "%s" because `doctrine/doctrine-bundle` bundle is not installed.', $indice['name']));
            }

            $classes = is_subclass_of($indice['class'], Aggregator::class)
                ? $indice['class']::getEntities()
                : [$indice['class']];

            foreach ($classes as $class) {
                $this->registerOrmProvider($container, $indice['name'], $class, $indice['id_normalizer']);
            }
        }
    }

    private function registerOrmProvider(ContainerBuilder $container, string $indexName, string $class, string $idNormalizer): void
    {
        $definitionId = \sprintf('meilisearch.data_provider.%s_%s', $indexName, hash('xxh32', $class));

        if ($container->hasDefinition($definitionId)) {
            return;
        }

        $definition = new Definition(OrmEntityProvider::class, [
            new Reference('doctrine'),
            new Reference($idNormalizer),
            $class,
        ]);

        $definition->addTag('meilisearch.data_provider', ['index' => $indexName, 'class' => $class]);
        // The definition is not autoconfigured, so the tag is set here.
        $definition->addTag('kernel.reset', ['method' => 'reset']);

        $container->setDefinition($definitionId, $definition);
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function isClassKeywordOfADeclaration(array $tokens, int $at): bool
    {
        for ($i = $at - 1; $i >= 0; --$i) {
            $token = $tokens[$i];

            if (\is_array($token) && \in_array($token[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }

            if (\is_array($token) && \in_array($token[0], [\T_DOUBLE_COLON, \T_NEW], true)) {
                return false;
            }

            return true;
        }

        return true;
    }

    /**
     * The attribute is a fragment of its own entry, so it overrides the YAML entry for the same
     * class the way a later fragment does: each value it carries replaces the one below it, and
     * `settings` is replaced WHOLE rather than merged per key - the rule `performNoDeepMerging()`
     * already gives that node.
     *
     * Nothing here changes how several entries of ONE index behave; that is a separate question.
     *
     * @param array<mixed>                        $config
     * @param list<array{class-string, Index}>    $declared
     * @param list<array{string, array-key|null}> $targets
     *
     * @return array<mixed>
     */
    private function merge(array $config, array $declared, array $targets): array
    {
        $indices = $config['indices'];

        foreach ($declared as $i => [$class, $attribute]) {
            [$name, $existing] = $targets[$i];

            $entry = null !== $existing ? $indices[$existing] : [
                'name' => $name,
                'class' => $class,
                'type' => 'orm',
                'primary_key' => 'objectID',
                'data_provider' => null,
                'id_normalizer' => 'meilisearch.identifier.default_id_normalizer',
                'enable_serializer_groups' => false,
                'serializer_groups' => [SearchableObject::NORMALIZATION_GROUP],
                'index_if' => null,
                'class_scoping' => null,
                'settings' => [],
            ];

            $contribution = ['name' => $name, 'class' => $class];

            if (null !== $attribute->primaryKey) {
                $contribution['primary_key'] = $attribute->primaryKey;
            }

            if (null !== $attribute->indexIf) {
                $contribution['index_if'] = $attribute->indexIf;
            }

            if (null !== $attribute->classScoping) {
                $contribution['class_scoping'] = $attribute->classScoping;
            }

            // Naming groups is what asks for them: `MeilisearchManager` reads them only when
            // `enable_serializer_groups` is on, so setting one without the other does nothing.
            if (null !== $attribute->serializerGroups) {
                $contribution['serializer_groups'] = $attribute->serializerGroups;
                $contribution['enable_serializer_groups'] = true;
            }

            if (null !== $attribute->settings) {
                self::rejectServiceReferences($attribute->settings, $class);
                $contribution['settings'] = $attribute->settings;
            }

            // The same tree the YAML goes through, so a typo or a bad value is a build error for
            // both sources rather than a failure at `meilisearch:create`. It drops nulls too.
            $validated = self::validated($contribution, $class);

            foreach (array_keys($contribution) as $key) {
                $entry[$key] = $validated[$key];
            }

            $entry['prefixed_name'] = ($config['prefix'] ?? '').$name;
            $entry['class_scoping_attribute'] = true === ($entry['class_scoping'] ?? $config['class_scoping']['enabled'] ?? false)
                ? ($config['class_scoping']['attribute'] ?? null)
                : null;

            if (null === $existing) {
                $indices[] = $entry;
            } else {
                $indices[$existing] = $entry;
            }
        }

        return $indices;
    }
}
