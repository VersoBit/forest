<?php

use Forest\Databases\Contracts\BackupBackend;
use Forest\Databases\Contracts\DrillStatus;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Models\StorageProvider;
use Forest\Databases\Infrastructure\Kopia\KopiaRunner;
use Forest\Identity\Contracts\Role;
use Forest\Kernel\Network\EndpointGuard;
use Forest\Volumes\Application\AgentCommands;
use Forest\Volumes\Contracts\AttachableType;
use Forest\Volumes\Contracts\VolumeKind;
use Forest\Volumes\Domain\Models\Attachment;
use Forest\Volumes\Domain\Models\BackupSchedule;
use Forest\Volumes\Domain\Models\Operation;
use Forest\Volumes\Domain\Models\VolumeBackup;
use Forest\Volumes\Domain\Models\VolumeDrill;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeAgentGateway;

require_once __DIR__.'/../Support/helpers.php';

final class FakeVolumeKopiaRunner implements KopiaRunner
{
    /** @var list<array{root: string, path: string}> */
    public array $browsed = [];

    /** @var list<string> */
    public array $deletedSnapshots = [];

    public function initializeOrConnect(KopiaRepository $repository, StorageProvider $provider): string
    {
        return 'vol-repo-1';
    }

    public function verify(KopiaRepository $repository, StorageProvider $provider): string
    {
        return 'vol-repo-1';
    }

    public function applyPolicy(KopiaRepository $repository, StorageProvider $provider): void {}

    public function browse(KopiaRepository $repository, StorageProvider $provider, string $rootId, string $path = ''): array
    {
        $this->browsed[] = ['root' => $rootId, 'path' => $path];

        return [
            'path' => $path,
            'entries' => [
                ['name' => 'avatar.png', 'path' => ltrim("{$path}/avatar.png", '/'), 'type' => 'file', 'size' => 1024, 'mtime' => '2026-12-23T01:00:00Z'],
            ],
            'total' => 1,
            'truncated' => false,
        ];
    }

    public function deleteSnapshot(KopiaRepository $repository, StorageProvider $provider, string $snapshotId): void
    {
        $this->deletedSnapshots[] = $snapshotId;
    }

    public function runMaintenance(KopiaRepository $repository, StorageProvider $provider, bool $full): void {}
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-23 04:00:00');
    Http::fake();
    app()->instance(EndpointGuard::class, new EndpointGuard(fn () => ['93.184.216.34']));
    $this->agents = FakeAgentGateway::install();
    $this->kopiaRunner = new FakeVolumeKopiaRunner;
    app()->instance(KopiaRunner::class, $this->kopiaRunner);
    [$this->user, $this->organization] = actingAsMember(Role::Admin);
    $this->server = volumes_server($this->organization->id);
    $this->provider = databases_provider($this->organization);
    $this->repo = KopiaRepository::query()->create([
        'organization_id' => $this->organization->id,
        'storage_provider_id' => $this->provider->id,
        'prefix' => 'kopia',
        'compression' => 'zstd',
        'repository_password' => str_repeat('k', 64),
        'status' => KopiaRepository::STATUS_READY,
        'initialized_at' => now(),
        'verified_at' => now(),
    ]);
    $this->volume = volumes_volume($this->organization->id, $this->server, 'uploads', VolumeKind::Docker);
});

afterEach(fn () => Carbon::setTestNow());

it('gives kopia volume commands the four-hour timeout and honors config overrides', function () {
    expect(AgentCommands::timeout('kopia.volume.backup'))->toBe(4 * 3600)
        ->and(AgentCommands::timeout('kopia.volume.restore'))->toBe(4 * 3600)
        ->and(AgentCommands::timeout('kopia.volume.drill'))->toBe(4 * 3600);

    config([
        'volumes.timeouts.archive' => 7200,
        'volumes.timeouts.restore' => 3600,
        'volumes.timeouts.drill' => 1800,
    ]);

    expect(AgentCommands::timeout('kopia.volume.backup'))->toBe(7200)
        ->and(AgentCommands::timeout('kopia.volume.restore'))->toBe(3600)
        ->and(AgentCommands::timeout('kopia.volume.drill'))->toBe(1800);
});

it('snapshots a docker volume via Kopia, browses and restores selected paths safely, drills, and deletes', function () {
    $this->post("/volumes/{$this->volume->id}/backups", [
        'backend' => 'kopia',
        'consistency' => 'none',
    ])->assertSessionHasNoErrors();

    $command = $this->agents->last('kopia.volume.backup');
    expect(databases_schema_errors($command))->toBe([])
        ->and($command['timeout'])->toBe(4 * 3600)
        ->and($command['payload']['kopia']['password'])->toBe($this->repo->repository_password);

    $this->agents->succeed($command['handle'], [
        'snapshot_id' => 'vol-snap-001',
        'root_id' => 'kvol-root-001',
        'source_host' => "forest-org-{$this->organization->id}",
        'source_path' => $command['payload']['source_path'],
        'size_bytes' => 4096,
        'files' => 12,
        'dirs' => 3,
        'duration_ms' => 150,
    ]);

    $backup = VolumeBackup::query()->sole();
    expect($backup->backend)->toBe(BackupBackend::Kopia)
        ->and($backup->kopia_snapshot_id)->toBe('vol-snap-001')
        ->and($backup->kopia_root_id)->toBe('kvol-root-001')
        ->and($backup->restorable())->toBeTrue();

    // Ephemeral credentials are forgotten once settled.
    $stored = $this->agents->commands[$command['handle']->id]['payload']['kopia'];
    expect($stored['access_key_id'])->toBe('[forgotten]')
        ->and($stored['secret_access_key'])->toBe('[forgotten]')
        ->and($stored['password'])->toBe('[forgotten]');

    // Export key is refused for Kopia backups.
    $this->withSession(['identity.reauthenticated_at' => time()])
        ->postJson("/volumes/backups/{$backup->id}/key")
        ->assertUnprocessable();

    // Browse snapshot (audited, admin only).
    $browse = $this->getJson("/volumes/backups/{$backup->id}/browse?path=images")->assertOk();
    expect($browse->json('data.path'))->toBe('images')
        ->and($browse->json('data.entries.0.path'))->toBe('images/avatar.png')
        ->and($this->kopiaRunner->browsed)->toBe([['root' => 'kvol-root-001', 'path' => 'images']]);
    $this->assertDatabaseHas('identity_audit_log', ['action' => 'volumes.snapshot_browsed']);

    // Viewer/member without browse permission is forbidden.
    [$viewer] = memberOf($this->organization, Role::Viewer);
    $this->actingAs($viewer)->getJson("/volumes/backups/{$backup->id}/browse")->assertForbidden();
    $this->actingAs($this->user);

    // Path traversal is refused.
    $this->postJson("/volumes/backups/{$backup->id}/restore-paths", [
        'paths' => ['../etc/passwd'],
    ])->assertUnprocessable();

    // Granular restore dispatches kopia.volume.restore mode=paths with overwrite=false by default.
    $this->postJson("/volumes/backups/{$backup->id}/restore-paths", [
        'paths' => ['images/avatar.png'],
        'target_subpath' => 'recovered',
    ])->assertStatus(202);

    $restoreCmd = $this->agents->last('kopia.volume.restore');
    expect(databases_schema_errors($restoreCmd))->toBe([])
        ->and($restoreCmd['payload']['mode'])->toBe('paths')
        ->and($restoreCmd['payload']['paths'])->toBe(['images/avatar.png'])
        ->and($restoreCmd['payload']['target_subpath'])->toBe('recovered')
        ->and($restoreCmd['payload']['overwrite'])->toBeFalse();
    $this->assertDatabaseHas('identity_audit_log', ['action' => 'volumes.snapshot_paths_restored']);

    $this->agents->succeed($restoreCmd['handle'], [
        'bytes' => 1024,
        'files' => 1,
        'duration_ms' => 80,
        'restored_paths' => ['recovered/images/avatar.png'],
    ]);
    expect(Operation::query()->latest('id')->first()->status->value)->toBe('succeeded')
        ->and($this->agents->commands[$restoreCmd['handle']->id]['payload']['kopia']['password'])->toBe('[forgotten]');

    // Full-volume restore dispatches kopia.volume.restore mode=volume and forgets secrets on settle.
    $this->post("/volumes/backups/{$backup->id}/restore", [
        'server_id' => $this->server->id,
        'name' => 'uploads-restored',
    ])->assertSessionHasNoErrors();

    $fullRestoreCmd = $this->agents->last('kopia.volume.restore');
    expect(databases_schema_errors($fullRestoreCmd))->toBe([])
        ->and($fullRestoreCmd['payload']['mode'])->toBe('volume')
        ->and($fullRestoreCmd['payload']['root_id'])->toBe('kvol-root-001');

    $this->agents->succeed($fullRestoreCmd['handle'], [
        'bytes' => 4096,
        'files' => 12,
        'duration_ms' => 120,
    ]);
    expect(Operation::query()->latest('id')->first()->status->value)->toBe('succeeded')
        ->and($this->agents->commands[$fullRestoreCmd['handle']->id]['payload']['kopia']['password'])->toBe('[forgotten]');

    // Volume schedule + drill dispatches kopia.volume.drill and verifies backup.
    $this->post("/volumes/{$this->volume->id}/schedules", [
        'backend' => 'kopia',
        'cron' => '0 3 * * *',
        'drill' => 'weekly',
    ])->assertSessionHasNoErrors();
    $schedule = BackupSchedule::query()->sole();
    $backup->forceFill(['schedule_id' => $schedule->id])->save();

    $this->post("/volumes/schedules/{$schedule->id}/drill")->assertSessionHasNoErrors();
    $drillCmd = $this->agents->last('kopia.volume.drill');
    expect(databases_schema_errors($drillCmd))->toBe([])
        ->and($drillCmd['payload']['root_id'])->toBe('kvol-root-001');

    $this->agents->succeed($drillCmd['handle'], [
        'status' => 'passed',
        'checks' => [],
        'download_ms' => 50,
        'restore_ms' => 100,
        'duration_ms' => 150,
        'files' => 12,
        'bytes' => 4096,
    ]);
    expect(VolumeDrill::query()->sole()->status)->toBe(DrillStatus::Passed)
        ->and($backup->fresh()->verified_at)->not->toBeNull();

    // Deleting backup removes snapshot from Kopia runner.
    $this->delete("/volumes/backups/{$backup->id}")->assertSessionHasNoErrors();
    expect($this->kopiaRunner->deletedSnapshots)->toBe(['vol-snap-001']);
});

it('backs up shared directory volumes via Kopia on the site leader and rejects single shared files and bind mounts', function () {
    $site = volumes_docker_site($this->organization->id, [$this->server]);

    $sharedDir = volumes_volume($this->organization->id, $this->server, 'storage', VolumeKind::SharedPath, [
        'server_id' => null,
        'host_path' => '/home/forest/site/shared/storage',
        'options' => ['shared_type' => 'directory'],
    ]);
    Attachment::query()->create([
        'volume_id' => $sharedDir->id,
        'attachable_type' => AttachableType::Site,
        'attachable_id' => $site->id,
        'mount_path' => 'storage',
        'read_only' => false,
    ]);

    $this->post("/volumes/{$sharedDir->id}/backups", ['backend' => 'kopia'])->assertSessionHasNoErrors();
    $cmd = $this->agents->last('kopia.volume.backup');
    expect(databases_schema_errors($cmd))->toBe([])
        ->and($cmd['payload']['volume']['kind'])->toBe('shared_path')
        ->and($cmd['payload']['volume']['path'])->toBe('/home/forest/site/shared/storage');

    $sharedFile = volumes_volume($this->organization->id, $this->server, 'env-file', VolumeKind::SharedPath, [
        'server_id' => null,
        'host_path' => '/home/forest/site/shared/.env',
        'options' => ['shared_file' => true],
    ]);
    $this->post("/volumes/{$sharedFile->id}/backups", ['backend' => 'kopia'])->assertSessionHasErrors('volume');

    $bind = volumes_volume($this->organization->id, $this->server, 'host-etc', VolumeKind::Bind, [
        'host_path' => '/etc/custom',
    ]);
    $this->post("/volumes/{$bind->id}/backups", ['backend' => 'kopia'])->assertSessionHasErrors('volume');
});
