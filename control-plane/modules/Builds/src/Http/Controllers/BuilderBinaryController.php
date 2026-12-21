<?php

namespace Forest\Builds\Http\Controllers;

use Forest\Kernel\Http\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * GET /install/builder/linux-{arch} — forest-builder binaries for builder servers.
 */
final class BuilderBinaryController extends Controller
{
    public function __invoke(string $arch): BinaryFileResponse
    {
        $file = rtrim((string) config('builds.builder_binary.binaries_path'), '/')."/forest-builder-linux-{$arch}";

        abort_unless(is_file($file), 404, 'No forest-builder build for this architecture is published.');

        return response()->download($file, "forest-builder-linux-{$arch}", [
            'Content-Type' => 'application/octet-stream',
            'X-Checksum-Sha256' => (string) hash_file('sha256', $file),
        ]);
    }
}
