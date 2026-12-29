<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine;

use UnexpectedValueException;

final class ReadRow
{
    private function __construct() {}

    /** @param array<string, mixed> $row */
    public static function string(array $row, string $key): string
    {
        $value = self::value($row, $key);
        if (!is_string($value)) {
            throw self::invalid($key);
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    public static function nullableString(array $row, string $key): ?string
    {
        return null === self::value($row, $key) ? null : self::string($row, $key);
    }

    /** @param array<string, mixed> $row */
    public static function integer(array $row, string $key, int $minimum = PHP_INT_MIN): int
    {
        $value = self::value($row, $key);
        if (!is_int($value) && !is_string($value)) {
            throw self::invalid($key);
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
        if (false === $integer) {
            throw self::invalid($key);
        }

        return $integer;
    }

    /** @param array<string, mixed> $row */
    public static function nullableInteger(array $row, string $key, int $minimum = PHP_INT_MIN): ?int
    {
        return null === self::value($row, $key) ? null : self::integer($row, $key, $minimum);
    }

    /** @param array<string, mixed> $row */
    public static function float(array $row, string $key): float
    {
        return self::nullableFloat($row, $key) ?? throw self::invalid($key);
    }

    /** @param array<string, mixed> $row */
    public static function boolean(array $row, string $key): bool
    {
        return match (self::value($row, $key)) {
            true, 1, '1', 't', 'true' => true,
            false, 0, '0', 'f', 'false' => false,
            default => throw self::invalid($key),
        };
    }

    /** @param array<string, mixed> $row */
    public static function nullableFloat(array $row, string $key): ?float
    {
        $value = self::value($row, $key);
        if (null === $value) {
            return null;
        }
        if (!(is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))) {
            throw self::invalid($key);
        }

        $number = (float) $value;
        if (!is_finite($number)) {
            throw self::invalid($key);
        }

        return $number;
    }

    /** @param array<string, mixed> $row */
    private static function value(array $row, string $key): mixed
    {
        if (!array_key_exists($key, $row)) {
            throw self::invalid($key);
        }

        return $row[$key];
    }

    private static function invalid(string $key): UnexpectedValueException
    {
        return new UnexpectedValueException(sprintf('Invalid result column "%s".', $key));
    }
}
