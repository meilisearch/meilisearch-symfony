<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Unit\Messenger;

use Meilisearch\Bundle\Messenger\IndexSearchablesMessage;
use Meilisearch\Bundle\Tests\Entity\Post;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;

final class IndexSearchablesMessageTest extends TestCase
{
    public function testAPersistDoesNotAskForRemovalAndAnUpdateDoes(): void
    {
        self::assertFalse((new IndexSearchablesMessage(['posts' => [Post::class => [12]]]))->getRemoveUnindexable());
        self::assertTrue((new IndexSearchablesMessage(['posts' => [Post::class => [12]]], true))->getRemoveUnindexable());
    }

    /**
     * A message queued before the flag existed is unserialized from a payload that has no value
     * for it. Reading it must give the behaviour the message was queued with, not a "must not be
     * accessed before initialization" error in the handler.
     */
    public function testAMessageQueuedBeforeTheFlagExistedDoesNotAskForRemoval(): void
    {
        $class = IndexSearchablesMessage::class;
        $property = "\0".$class."\0identifiersByIndex";

        // What Messenger's PHP serializer wrote when the class had the one property.
        $payload = \sprintf(
            'O:%d:"%s":1:{s:%d:"%s";%s}',
            \strlen($class),
            $class,
            \strlen($property),
            $property,
            serialize(['posts' => [Post::class => [12]]]),
        );

        $message = unserialize($payload);

        self::assertInstanceOf(IndexSearchablesMessage::class, $message);
        self::assertSame(['posts' => [Post::class => [12]]], $message->getIdentifiersByIndex());
        self::assertFalse($message->getRemoveUnindexable());
    }

    /**
     * A transport configured with Messenger's Symfony serializer normalizes the message through
     * `ObjectNormalizer`. Up to symfony/serializer 8.0 it reads a private property through a
     * prefixed accessor and no other name, so a flag it cannot see is left out of the payload
     * and the handler indexes an entity that should have been removed, leaving a stale document.
     *
     * Symfony 8.1 also maps an accessor named exactly after its property, so this arm only tells
     * the two names apart up to 8.0 - which is every leg of the test matrix, but not a local run
     * on a newer Symfony.
     */
    public function testTheFlagSurvivesASymfonySerializerRoundTrip(): void
    {
        self::assertTrue($this->roundTrip(true)->getRemoveUnindexable());
        self::assertFalse($this->roundTrip(false)->getRemoveUnindexable());
    }

    /**
     * A payload written before the flag existed carries no value for it, and the constructor
     * default is what the message was queued with.
     */
    public function testAPayloadWithoutTheFlagDecodesWithoutRemoval(): void
    {
        $serializer = Serializer::create();

        $message = $serializer->decode([
            'body' => json_encode(['identifiersByIndex' => ['posts' => [Post::class => [12]]]], \JSON_THROW_ON_ERROR),
            'headers' => ['type' => IndexSearchablesMessage::class, 'Content-Type' => 'application/json'],
        ])->getMessage();

        self::assertInstanceOf(IndexSearchablesMessage::class, $message);
        self::assertFalse($message->getRemoveUnindexable());
    }

    private function roundTrip(bool $removeUnindexable): IndexSearchablesMessage
    {
        $serializer = Serializer::create();

        $encoded = $serializer->encode(new Envelope(
            new IndexSearchablesMessage(['posts' => [Post::class => [12]]], $removeUnindexable),
        ));

        $body = json_decode($encoded['body'], true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($body);
        self::assertArrayHasKey('removeUnindexable', $body, 'the flag never reached the payload, so the transport cannot carry it');

        $message = $serializer->decode($encoded)->getMessage();

        self::assertInstanceOf(IndexSearchablesMessage::class, $message);
        self::assertSame(['posts' => [Post::class => [12]]], $message->getIdentifiersByIndex());

        return $message;
    }
}
