<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Persistence\Doctrine;

use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class ReadRowTest extends TestCase
{
    public function testDatabaseRepresentationsAreDecodedWithoutCoercingInvalidTypes(): void
    {
        self::assertSame('recipe', ReadRow::string(['value' => 'recipe'], 'value'));
        self::assertNull(ReadRow::nullableString(['value' => null], 'value'));
        self::assertSame('recipe', ReadRow::nullableString(['value' => 'recipe'], 'value'));
        self::assertSame(0, ReadRow::integer(['value' => '0'], 'value', 0));
        self::assertSame(5, ReadRow::integer(['value' => 5], 'value', 1));
        self::assertSame(4.5, ReadRow::nullableFloat(['value' => '4.5000'], 'value'));
        self::assertSame(2.0, ReadRow::nullableFloat(['value' => 2], 'value'));
        self::assertNull(ReadRow::nullableFloat(['value' => null], 'value'));
        self::assertNull(ReadRow::nullableInteger(['value' => null], 'value', 0));
        self::assertSame(10, ReadRow::nullableInteger(['value' => '10'], 'value', 0));
        self::assertSame(0.5, ReadRow::float(['value' => '0.5'], 'value'));
        self::assertTrue(ReadRow::boolean(['value' => 't'], 'value'));
        self::assertFalse(ReadRow::boolean(['value' => 'f'], 'value'));
        self::assertFalse(ReadRow::boolean(['value' => false], 'value'));
    }

    #[DataProvider('invalidIntegerValues')]
    public function testInvalidIntegerValuesAreRejected(mixed $value): void
    {
        $this->expectException(UnexpectedValueException::class);
        ReadRow::integer(['value' => $value], 'value', 0);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidIntegerValues(): iterable
    {
        yield 'null' => [null];
        yield 'boolean' => [true];
        yield 'float' => [1.5];
        yield 'fraction string' => ['1.5'];
        yield 'negative' => [-1];
        yield 'overflow' => [(string) PHP_INT_MAX . '0'];
        yield 'non-number' => ['unknown'];
    }

    public function testMissingNullableColumnIsNotConfusedWithNull(): void
    {
        $this->expectException(UnexpectedValueException::class);
        ReadRow::nullableString([], 'value');
    }

    public function testNonStringColumnIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        ReadRow::string(['value' => 1], 'value');
    }

    public function testNonNullableFloatRejectsNull(): void
    {
        $this->expectException(UnexpectedValueException::class);
        ReadRow::float(['value' => null], 'value');
    }

    public function testAmbiguousBooleanIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        ReadRow::boolean(['value' => 'unknown'], 'value');
    }

    public function testNonFiniteFloatIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        ReadRow::nullableFloat(['value' => '1e999'], 'value');
    }
}
