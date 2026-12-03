<?php

declare(strict_types=1);

namespace Meilisearch\Bundle;

use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizableInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class SearchableObject
{
    public const NORMALIZATION_FORMAT = 'searchableArray';
    public const NORMALIZATION_GROUP = 'searchable';

    /**
     * @var array<mixed>
     */
    private array $normalizationContext;

    /**
     * @param non-empty-string      $indexUid
     * @param non-empty-string      $primaryKey
     * @param array<mixed>          $normalizationContext
     * @param non-empty-string|null $classAttribute       attribute holding $classNames, or null when the index is not class scoped
     * @param list<string>          $classNames           the indexed object's class hierarchy, nearest first
     */
    public function __construct(
        private readonly string $indexUid,
        private readonly string $primaryKey,
        private readonly object $object,
        private readonly \Stringable|string|int $identifier,
        private readonly NormalizerInterface $normalizer,
        array $normalizationContext = [],
        private readonly ?string $classAttribute = null,
        private readonly array $classNames = [],
    ) {
        $this->normalizationContext = array_merge($normalizationContext, ['meilisearch' => true]);
    }

    /**
     * @return non-empty-string
     */
    public function getIndexUid(): string
    {
        return $this->indexUid;
    }

    /**
     * @return non-empty-string
     */
    public function getPrimaryKey(): string
    {
        return $this->primaryKey;
    }

    public function getIdentifier(): \Stringable|string|int
    {
        return $this->identifier;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ExceptionInterface
     */
    public function getSearchableArray(): array
    {
        $context = $this->normalizationContext;

        if (Kernel::VERSION_ID >= 70100) {
            $context[DateTimeNormalizer::FORMAT_KEY] = 'U';
            $context[DateTimeNormalizer::CAST_KEY] = 'int';
        }

        if ($this->object instanceof NormalizableInterface) {
            $normalized = $this->object->normalize($this->normalizer, self::NORMALIZATION_FORMAT, $context);
        } else {
            /** @var array<string, mixed> $normalized */
            $normalized = $this->normalizer->normalize($this->object, self::NORMALIZATION_FORMAT, $context);
        }

        // An empty array means "do not index this object", so it must stay empty.
        if (null !== $this->classAttribute && [] !== $normalized) {
            $normalized[$this->classAttribute] = $this->classNames;
        }

        return $normalized;
    }
}
