<?php

use Illuminate\Validation\ValidationException;
use Tests\Support\QueueProcesses;

test('simultaneous staff changes keep one owner able to manage the company', function (string $secondChange) {
    $processes = QueueProcesses::start();

    try {
        $first = $processes->run('setup')['owner'];
        $second = $processes->run('setup')['owner'];
        $grants = $processes->run('usable-owners')['grants'];
        expect($grants)->toHaveCount(2);

        $attempts = $processes->together([
            ['revoke', ['actor' => $first, 'grant' => $grants[$second]]],
            [$secondChange, ['actor' => $second, 'grant' => $grants[$first], 'user' => $first]],
        ]);

        expect(collect($attempts)->where('done', true))->toHaveCount(1);
        $refused = collect($attempts)->whereNotNull('error')->sole();
        expect($refused['error'])->toBe(ValidationException::class)
            ->and($refused['message'])->toContain('only Owner who can sign in');

        $remaining = $processes->run('usable-owners')['grants'];
        expect($remaining)->toHaveCount(1)
            ->and(array_key_first($remaining))->toBe(isset($attempts[0]['done']) ? $first : $second);
    } finally {
        expect($processes->finish())->toBe([]);
    }
})->with(['revoke', 'deactivate']);
