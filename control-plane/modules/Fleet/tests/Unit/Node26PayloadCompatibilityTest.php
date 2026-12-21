<?php

use Forest\Fleet\Application\PayloadCompatibility;

it('strips Node 26 toolchain fields for agents without runtime.node26 and keeps them with it', function () {
    $install = fn () => json_decode(json_encode([
        'version' => '26.15.1', 'default' => false, 'mirror' => 'https://nodejs.org/dist',
        'npm_version' => '12.2.3', 'npm_sha256' => str_repeat('a', 64), 'npm_mirror' => 'https://registry.npmjs.org',
        'corepack_version' => '0.37.0', 'corepack_sha256' => str_repeat('b', 64), 'corepack_mirror' => 'https://registry.npmjs.org',
    ]));

    $old = PayloadCompatibility::adapt('runtime.node.install', $install(), ['runtime.fpm.slowlog']);
    expect($old->version)->toBe('26.15.1')
        ->and(property_exists($old, 'npm_version'))->toBeFalse()
        ->and(property_exists($old, 'npm_sha256'))->toBeFalse()
        ->and(property_exists($old, 'npm_mirror'))->toBeFalse()
        ->and(property_exists($old, 'corepack_version'))->toBeFalse()
        ->and(property_exists($old, 'corepack_sha256'))->toBeFalse()
        ->and(property_exists($old, 'corepack_mirror'))->toBeFalse();

    $new = PayloadCompatibility::adapt('runtime.node.install', $install(), ['runtime.node26']);
    expect($new->npm_version)->toBe('12.2.3')
        ->and($new->npm_sha256)->toBe(str_repeat('a', 64))
        ->and($new->corepack_version)->toBe('0.37.0')
        ->and($new->corepack_mirror)->toBe('https://registry.npmjs.org');
});

it('strips Node 26 provision checksums and toolchains for older agents', function () {
    $plan = fn () => json_decode(json_encode(['runtimes' => ['node' => [
        'versions' => ['26.15.1'], 'default' => '26.15.1',
        'sha256' => ['26.15.1' => ['amd64' => str_repeat('a', 64)]],
        'toolchains' => ['26.15.1' => ['npm_version' => '12.2.3', 'npm_sha256' => str_repeat('b', 64)]],
    ]]]));

    $old = PayloadCompatibility::adapt('provision.apply', $plan(), []);
    expect($old->runtimes->node->versions)->toBe(['26.15.1'])
        ->and(property_exists($old->runtimes->node, 'sha256'))->toBeFalse()
        ->and(property_exists($old->runtimes->node, 'toolchains'))->toBeFalse();

    $new = PayloadCompatibility::adapt('provision.apply', $plan(), ['runtime.node26']);
    expect($new->runtimes->node->sha256->{'26.15.1'}->amd64)->toBe(str_repeat('a', 64))
        ->and($new->runtimes->node->toolchains->{'26.15.1'}->npm_version)->toBe('12.2.3');
});
