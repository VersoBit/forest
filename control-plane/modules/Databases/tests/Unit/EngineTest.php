<?php

use Forest\Databases\Domain\Enums\Engine;

it('reserves forest as a Redis and Valkey user name', function () {
    expect(Engine::Redis->reservedNames())->toContain('default', 'forest')
        ->and(Engine::Valkey->reservedNames())->toContain('default', 'forest');
});
