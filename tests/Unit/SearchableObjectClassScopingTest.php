<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit;

use Meilisearch\Bundle\SearchableObject;
use Meilisearch\Bundle\Tests\Entity\Article;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class SearchableObjectClassScopingTest extends TestCase
{
    public function testTheClassHierarchyIsAddedUnderTheConfiguredAttribute(): void
    {
        $document = $this->document(['title' => 'A searchable article'], '_meilisearch_class');

        self::assertSame([
            'title' => 'A searchable article',
            '_meilisearch_class' => ['App\Entity\Article', 'App\Entity\ContentItem'],
        ], $document);
    }

    public function testAnUnscopedIndexAddsNothing(): void
    {
        self::assertSame(['title' => 'A searchable article'], $this->document(['title' => 'A searchable article'], null));
    }

    public function testAnObjectThatNormalizesToNothingStaysEmpty(): void
    {
        // An empty array is how a normalizer says "do not index this one", so the engine skips
        // the document. Stamping the class on it would index an otherwise empty document.
        self::assertSame([], $this->document([], '_meilisearch_class'));
    }

    /**
     * @param array<string, mixed>  $normalized
     * @param non-empty-string|null $classAttribute
     *
     * @return array<string, mixed>
     */
    private function document(array $normalized, ?string $classAttribute): array
    {
        $normalizer = $this->createStub(NormalizerInterface::class);
        $normalizer->method('normalize')->willReturn($normalized);

        return (new SearchableObject(
            'app_content',
            'id',
            new Article('A searchable article'),
            1,
            $normalizer,
            [],
            $classAttribute,
            ['App\Entity\Article', 'App\Entity\ContentItem'],
        ))->getSearchableArray();
    }
}
