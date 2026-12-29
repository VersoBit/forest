<?php

use Forest\Databases\Contracts\DrillMetadata;

it('builds FKB1 drill metadata and drops absent optional fields', function () {
    $metadata = DrillMetadata::fkb1(['mode' => 'cp', 'key_id' => 'b1', 'key' => 'secret'], 'https://example.test/backup', str_repeat('a', 64));

    expect($metadata)->toBe([
        'source' => ['kind' => 'url', 'url' => 'https://example.test/backup'],
        'sha256' => str_repeat('a', 64),
        'encryption' => ['mode' => 'cp', 'key_id' => 'b1', 'key' => 'secret'],
    ]);

    $withSizes = DrillMetadata::fkb1([], 'https://example.test/backup', null, 'plain', 10, 20);

    expect($withSizes)->toBe([
        'source' => ['kind' => 'url', 'url' => 'https://example.test/backup'],
        'plaintext_sha256' => 'plain',
        'archive_bytes' => 10,
        'uncompressed_bytes' => 20,
        'encryption' => [],
    ]);
});

it('builds Kopia drill metadata and omits unknown root and bytes', function () {
    expect(DrillMetadata::kopia(['repository' => 'r'], 'root-1'))->toBe([
        'kopia' => ['repository' => 'r'],
        'root_id' => 'root-1',
    ])->and(DrillMetadata::kopia(['repository' => 'r'], null, 4096))->toBe([
        'kopia' => ['repository' => 'r'],
        'uncompressed_bytes' => 4096,
    ]);
});
