<?php

namespace Forest\Databases\Infrastructure;

use Forest\Databases\Application\Actions\CreateInstance;
use Forest\Databases\Application\Actions\DeleteDatabase;
use Forest\Databases\Application\Actions\RestoreBackup;
use Forest\Databases\Application\Actions\RunDatabaseScript;
use Forest\Databases\Contracts\Data\DatabaseData;
use Forest\Databases\Contracts\DatabaseDirectory;
use Forest\Databases\Contracts\DatabaseProvisioner;
use Forest\Databases\Domain\Enums\BackupStatus;
use Forest\Databases\Domain\Enums\Engine;
use Forest\Databases\Domain\Models\Backup;
use Forest\Databases\Domain\Models\Database;
use Forest\Kernel\Security\BackupKeys;
use Illuminate\Validation\ValidationException;
use LogicException;

final class ActionDatabaseProvisioner implements DatabaseProvisioner
{
    public function __construct(
        private readonly CreateInstance $createInstance,
        private readonly DatabaseDirectory $directory,
        private readonly DeleteDatabase $deleteDatabase,
    ) {}

    public function create(string $organizationId, string $serverId, string $engine, string $name, ?string $actorId = null, array $options = []): DatabaseData
    {
        $requested = Engine::tryFrom(strtolower($engine))
            ?? throw ValidationException::withMessages(['engine' => 'Unknown database engine.']);

        $instance = ($this->createInstance)($organizationId, $serverId, $requested, [
            'name' => $name,
            // A compose image's tag ("16-alpine") picks the closest major Forest offers.
            'version' => $options['version'] ?? (isset($options['image_tag']) ? $requested->versionFromTag($options['image_tag']) : null),
            'database' => $options['database'] ?? null,
            'memory_mb' => $options['memory_mb'] ?? null,
            'cpus' => $options['cpus'] ?? null,
            'disk_gb' => $options['disk_gb'] ?? null,
            'environment_id' => $options['environment_id'] ?? null,
            'settings' => array_filter(array_intersect_key($options, array_flip(['eviction', 'persistence', 'max_connections'])), fn ($value) => $value !== null),
        ], $actorId);

        $database = $instance->databases()->reorder()->orderBy('created_at')->firstOrFail();

        return $this->directory->find($database->id) ?? throw new LogicException('Created database not found.');
    }

    public function delete(string $databaseId, bool $deleteVolume = false): void
    {
        if ($database = Database::query()->find(strtolower($databaseId))) {
            ($this->deleteDatabase)($database, withInstance: true, deleteVolume: $deleteVolume);
        }
    }

    public function restoreLatestBackup(string $sourceDatabaseId, string $targetDatabaseId, ?string $actorId = null): string
    {
        $target = Database::query()->with('instance')->find(strtolower($targetDatabaseId))
            ?? throw ValidationException::withMessages(['database' => 'The database to restore into no longer exists.']);
        $backup = Backup::query()
            ->where('database_id', strtolower($sourceDatabaseId))
            ->where('organization_id', $target->organization_id)
            ->where('type', 'logical')
            ->where('status', BackupStatus::Succeeded)
            ->where('encryption_mode', BackupKeys::CP)
            ->orderByDesc('finished_at')
            ->orderByDesc('created_at')
            ->get()
            ->first(fn (Backup $backup) => $backup->isRestorable())
            ?? throw ValidationException::withMessages(['backup' => 'The source database has no successful backup Forest can restore (customer-held keys need the key at restore time).']);

        return (app(RestoreBackup::class))($backup, $target->instance, $target->name, $actorId)->id;
    }

    public function runScript(string $databaseId, string $kind, string $script, string $key, int $timeout = 900): string
    {
        $database = Database::query()->with('instance')->find(strtolower($databaseId))
            ?? throw ValidationException::withMessages(['database' => 'The database no longer exists.']);

        return (app(RunDatabaseScript::class))($database, $kind, $script, $key, $timeout)->id;
    }
}
