<?php

use Forest\Kernel\Support\AssetPath;

it('accepts relative repository paths', function () {
    expect(AssetPath::isValid('compose.yaml'))->toBeTrue()
        ->and(AssetPath::isValid('docker/nginx.conf'))->toBeTrue()
        ->and(AssetPath::isValid('.env.example'))->toBeTrue();
});

it('rejects paths that are absolute, traverse, or contain backslashes or control characters', function (string $path) {
    expect(AssetPath::isValid($path))->toBeFalse();
})->with([
    '',
    '/etc/passwd',
    'docker//nginx.conf',
    './nginx.conf',
    'docker/../secret',
    'docker\\nginx.conf',
    "docker/\x00x",
    str_repeat('a', 513),
]);
