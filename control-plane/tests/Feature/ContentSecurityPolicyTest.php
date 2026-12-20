<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('sends a nonce-based Content-Security-Policy with panel pages, and every script carries the nonce', function () {
    $this->withCookie('appearance', 'system'); // renders the inline theme script too

    $response = $this->get('/login')->assertOk();

    $csp = (string) $response->headers->get('Content-Security-Policy');
    expect($csp)->toMatch("/script-src 'self' 'nonce-[A-Za-z0-9]+'/")
        ->toContain("object-src 'none'")
        ->toContain("base-uri 'self'")
        ->toContain("frame-ancestors 'self'")
        ->toContain("img-src 'self' data: blob:;")
        ->toContain("connect-src 'self' wss:;")
        ->not->toContain('https://icons.example.com');

    preg_match("/'nonce-([A-Za-z0-9]+)'/", $csp, $m);
    preg_match_all('/<script\b[^>]*>/i', $response->getContent(), $scripts);
    expect($scripts[0])->not->toBeEmpty();
    foreach ($scripts[0] as $tag) {
        expect($tag)->toContain('nonce="'.$m[1].'"');
    }
});

it('scopes both icon directives to the configured HTTP(S) origin only', function () {
    config(['kernel.icons_url' => 'https://Icons.Example.com:8443/search?q=1#icons']);

    $csp = (string) $this->get('/login')->assertOk()->headers->get('Content-Security-Policy');

    expect($csp)
        ->toContain("img-src 'self' data: blob: https://icons.example.com:8443;")
        ->toContain("connect-src 'self' wss: https://icons.example.com:8443;")
        ->not->toContain('/search')
        ->not->toContain('data: blob: https:;');

    config(['kernel.icons_url' => 'http://icons.example.com:8080/path']);
    $csp = (string) $this->get('/login')->assertOk()->headers->get('Content-Security-Policy');
    expect($csp)
        ->toContain("img-src 'self' data: blob: http://icons.example.com:8080;")
        ->toContain("connect-src 'self' wss: http://icons.example.com:8080;")
        ->not->toContain('/path');
});

it('ignores invalid icon server URLs', function (string $url) {
    config(['kernel.icons_url' => $url]);

    $csp = (string) $this->get('/login')->assertOk()->headers->get('Content-Security-Policy');

    expect($csp)
        ->toContain("img-src 'self' data: blob:;")
        ->toContain("connect-src 'self' wss:;")
        ->not->toContain('icons.example.com')
        ->not->toContain('alert(1)');
})->with([
    'empty' => '',
    'whitespace' => '   ',
    'relative path' => '/icons',
    'scheme-relative' => '//icons.example.com',
    'javascript scheme' => 'javascript:alert(1)',
    'ftp scheme' => 'ftp://icons.example.com',
    'malformed' => 'https://',
    'host with space' => 'https://bad host/icons',
    'empty host label' => 'https://icons..example.com',
    'leading hyphen' => 'https://-icons.example.com',
    'bad port' => 'https://icons.example.com:99999',
    'zero port' => 'https://icons.example.com:0',
    'empty port' => 'https://icons.example.com:/icons',
    'trailing colon' => 'https://icons.example.com:',
    'credentials' => 'https://user:secret@icons.example.com/icons',
    'user only' => 'https://user@icons.example.com',
]);

it('leaves JSON responses alone', function () {
    $this->getJson('/up')->assertHeaderMissing('Content-Security-Policy');
});
