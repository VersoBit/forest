<?php

namespace Forest\Fleet\Http\Controllers;

use Forest\Fleet\Domain\Models\InstallToken;
use Forest\Fleet\Infrastructure\AgentBinaries;
use Forest\Fleet\Infrastructure\InstallScript;
use Forest\Kernel\Http\Controller;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Public, stateless installer endpoints (`curl -fsSL <panel>/install/<token> | sudo sh`).
 */
final class InstallController extends Controller
{
    public function script(string $token, InstallScript $script): Response
    {
        $valid = InstallToken::query()->usable()->where('token_hash', InstallToken::hash($token))->exists();

        if (! $valid) {
            return response("echo 'forest: this install link is invalid, expired or already used' >&2; exit 1\n", 404)
                ->header('Content-Type', 'text/x-shellscript; charset=utf-8');
        }

        return response($script->render($token), 200, [
            'Content-Type' => 'text/x-shellscript; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function binary(string $arch, AgentBinaries $binaries): BinaryFileResponse
    {
        $file = $binaries->file($arch) ?? abort(404, 'No forest-agent build for this architecture is published.');

        return response()->download($file, "forest-agent-linux-{$arch}", [
            'Content-Type' => 'application/octet-stream',
            'X-Checksum-Sha256' => (string) $binaries->checksum($arch),
        ]);
    }
}
