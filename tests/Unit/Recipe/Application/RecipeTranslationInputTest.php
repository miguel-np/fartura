<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Application;

use App\Recipe\Application\RecipeTranslationInput;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecipeTranslationInputTest extends TestCase
{
    public function testValidTextPreservesOrderAndOptionalNulls(): void
    {
        $input = RecipeTranslationInput::fromArray([
            'title' => ' Receitas ', 'description' => ' ',
            'ingredients' => [['reference' => ' fariña ', 'preparation' => null], ['reference' => 'sal', 'preparation' => ' mesturado ']],
            'steps' => [['instruction' => ' Cociñar. ']],
        ]);
        self::assertSame('Receitas', $input->title);
        self::assertNull($input->description);
        self::assertSame([['reference' => 'fariña', 'preparation' => null], ['reference' => 'sal', 'preparation' => 'mesturado']], $input->ingredients);
        self::assertSame([['instruction' => 'Cociñar.']], $input->steps);
    }

    /** @param array<array-key, mixed> $payload */
    #[DataProvider('invalidInput')]
    public function testInvalidShapeOrTextIsRejected(array $payload): void
    {
        $this->expectException(InvalidArgumentException::class);
        RecipeTranslationInput::fromArray($payload);
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function invalidInput(): iterable
    {
        yield 'non-string title' => [['title' => 17]];
        yield 'long title' => [['title' => str_repeat('á', 181)]];
        yield 'unnamed root field' => [['title' => 'Correct', 0 => 'extra']];
        yield 'misindexed ingredients' => [['title' => 'Correct', 'ingredients' => [1 => ['reference' => 'sal']]]];
        yield 'array reference' => [['title' => 'Correct', 'ingredients' => [['reference' => ['x']]]]];
        yield 'numeric step' => [['title' => 'Correct', 'steps' => [['instruction' => 17]]]];
        yield 'missing required text' => [['title' => 'Correct', 'steps' => [['instruction' => ' ']]]];
    }
}
