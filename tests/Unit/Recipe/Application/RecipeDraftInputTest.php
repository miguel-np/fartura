<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Application;

use App\Recipe\Application\RecipeDraftInput;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecipeDraftInputTest extends TestCase
{
    public function testValidZeroAndOptionalValuesAreNotConfusedWithMissingValues(): void
    {
        $input = RecipeDraftInput::fromArray([
            'title' => ' Receta ',
            'prepMinutes' => 0,
            'ingredients' => [['reference' => 'harina', 'quantity' => 0, 'optional' => false]],
            'steps' => [['instruction' => 'Preparar.', 'durationSeconds' => 0, 'temperatureCelsius' => -20]],
        ]);
        self::assertSame('Receta', $input->title);
        self::assertSame(0, $input->prepMinutes);
        self::assertNull($input->cookMinutes);
        self::assertSame('0', $input->ingredients[0]['quantity']);
        self::assertFalse($input->ingredients[0]['optional']);
        self::assertSame(0, $input->steps[0]['durationSeconds']);
        self::assertSame(-20, $input->steps[0]['temperatureCelsius']);
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('malformedPayloads')]
    public function testMalformedInputFailsClosed(array $payload): void
    {
        $this->expectException(InvalidArgumentException::class);
        RecipeDraftInput::fromArray($payload);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedPayloads(): iterable
    {
        yield 'non-integer time' => [['title' => 'A', 'prepMinutes' => 'many']];
        yield 'overflow' => [['title' => 'A', 'prepMinutes' => PHP_INT_MAX]];
        yield 'zero servings' => [['title' => 'A', 'servings' => 0]];
        yield 'array title' => [['title' => ['A']]];
        yield 'associative ingredient list' => [['title' => 'A', 'ingredients' => ['first' => ['reference' => 'harina']]]];
        yield 'invalid optional flag' => [['title' => 'A', 'ingredients' => [['reference' => 'harina', 'optional' => 'false']]]];
        yield 'temperature out of range' => [['title' => 'A', 'steps' => [['instruction' => 'Preparar.', 'temperatureCelsius' => 401]]]];
    }
}
