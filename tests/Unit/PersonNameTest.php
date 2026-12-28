<?php

use App\Support\PersonName;

test('a name shows with the first letter of every word in capitals', function (?string $typed, string $shown): void {
    expect(PersonName::display($typed))->toBe($shown);
})->with([
    'lowercase words' => ['juan dela cruz', 'Juan Dela Cruz'],
    'other letters stay as typed' => ['mcDonald JR', 'McDonald JR'],
    'hyphenated' => ['mary-ann reyes', 'Mary-Ann Reyes'],
    'apostrophe' => ["o'neil", "O'Neil"],
    'accented first letters' => ['ñino élan', 'Ñino Élan'],
    'extra spaces' => ['  ana   santos ', 'Ana Santos'],
    'already capitalized' => ['Ben Torres', 'Ben Torres'],
    'nothing' => [null, ''],
]);
