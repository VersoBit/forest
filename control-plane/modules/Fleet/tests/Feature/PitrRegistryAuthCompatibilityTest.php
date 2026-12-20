<?php

use Forest\Fleet\Application\PayloadCompatibility;
use Forest\Fleet\Infrastructure\ProtocolSchemas;

it('strips the point-in-time restore registry credential for older agents', function () {
    $document = fn () => json_decode('{"restore":"01hzyrestore00000000000001","registry_auth":{"server":"registry.example.com","username":"forest-scoped","password":"scoped"}}');

    expect(property_exists(PayloadCompatibility::adapt('db.pitr.restore', $document(), []), 'registry_auth'))->toBeFalse()
        ->and(PayloadCompatibility::adapt('db.pitr.restore', $document(), ['db.pitr.registry_auth'])->registry_auth->username)->toBe('forest-scoped')
        // A command without that feature keeps its own registry credential.
        ->and(PayloadCompatibility::adapt('db.drill', $document(), [])->registry_auth->username)->toBe('forest-scoped');
});

it('forgets scoped registry credentials on every command that carries them', function () {
    $forgettable = app(ProtocolSchemas::class)->forgettableSecrets();

    foreach (['db.instance.create', 'db.instance.update', 'db.drill', 'db.pitr.restore'] as $type) {
        expect($forgettable[$type] ?? [])->toContain('registry_auth.password');
    }
});
