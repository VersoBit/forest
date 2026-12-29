<?php

use Forest\Kernel\Support\CpuArch;

it('normalizes CPU architecture aliases to amd64 and arm64', function (?string $arch, ?string $expected) {
    expect(CpuArch::normalize($arch))->toBe($expected);
})->with([
    ['amd64', 'amd64'],
    ['x86_64', 'amd64'],
    ['x64', 'amd64'],
    ['AMD64', 'amd64'],
    [' x86_64 ', 'amd64'],
    ['arm64', 'arm64'],
    ['aarch64', 'arm64'],
    ['armv8', 'arm64'],
    ['armv8l', 'arm64'],
    ['ARM64', 'arm64'],
    ['i386', null],
    ['', null],
    [null, null],
]);
