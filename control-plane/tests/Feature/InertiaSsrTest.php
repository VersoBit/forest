<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Ssr\Gateway;

it('merges Ziggy JSON metadata into SSR render requests without changing the page payload', function () {
    config([
        'inertia.ssr.enabled' => true,
        'inertia.ssr.ensure_bundle_exists' => false,
        'inertia.ssr.url' => 'http://127.0.0.1:13714',
    ]);

    Http::fake([
        'http://127.0.0.1:13714/render' => Http::response(['head' => [], 'body' => '<div id="app"></div>']),
    ]);

    $page = [
        'component' => 'Identity/auth/login',
        'props' => ['canResetPassword' => true],
        'url' => '/login',
        'version' => '1',
    ];

    $response = app(Gateway::class)->dispatch($page);

    expect($response)->not->toBeNull()
        ->and($response->body)->toBe('<div id="app"></div>');

    Http::assertSent(function (Request $request) use ($page) {
        $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);

        expect($body)->toMatchArray($page)
            ->and($body['ssr']['ziggy'])->toHaveKeys(['url', 'port', 'defaults', 'routes'])
            ->and($body['ssr']['ziggy']['routes'])->toHaveKeys(['home', 'login', 'register', 'password.request'])
            ->and($body['ssr']['ziggy']['routes']['login']['uri'])->toBe('login');

        return true;
    });
});

it('attaches Ziggy metadata when rendering the first login request through SSR', function () {
    config([
        'inertia.ssr.enabled' => true,
        'inertia.ssr.ensure_bundle_exists' => false,
        'inertia.ssr.url' => 'http://127.0.0.1:13714',
    ]);

    Http::fake([
        'http://127.0.0.1:13714/render' => Http::response(['head' => [], 'body' => '<div id="app">server rendered login</div>']),
    ]);

    $this->get('/login')
        ->assertOk()
        ->assertSee('<div id="app">server rendered login</div>', false);

    Http::assertSent(function (Request $request) {
        $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);

        expect($body['component'])->toBe('Identity/auth/login')
            ->and($body['ssr']['ziggy']['routes']['login']['uri'])->toBe('login')
            ->and($body['props'])->not->toHaveKey('ssr');

        return true;
    });
});
