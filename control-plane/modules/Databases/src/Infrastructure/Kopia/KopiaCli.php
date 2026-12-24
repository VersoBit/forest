<?php

namespace Forest\Databases\Infrastructure\Kopia;

use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Models\StorageProvider;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Runs the pinned `kopia` binary from the control plane with ephemeral tmpfs-style config directories and secrets
 * passed strictly via environment variables (never CLI flags).
 */
final class KopiaCli implements KopiaRunner
{
    public const MAX_BROWSE_ENTRIES = 1000;

    public function initializeOrConnect(KopiaRepository $repository, StorageProvider $provider): string
    {
        return $this->withSession($repository, $provider, function (string $dir, array $env) use ($repository, $provider) {
            try {
                $this->connectS3($repository, $provider, $dir, $env);
            } catch (RuntimeException $e) {
                if (! $this->isMissingRepo($e->getMessage())) {
                    throw $e;
                }

                $this->createS3($repository, $provider, $dir, $env);
            }

            $this->applyPolicyAndMaintenance($repository, $dir, $env);

            return $this->readRepoId($dir, $env, $repository, $provider);
        });
    }

    public function verify(KopiaRepository $repository, StorageProvider $provider): string
    {
        return $this->withSession($repository, $provider, function (string $dir, array $env) use ($repository, $provider) {
            $this->connectS3($repository, $provider, $dir, $env);

            return $this->readRepoId($dir, $env, $repository, $provider);
        });
    }

    public function applyPolicy(KopiaRepository $repository, StorageProvider $provider): void
    {
        $this->withSession($repository, $provider, function (string $dir, array $env) use ($repository, $provider) {
            $this->connectS3($repository, $provider, $dir, $env);
            $this->applyPolicyAndMaintenance($repository, $dir, $env);
        });
    }

    public function browse(KopiaRepository $repository, StorageProvider $provider, string $rootId, string $path = ''): array
    {
        $cleanPath = trim($path, '/');

        if ($cleanPath !== '') {
            foreach (explode('/', $cleanPath) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, "\0") || str_contains($segment, '\\')) {
                    throw new RuntimeException('Invalid snapshot path.');
                }
            }
        }

        return $this->withSession($repository, $provider, function (string $dir, array $env) use ($repository, $provider, $rootId, $cleanPath) {
            $this->connectS3($repository, $provider, $dir, $env);

            $currentId = $rootId;

            if ($cleanPath !== '') {
                foreach (explode('/', $cleanPath) as $segment) {
                    $listing = $this->showDir($currentId, $dir, $env, $repository, $provider);
                    $found = null;

                    foreach ($listing['entries'] as $entry) {
                        if (($entry['name'] ?? null) === $segment && ($entry['type'] ?? null) === 'd' && is_string($entry['obj'] ?? null)) {
                            $found = $entry['obj'];
                            break;
                        }
                    }

                    if ($found === null) {
                        throw new RuntimeException("Directory \"{$cleanPath}\" was not found in the snapshot.");
                    }

                    $currentId = $found;
                }
            }

            $listing = $this->showDir($currentId, $dir, $env, $repository, $provider);
            $entries = [];

            foreach ($listing['entries'] as $entry) {
                $name = (string) ($entry['name'] ?? '');

                if ($name === '') {
                    continue;
                }

                $type = match ($entry['type'] ?? '') {
                    'd' => 'dir',
                    'f' => 'file',
                    's' => 'symlink',
                    default => 'other',
                };

                $entries[] = [
                    'name' => $name,
                    'path' => $cleanPath === '' ? $name : "{$cleanPath}/{$name}",
                    'type' => $type,
                    'size' => (int) ($entry['size'] ?? 0),
                    'mtime' => (string) ($entry['mtime'] ?? ''),
                ];
            }

            usort($entries, fn (array $a, array $b) => [($a['type'] === 'dir' ? 0 : 1), strtolower($a['name'])] <=> [($b['type'] === 'dir' ? 0 : 1), strtolower($b['name'])]);
            $total = count($entries);
            $truncated = $total > self::MAX_BROWSE_ENTRIES;

            return [
                'path' => $cleanPath,
                'entries' => array_slice($entries, 0, self::MAX_BROWSE_ENTRIES),
                'total' => $total,
                'truncated' => $truncated,
            ];
        });
    }

    public function deleteSnapshot(KopiaRepository $repository, StorageProvider $provider, string $snapshotId): void
    {
        $this->withSession($repository, $provider, function (string $dir, array $env) use ($repository, $provider, $snapshotId) {
            $this->connectS3($repository, $provider, $dir, $env);
            $this->exec(['snapshot', 'delete', $snapshotId, '--delete', ...$this->commonArgs($dir)], $env, $repository, $provider);
        });
    }

    public function runMaintenance(KopiaRepository $repository, StorageProvider $provider, bool $full): void
    {
        $this->withSession($repository, $provider, function (string $dir, array $env) use ($repository, $provider, $full) {
            $this->connectS3($repository, $provider, $dir, $env);
            $timeout = (int) config('databases.kopia.timeouts.maintenance', 1800);
            $args = ['maintenance', 'run', ...($full ? ['--full'] : []), ...$this->commonArgs($dir)];
            $this->exec($args, $env, $repository, $provider, $timeout);

            if ($full) {
                $this->exec(['snapshot', 'verify', '--verify-files-percent=1', ...$this->commonArgs($dir)], $env, $repository, $provider, $timeout);
            }
        });
    }

    /**
     * @template T
     *
     * @param  callable(string, array<string, string>): T  $callback
     * @return T
     */
    private function withSession(KopiaRepository $repository, StorageProvider $provider, callable $callback): mixed
    {
        $dir = rtrim(sys_get_temp_dir(), '/').'/forest-kopia-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700, true);
        mkdir("{$dir}/cache", 0700, true);

        $env = [
            'AWS_ACCESS_KEY_ID' => $provider->access_key_id,
            'AWS_SECRET_ACCESS_KEY' => $provider->secret_access_key,
            'KOPIA_PASSWORD' => $repository->repository_password,
            'KOPIA_CHECK_FOR_UPDATES' => 'false',
            'KOPIA_LOG_DIR' => "{$dir}/logs",
        ];

        try {
            return $callback($dir, $env);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * @param  array<string, string>  $env
     */
    private function connectS3(KopiaRepository $repository, StorageProvider $provider, string $dir, array $env): void
    {
        $ep = KopiaEndpoint::fromProvider($provider);
        [$user, $host] = $this->ownerParts();
        $args = [
            'repository', 'connect', 's3',
            '--bucket', $ep['bucket'],
            '--endpoint', $ep['endpoint'],
            '--prefix', $repository->fullPrefix($provider),
            '--config-file', "{$dir}/repository.config",
            '--cache-directory', "{$dir}/cache",
            '--content-cache-size-mb', '64',
            '--metadata-cache-size-mb', '64',
            '--no-persist-credentials',
            '--no-check-for-updates',
            '--disable-file-logging',
            '--disable-content-log',
            '--override-username', $user,
            '--override-hostname', $host,
        ];

        if ($ep['region'] !== null) {
            $args[] = '--region';
            $args[] = $ep['region'];
        }

        if ($ep['disable_tls']) {
            $args[] = '--disable-tls';
        }

        $this->exec($args, $env, $repository, $provider);
    }

    /**
     * @param  array<string, string>  $env
     */
    private function createS3(KopiaRepository $repository, StorageProvider $provider, string $dir, array $env): void
    {
        $ep = KopiaEndpoint::fromProvider($provider);
        [$user, $host] = $this->ownerParts();
        $args = [
            'repository', 'create', 's3',
            '--bucket', $ep['bucket'],
            '--endpoint', $ep['endpoint'],
            '--prefix', $repository->fullPrefix($provider),
            '--config-file', "{$dir}/repository.config",
            '--cache-directory', "{$dir}/cache",
            '--content-cache-size-mb', '64',
            '--metadata-cache-size-mb', '64',
            '--no-persist-credentials',
            '--no-check-for-updates',
            '--disable-file-logging',
            '--disable-content-log',
            '--override-username', $user,
            '--override-hostname', $host,
        ];

        if ($ep['region'] !== null) {
            $args[] = '--region';
            $args[] = $ep['region'];
        }

        if ($ep['disable_tls']) {
            $args[] = '--disable-tls';
        }

        if ($repository->object_lock_enabled) {
            $hours = max(24, $repository->object_lock_days * 24);
            $args[] = '--retention-mode';
            $args[] = 'COMPLIANCE';
            $args[] = '--retention-period';
            $args[] = "{$hours}h";
        }

        $this->exec($args, $env, $repository, $provider);
    }

    /**
     * @param  array<string, string>  $env
     */
    private function applyPolicyAndMaintenance(KopiaRepository $repository, string $dir, array $env): void
    {
        $provider = $repository->storageProvider;
        $policy = ['policy', 'set', '--global', '--compression', $repository->compression, '--keep-latest', '1'];

        foreach (['hourly', 'daily', 'weekly', 'monthly', 'annual'] as $unit) {
            $value = $repository->{"retention_{$unit}"};

            if ($value !== null) {
                $policy[] = "--keep-{$unit}";
                $policy[] = (string) $value;
            }
        }

        $this->exec([...$policy, ...$this->commonArgs($dir)], $env, $repository, $provider);

        $owner = (string) config('databases.kopia.maintenance_owner', 'forest@forest-cp');
        $maint = [
            'maintenance', 'set',
            '--owner', $owner,
            '--extend-object-locks='.($repository->object_lock_enabled ? 'true' : 'false'),
        ];

        $this->exec([...$maint, ...$this->commonArgs($dir)], $env, $repository, $provider);
    }

    /**
     * @param  array<string, string>  $env
     */
    private function readRepoId(string $dir, array $env, KopiaRepository $repository, StorageProvider $provider): string
    {
        $out = $this->exec(['repository', 'status', '--json', ...$this->commonArgs($dir)], $env, $repository, $provider);
        $decoded = json_decode($out, true);

        return is_array($decoded) && is_string($decoded['uniqueIDHex'] ?? null) ? $decoded['uniqueIDHex'] : '';
    }

    /**
     * @param  array<string, string>  $env
     * @return array{entries: list<array<string, mixed>>}
     */
    private function showDir(string $objectId, string $dir, array $env, KopiaRepository $repository, StorageProvider $provider): array
    {
        $out = $this->exec(['show', $objectId, ...$this->commonArgs($dir)], $env, $repository, $provider);
        $decoded = json_decode($out, true);

        if (! is_array($decoded) || ! is_array($decoded['entries'] ?? null)) {
            throw new RuntimeException('Kopia returned an unexpected directory listing.');
        }

        return ['entries' => array_values($decoded['entries'])];
    }

    /**
     * @return list<string>
     */
    private function commonArgs(string $dir): array
    {
        return [
            '--config-file', "{$dir}/repository.config",
            '--no-persist-credentials',
            '--disable-file-logging',
            '--disable-content-log',
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function ownerParts(): array
    {
        $owner = (string) config('databases.kopia.maintenance_owner', 'forest@forest-cp');
        $parts = explode('@', $owner, 2);

        return [$parts[0] ?: 'forest', $parts[1] ?? 'forest-cp'];
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    private function exec(array $args, array $env, KopiaRepository $repository, ?StorageProvider $provider, ?int $timeout = null): string
    {
        $binary = (string) config('databases.kopia.binary', 'kopia');
        $process = new Process([$binary, ...$args], null, $env, null, $timeout ?? (int) config('databases.kopia.timeouts.cli', 300));
        $process->run();

        if (! $process->isSuccessful()) {
            $err = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new RuntimeException($this->mask($err !== '' ? $err : "kopia exited with status {$process->getExitCode()}", $repository, $provider));
        }

        return $process->getOutput();
    }

    private function mask(string $message, KopiaRepository $repository, ?StorageProvider $provider): string
    {
        foreach ([$repository->repository_password, $provider?->access_key_id, $provider?->secret_access_key] as $secret) {
            if (is_string($secret) && $secret !== '') {
                $message = str_replace($secret, '***', $message);
            }
        }

        return mb_substr($message, 0, 1000);
    }

    private function isMissingRepo(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'not initialized')
            || str_contains($lower, 'repository not found')
            || str_contains($lower, 'no format blob')
            || str_contains($lower, 'unable to get repository format');
    }
}
