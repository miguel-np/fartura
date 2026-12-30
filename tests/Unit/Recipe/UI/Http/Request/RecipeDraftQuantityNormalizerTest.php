<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\UI\Http\Request;

use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\UI\Http\Request\RecipeDraftFormNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecipeDraftQuantityNormalizerTest extends TestCase
{
    /** @return iterable<array{string,string}> */
    public static function validQuantities(): iterable
    {
        yield ['1,5', '1.5'];
        yield ['2.75', '2.75'];
        yield ['0,000', '0.000'];
        yield ['999999999,999', '999999999.999'];
        yield [' 0,125 ', '0.125'];
        yield ['', ''];
    }

    #[DataProvider('validQuantities')]
    public function testAcceptsLocalDecimalWithoutRounding(string $submitted, string $canonical): void
    {
        $result = (new RecipeDraftFormNormalizer())->normalize(['title' => 'Sintética', 'ingredients' => [['reference' => 'harina', 'quantity' => $submitted, 'unit' => 'kg']]]);
        self::assertTrue($result['valid']);
        self::assertSame([], $result['quantityErrors']);
        self::assertSame($canonical, $result['payload']['ingredients'][0]['quantity']);
    }

    /** @return iterable<array{string}> */
    public static function invalidQuantities(): iterable
    {
        foreach (['-1', '1,2345', '1.2,3', '1,2,3', '1000000000,0', '01,2', '1e3', '1 000,5', '1/2'] as $quantity) {
            yield [$quantity];
        }
    }

    #[DataProvider('invalidQuantities')]
    public function testInvalidQuantityRetainsTextAndMarksTheRenderedRow(string $submitted): void
    {
        $result = (new RecipeDraftFormNormalizer())->normalize(['title' => 'Sintética', 'ingredients' => [[], ['reference' => 'sal', 'quantity' => '2,5'], ['reference' => 'harina', 'quantity' => $submitted, 'unit' => 'kg']]]);
        self::assertFalse($result['valid']);
        self::assertSame([1], $result['quantityErrors']);
        self::assertSame('2.5', $result['payload']['ingredients'][0]['quantity']);
        self::assertSame($submitted, $result['payload']['ingredients'][1]['quantity']);
    }

    public function testCanonicalDomainStillRejectsCommaOutsideTheHtmlBoundary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RecipeIngredient('harina', '1,5', 'kg', null, 1, false);
    }
}
