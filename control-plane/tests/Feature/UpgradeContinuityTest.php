<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('reads and updates database sessions written before the upgrade', function () {
    config(['session.driver' => 'database', 'session.connection' => null, 'session.table' => 'sessions']);

    $id = str_repeat('a', 40);
    $legacy = ['legacy' => 'from-laravel-12', '_token' => 'csrf-token'];

    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => null,
        'ip_address' => '203.0.113.10',
        'user_agent' => 'Laravel 12',
        'payload' => base64_encode(serialize($legacy)),
        'last_activity' => time(),
    ]);

    $session = app('session')->driver('database');
    $session->setId($id);
    $session->start();

    expect($session->getId())->toBe($id)
        ->and($session->get('legacy'))->toBe('from-laravel-12')
        ->and($session->get('_token'))->toBe('csrf-token');

    $session->put('upgraded', true);
    $session->save();

    $row = DB::table('sessions')->where('id', $id)->sole();

    expect(unserialize(base64_decode($row->payload)))->toMatchArray([
        'legacy' => 'from-laravel-12',
        '_token' => 'csrf-token',
        'upgraded' => true,
    ]);
});

it('reads database cache rows written before the upgrade and keeps writing them', function () {
    $prefix = (string) config('cache.prefix');
    $expiration = time() + 3600;

    DB::table('cache')->insert([
        ['key' => $prefix.'legacy-array', 'value' => serialize(['legacy' => true, 'count' => 1]), 'expiration' => $expiration],
        ['key' => $prefix.'legacy-string', 'value' => serialize('plain'), 'expiration' => $expiration],
    ]);

    $cache = Cache::store('database');

    expect($cache->get('legacy-array'))->toBe(['legacy' => true, 'count' => 1])
        ->and($cache->get('legacy-string'))->toBe('plain');

    $cache->put('upgraded', ['new' => true], 60);

    expect($cache->get('upgraded'))->toBe(['new' => true]);
});
