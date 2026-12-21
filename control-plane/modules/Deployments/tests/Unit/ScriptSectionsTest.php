<?php

use Forest\Deployments\Application\Planning\ScriptSections;

it('splits a script at its macro lines', function () {
    $sections = ScriptSections::parse("echo a\n\$FOREST_FETCH\ncd \$FOREST_RELEASE_DIR\nphp artisan migrate\n\${FOREST_ACTIVATE}\necho b\n\$FOREST_RESTART_PROCS # restart\necho c\n");

    expect($sections->beforeFetch)->toBe("echo a\n")
        ->and($sections->beforeActivate)->toBe("cd \$FOREST_RELEASE_DIR\nphp artisan migrate\n")
        ->and($sections->afterActivate)->toBe("echo b\n")
        ->and($sections->afterRestart)->toBe("echo c\n");
});

it('fetches first and activates last when the macros are missing', function () {
    $sections = ScriptSections::parse("composer install\nphp artisan migrate\n");

    expect($sections->beforeFetch)->toBe('')
        ->and($sections->beforeActivate)->toBe("composer install\nphp artisan migrate\n")
        ->and($sections->afterActivate)->toBe('')
        ->and($sections->afterRestart)->toBe('');
});

it('restarts right after activation when $FOREST_RESTART_PROCS is missing', function () {
    $sections = ScriptSections::parse("\$FOREST_FETCH\n\$FOREST_ACTIVATE\necho after\n");

    expect($sections->afterActivate)->toBe("echo after\n")->and($sections->afterRestart)->toBe('');
});

it('treats comment-only sections as empty and keeps inline macro uses', function () {
    $sections = ScriptSections::parse("# setup\n\$FOREST_FETCH\necho \$FOREST_FETCH done\n\$FOREST_ACTIVATE\n");

    expect($sections->beforeFetch)->toBe('')->and($sections->beforeActivate)->toBe("echo \$FOREST_FETCH done\n");
});

it('rejects repeated or out-of-order macros', function (string $script, string $message) {
    expect(fn () => ScriptSections::parse($script))->toThrow(InvalidArgumentException::class, $message);
})->with([
    ["\$FOREST_FETCH\n\$FOREST_FETCH\n", 'more than once'],
    ["\$FOREST_ACTIVATE\n\$FOREST_FETCH\n", '$FOREST_FETCH must come before $FOREST_ACTIVATE'],
    ["\$FOREST_RESTART_PROCS\n\$FOREST_ACTIVATE\n", '$FOREST_ACTIVATE must come before $FOREST_RESTART_PROCS'],
]);
