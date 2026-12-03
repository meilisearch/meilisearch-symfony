<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Tests\Entity;

/**
 * An index may be configured for an interface, so a document has to carry the interfaces its
 * class implements as well as the classes it extends.
 */
interface Publishable
{
}
