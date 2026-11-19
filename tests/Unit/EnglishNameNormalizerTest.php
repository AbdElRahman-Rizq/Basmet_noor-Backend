<?php

use App\Support\EnglishNameNormalizer;

it('returns the first two uppercase A-Z letters of confirmed English names', function (string $name, string $expected) {
    expect((new EnglishNameNormalizer)->initials($name))->toBe($expected);
})->with([
    'child example' => ['Muhammad', 'MU'],
    'parent example' => ['Ali', 'AL'],
    'third example' => ['Sarah', 'SA'],
    'lowercase input' => ['muhammad', 'MU'],
    'surrounding spaces' => ['  Sarah  ', 'SA'],
    'short confirmed name' => ['Omar', 'OM'],
    'another confirmed name' => ['Nour', 'NO'],
]);
