<?php

namespace Forest\Servers\Application;

use Forest\Fleet\Contracts\AgentDirectory;
use Forest\Identity\Contracts\AuditLog;
use Forest\Servers\Contracts\PhpRuntime;
use Forest\Servers\Domain\Enums\PhpVersionStatus;
use Forest\Servers\Domain\Models\PhpVersion;
use Forest\Servers\Domain\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fits the PHP versions a server should get to what its OS can install (servers.php_versions_by_os), once the
 * agent has reported the OS. The stack is chosen before that: a custom server created with the default PHP 8.4
 * turns out to run Ubuntu 26.04, which only has 8.5. Versions not installed yet that the OS cannot install are
 * dropped; when none is left, the highest installable version replaces them. Installed versions are kept.
 */
final class PhpVersionsForOs
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly AgentDirectory $agents,
    ) {}

    /**
     * Installed opt-in versions are never dropped or mutated. A downgraded/old agent must be upgraded before a full
     * reprovision can send it a plan it cannot handle.
     */
    public function assertInstalledOptInSupported(Server $server): void
    {
        $agent = $this->agents->forServer($server->id);

        if ($agent === null) {
            return;
        }

        $installed = $server->phpVersions()->where('status', PhpVersionStatus::Installed)->pluck('version')
            ->map(fn ($version) => (string) $version);

        foreach ($installed as $version) {
            if (PhpRuntime::isOptIn($version) && ! PhpRuntime::agentSupports($agent, $version)) {
                throw ValidationException::withMessages([
                    'server' => "PHP {$version} is installed on {$server->name}, but its Forest agent does not support opt-in PHP {$version}; upgrade the agent before reprovisioning.",
                ]);
            }
        }
    }

    /**
     * @return ?string a note for the server's status message when something changed
     */
    public function fit(Server $server): ?string
    {
        $this->assertInstalledOptInSupported($server);
        $installable = $this->installableFor($server);

        if ($server->stack->phpRuntime === null || $installable === array_values(array_map('strval', (array) config('servers.php_versions')))) {
            return null;
        }

        $pending = [PhpVersionStatus::Installing, PhpVersionStatus::Failed];
        $dropped = $server->phpVersions()->get()
            ->filter(fn (PhpVersion $php) => in_array($php->status, $pending, true) && ! in_array((string) $php->version, $installable, true));

        if ($dropped->isEmpty()) {
            return null;
        }

        $versions = $dropped->pluck('version')->map(fn ($v) => (string) $v)->sort()->values()->all();
        $optIn = PhpRuntime::optInVersions();
        $implicit = array_values(array_diff($installable, $optIn));
        usort($implicit, 'version_compare');
        $implicitFallback = $implicit !== [] ? (string) end($implicit) : null;
        $defaultLost = $dropped->contains(fn (PhpVersion $php) => $php->is_default)
            || ($server->stack->phpDefault !== null && in_array((string) $server->stack->phpDefault, $versions, true));
        $replacement = null;

        DB::transaction(function () use ($server, $dropped, $implicitFallback, $defaultLost, $optIn, &$replacement) {
            $server->phpVersions()->whereKey($dropped->modelKeys())->delete();

            $desired = $server->desiredPhpVersions();

            if ($desired === [] && $implicitFallback !== null) {
                $replacement = $implicitFallback;
                $server->phpVersions()->create([
                    'version' => $replacement,
                    'status' => PhpVersionStatus::Installing,
                    'is_default' => true,
                    'ini' => PhpVersion::DEFAULT_INI,
                    'fpm' => PhpVersion::defaultFpm($server->memory_bytes),
                ]);
                $desired = [$replacement];
            }

            $default = $server->phpVersions()->where('is_default', true)->whereIn('version', $desired)->value('version');

            if ($default === null && $desired !== []) {
                // Implicit defaults never pick an opt-in version: keep the previous selection explicit only, otherwise
                // prefer a non-opt-in version (adding 8.5 if the dropped default left only 8.6).
                $default = $this->implicitDefault($desired, $optIn, (string) $server->stack->phpDefault);

                if ($default === null && $defaultLost && $implicitFallback !== null) {
                    $default = $implicitFallback;
                    $replacement ??= $default;

                    if (! in_array($default, $desired, true)) {
                        $server->phpVersions()->create([
                            'version' => $default,
                            'status' => PhpVersionStatus::Installing,
                            'is_default' => false,
                            'ini' => PhpVersion::DEFAULT_INI,
                            'fpm' => PhpVersion::defaultFpm($server->memory_bytes),
                        ]);
                        $desired[] = $default;
                        usort($desired, 'version_compare');
                    }
                }

                if ($default !== null) {
                    $server->phpVersions()->update(['is_default' => false]);
                    $server->phpVersions()->where('version', $default)->update(['is_default' => true]);
                }
            }

            $server->forceFill(['stack' => $server->stack->withPhp((string) $server->stack->phpRuntime, $desired, $default !== null ? (string) $default : null)])->save();
        });

        $os = $server->osLabel();
        $note = 'PHP '.implode(', ', $versions).' '.(count($versions) === 1 ? 'is' : 'are')." not available on {$os}";
        $note .= $replacement !== null ? "; installing PHP {$replacement} instead." : '; left out of the plan.';

        $this->audit->record('server.php_versions_adjusted', 'server', $server->id, ['removed' => $versions, 'added' => $replacement, 'os' => $server->os], $server->organization_id);

        return $note;
    }

    /**
     * Pick a default without ever choosing an opt-in version implicitly. An explicit opt-in stack default is kept.
     *
     * @param  list<string>  $desired
     * @param  list<string>  $optIn
     */
    private function implicitDefault(array $desired, array $optIn, string $stackDefault): ?string
    {
        $nonOptIn = array_values(array_diff($desired, $optIn));

        if ($nonOptIn !== []) {
            usort($nonOptIn, 'version_compare');

            return (string) end($nonOptIn);
        }

        return in_array($stackDefault, $optIn, true) && in_array($stackDefault, $desired, true) ? $stackDefault : null;
    }

    /**
     * OS-installable versions narrowed by the agent's opt-in capability and package availability.
     *
     * @return list<string>
     */
    private function installableFor(Server $server): array
    {
        return PhpRuntime::installable($server->installablePhpVersions(), (string) $server->os, $server->arch, $this->agents->forServer($server->id));
    }
}
