<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Domain\Model;

use App\Recipe\Domain\Model\Slug;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SlugTest extends TestCase
{
    public function testAcceptsCanonicalSlug(): void
    {
        self::assertSame('tortilla-de-patata', Slug::fromString('tortilla-de-patata')->value());
    }

    public function testRejectsInvalidSlug(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Slug::fromString('Tortilla de patata');
    }
}
