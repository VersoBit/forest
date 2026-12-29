<?php

use Forest\Kernel\Support\BinaryChecksums;
use Illuminate\Support\Facades\File;

function binary_checksums_temp_dir(): string
{
    $dir = rtrim(sys_get_temp_dir(), '/').'/binary-checksums-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);

    return $dir;
}

it('uses a fresh valid sidecar checksum, lowercased', function () {
    $dir = binary_checksums_temp_dir();

    try {
        $file = "{$dir}/forest-caddy-linux-amd64";
        file_put_contents($file, 'binary');
        touch($file, 1000);
        file_put_contents("{$file}.sha256", str_repeat('A', 64)."  forest-caddy-linux-amd64\n");
        touch("{$file}.sha256", 1000);

        expect(BinaryChecksums::forFile($file))->toBe(str_repeat('a', 64));
    } finally {
        File::deleteDirectory($dir);
    }
});

it('hashes the binary when the sidecar is missing, stale or malformed', function () {
    $dir = binary_checksums_temp_dir();

    try {
        $file = "{$dir}/forest-agent-linux-amd64";
        file_put_contents($file, 'binary');
        touch($file, 2000);
        $expected = hash_file('sha256', $file);

        expect(BinaryChecksums::forFile($file))->toBe($expected);

        file_put_contents("{$file}.sha256", str_repeat('b', 64)."\n");
        touch("{$file}.sha256", 1000); // older than the binary
        expect(BinaryChecksums::forFile($file))->toBe($expected);

        file_put_contents("{$file}.sha256", "not-a-sha256\n");
        touch("{$file}.sha256", 2000);
        expect(BinaryChecksums::forFile($file))->toBe($expected);
    } finally {
        File::deleteDirectory($dir);
    }
});
