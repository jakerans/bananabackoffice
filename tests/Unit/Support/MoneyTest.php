<?php

use App\Support\Money;

test('US dollar amounts are read in whole cents without rounding', function (string $typed, int $cents) {
    expect(Money::toCents($typed))->toBe($cents);
})->with([
    'one cent' => ['0.01', 1],
    'tenths' => ['12.5', 1250],
    'hundredths' => ['12.50', 1250],
    'ungrouped dollars' => ['1250', 125000],
    'grouped dollars' => ['1,250.00', 125000],
    'currency and surrounding whitespace' => ['  $8,450.05  ', 845005],
    'upper limit' => ['10,000,000.00', 1000000000],
]);

test('an ambiguous or out of range amount is refused even where zero is allowed', function (?string $typed) {
    expect(Money::toCents($typed, allowZero: true))->toBeNull();
})->with([
    'missing' => [null],
    'blank' => [' '],
    'decimal comma' => ['12,50'],
    'reversed separators' => ['1.250,00'],
    'short middle group' => ['1,23,456'],
    'long first group' => ['1234,567'],
    'empty group' => ['1,,000'],
    'misplaced comma in a zero' => ['0,00'],
    'space between digits' => ['1 2.50'],
    'empty currency' => ['$'],
    'empty decimal' => ['.'],
    'two currency signs' => ['$$12'],
    'signed amount' => ['-12.50'],
    'fractional cent' => ['12.501'],
    'over the limit' => ['10,000,000.01'],
]);

test('zero must be explicitly permitted by the workflow', function () {
    expect(Money::toCents('$0.00'))->toBeNull();
    expect(Money::toCents('$0.00', allowZero: true))->toBe(0);
});
