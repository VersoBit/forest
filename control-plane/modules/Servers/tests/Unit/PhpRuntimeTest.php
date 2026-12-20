<?php

use Forest\Servers\Contracts\PhpRuntime;

it('requires versioned FrankenPHP facts for the expected release and absolute binary path', function () {
    $binary = '/opt/forest/frankenphp/1.14.2/frankenphp';
    $valid = [
        'frankenphp' => [
            'versioned' => [
                ['binary' => $binary, 'version' => '1.14.2', 'php_version' => '8.6.1'],
            ],
        ],
    ];

    expect(PhpRuntime::versionedFrankenPhpAvailable($valid, '8.6'))->toBeTrue()
        ->and(PhpRuntime::versionedFrankenPhpAvailable($valid, '8.5'))->toBeFalse();

    foreach ([
        ['binary' => '/tmp/frankenphp', 'version' => '1.14.2', 'php_version' => '8.6.1'],
        ['binary' => 'opt/forest/frankenphp/1.14.2/frankenphp', 'version' => '1.14.2', 'php_version' => '8.6.1'],
        ['binary' => '/opt/forest/frankenphp/1.14.3/frankenphp', 'version' => '1.14.3', 'php_version' => '8.6.1'],
        ['binary' => $binary, 'version' => '1.13.6', 'php_version' => '8.6.1'],
        ['binary' => $binary, 'version' => '1.14.2', 'php_version' => '8.5.13'],
        ['binary' => $binary, 'version' => '1.14.2'],
        ['binary' => $binary, 'php_version' => '8.6.1'],
        ['version' => '1.14.2', 'php_version' => '8.6.1'],
    ] as $bad) {
        expect(PhpRuntime::versionedFrankenPhpAvailable(['frankenphp' => ['versioned' => [$bad]]], '8.6'))->toBeFalse();
    }

    expect(PhpRuntime::versionedFrankenPhpAvailable(['frankenphp' => ['versioned' => []]], '8.6'))->toBeFalse()
        ->and(PhpRuntime::versionedFrankenPhpAvailable([], '8.6'))->toBeFalse();
});
