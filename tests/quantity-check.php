<?php

declare(strict_types=1);

use App\Catalog\Quantity;

require __DIR__.'/../app/Catalog/Quantity.php';

if (! extension_loaded('bcmath')) {
    fwrite(STDERR, "Enable the PHP BCMath extension before running this check.\n");
    exit(1);
}

$cases = [
    'fractional receipt' => ['0.3000', Quantity::add('0.1', '0.2')],
    'last unit issued' => ['0.0000', Quantity::subtract('1', '1.0000')],
    'below zero detected' => [-1, Quantity::compare(Quantity::subtract('4', '5'), '0')],
    'different scales' => [0, Quantity::compare('4.0', '4.0000')],
    'packs to pieces' => ['30.0000', Quantity::convertToBase('2.5', '*', '12')],
    'pieces to packs' => ['0.2500', Quantity::convertToBase('3', '/', '12')],
    'four-place truncation' => ['0.3333', Quantity::convertToBase('1', '/', '3')],
];

foreach ($cases as $name => [$expected, $actual]) {
    if ($actual !== $expected) {
        throw new RuntimeException("$name expected $expected, got $actual");
    }
}

foreach (['0', '-1'] as $factor) {
    try {
        Quantity::convertToBase('1', '/', $factor);
    } catch (InvalidArgumentException) {
        continue;
    }

    throw new RuntimeException("Accepted invalid conversion factor $factor");
}

echo "9 quantity checks passed.\n";
