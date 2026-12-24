<?php

namespace App\Catalog;

use InvalidArgumentException;

final class Quantity
{
    public static function normalize(string|int|float $value): string
    {
        if (! is_numeric($value)) {
            throw new InvalidArgumentException('Quantity must be numeric.');
        }

        return bcadd((string) $value, '0', 4);
    }

    public static function add(string $left, string $right): string
    {
        return bcadd(self::normalize($left), self::normalize($right), 4);
    }

    public static function subtract(string $left, string $right): string
    {
        return bcsub(self::normalize($left), self::normalize($right), 4);
    }

    public static function compare(string $left, string $right): int
    {
        return bccomp(self::normalize($left), self::normalize($right), 4);
    }

    public static function isPositive(string $value): bool
    {
        return self::compare($value, '0') === 1;
    }

    public static function multiply(string $left, string $right): string
    {
        return bcmul(self::normalize($left), self::normalize($right), 4);
    }

    public static function convertToBase(string $quantity, string $operator, string $factor): string
    {
        $quantity = self::normalize($quantity);
        $factor = self::normalize($factor);

        if (! self::isPositive($factor)) {
            throw new InvalidArgumentException('Conversion factor must be positive.');
        }

        return $operator === '/'
            ? bcdiv($quantity, $factor, 4)
            : bcmul($quantity, $factor, 4);
    }
}
