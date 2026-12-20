<?php

namespace Forest\Servers\Application\Actions;

use Forest\Fleet\Contracts\AgentDirectory;
use Forest\Fleet\Contracts\AgentGateway;
use Forest\Fleet\Contracts\Data\CommandHandle;
use Forest\Fleet\Contracts\Exceptions\AgentUnavailable;
use Forest\Identity\Contracts\AuditLog;
use Forest\Servers\Contracts\PhpRuntime;
use Forest\Servers\Contracts\ServerStatus;
use Forest\Servers\Domain\Enums\PhpVersionStatus;
use Forest\Servers\Domain\Models\PhpVersion;
use Forest\Servers\Domain\Models\Server;
use Forest\Servers\Infrastructure\CommandPayloads;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class InstallPhpVersion
{
    public function __construct(
        private readonly AgentGateway $agents,
        private readonly AgentDirectory $directory,
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(Server $server, string $version): PhpVersion
    {
        if (! $server->type->hostsSites() || $server->stack->phpRuntime === null) {
            throw ValidationException::withMessages(['version' => match (true) {
                $server->type->hostsSites() => 'This server does not run PHP: add PHP to it first (POST /api/v1/servers/{server}/stack, or `forest servers stack`).',
                $server->stack->phpRuntime !== null => 'A builder runs one PHP version, for builds; it hosts no PHP sites.',
                default => 'This server does not run PHP.',
            }]);
        }

        if (! in_array($version, (array) config('servers.php_versions'), true)) {
            throw ValidationException::withMessages(['version' => 'Unsupported PHP version.']);
        }

        $agent = $this->directory->forServer($server->id);

        if (! in_array($version, $installable = $server->installablePhpVersions(), true)) {
            $offers = PhpRuntime::installable($installable, (string) $server->os, $server->arch, $agent);
            $offers = $offers === [] ? 'none of the PHP versions Forest installs' : 'PHP '.implode(', ', $offers);

            throw ValidationException::withMessages(['version' => "PHP {$version} cannot be installed on {$server->osLabel()}: it offers {$offers}."]);
        }

        if (PhpRuntime::isOptIn($version)) {
            if (! PhpRuntime::agentSupports($agent, $version)) {
                throw ValidationException::withMessages(['version' => "PHP {$version} needs a newer Forest agent (opt-in PHP 8.6 support such as the Sury repository and versioned FrankenPHP); update the agent first."]);
            }

            $facts = PhpRuntime::facts($agent);

            if (! PhpRuntime::packagesAvailable($facts, $version) && ! PhpRuntime::preparable((string) $server->os, $server->arch)) {
                throw ValidationException::withMessages(['version' => "PHP {$version} packages are not available on {$server->osLabel()}."]);
            }
        }

        if ($server->status !== ServerStatus::Active) {
            throw ValidationException::withMessages(['version' => 'PHP versions can be managed once the server is active.']);
        }

        $existing = $server->phpVersions()->where('version', $version)->first();

        if ($existing && in_array($existing->status, [PhpVersionStatus::Installed, PhpVersionStatus::Installing], true)) {
            throw ValidationException::withMessages(['version' => "PHP {$version} is already installed."]);
        }

        $handle = $this->dispatch(
            $server->id,
            'runtime.php.install',
            CommandPayloads::phpInstall($server, $version, (array) config('servers.php_extensions'), false),
            1200,
            "php.install:{$server->id}:{$version}:".Str::ulid(),
        );

        $php = $existing ?? new PhpVersion(['server_id' => $server->id, 'version' => $version]);
        $php->forceFill([
            'status' => PhpVersionStatus::Installing,
            'command_id' => $handle->id,
            'status_message' => null,
            'is_default' => $php->is_default ?? false,
            'ini' => $php->ini ?? PhpVersion::DEFAULT_INI,
            'fpm' => $php->fpm ?? PhpVersion::defaultFpm($server->memory_bytes),
        ])->save();

        $this->audit->record('server.php_install_requested', 'server', $server->id, ['version' => $version], $server->organization_id);

        return $php;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatch(string $serverId, string $type, array $payload, int $timeout, string $key): CommandHandle
    {
        try {
            return $this->agents->dispatch($serverId, $type, $payload, $timeout, $key);
        } catch (AgentUnavailable) {
            throw ValidationException::withMessages(['version' => 'The server agent is not connected. Reinstall the agent first.']);
        }
    }
}
