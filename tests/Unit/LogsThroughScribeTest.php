<?php

declare(strict_types=1);

/*
 * Scrutiny logs through Scribe, so it works with any logger or none. The channel
 * each class writes to is what the log is searched by, so it stays the same.
 */

// No covers(): this checks how the classes are put together, not code they run.

it('logs through Scribe on its own channel', function (string $class, string $channel) {
    expect(class_uses($class))->toContain(\Scribe\HasLogger::class);

    $logChannel = new ReflectionMethod($class, 'logChannel');

    expect($logChannel->invoke(null))->toBe($channel);
})->with([
    'MemberPruner' => [\Scrutiny\Cleanup\MemberPruner::class, 'scrutiny'],
    'MemberTrashCleaner' => [\Scrutiny\Cleanup\MemberTrashCleaner::class, 'scrutiny'],
    'Plugin' => [\Scrutiny\Plugin::class, 'scrutiny'],
]);
