<?php

use Forest\Alerting\Contracts\AlertConditions;
use Forest\Alerting\Contracts\Data\AlertData;
use Forest\Databases\Application\Actions\RunKopiaMaintenance;
use Forest\Databases\Contracts\BackupBackend;
use Forest\Databases\Contracts\DrillStatus;
use Forest\Databases\Domain\Models\Backup;
use Forest\Databases\Domain\Models\BackupSchedule;
use Forest\Databases\Domain\Models\Drill;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Models\Restore;
use Forest\Databases\Domain\Models\StorageProvider;
use Forest\Databases\Infrastructure\Kopia\KopiaRunner;
use Forest\Identity\Contracts\Role;
use Forest\Kernel\Security\Sealer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAgentGateway;

require_once __DIR__.'/../Support/helpers.php';

final class FakeKopiaRunner implements KopiaRunner
{
    public int $initCalls = 0;

    public int $policyCalls = 0;

    public int $verifyCalls = 0;

    /** @var list<string> */
    public array $deletedSnapshots = [];

    /** @var list<bool> */
    public array $maintenanceCalls = [];

    public ?RuntimeException $failMaintenance = null;

    public function initializeOrConnect(KopiaRepository $repository, StorageProvider $provider): string
    {
        $this->initCalls++;

        return 'fake-repo-id-1234';
    }

    public function verify(KopiaRepository $repository, StorageProvider $provider): string
    {
        $this->verifyCalls++;

        return 'fake-repo-id-1234';
    }

    public function applyPolicy(KopiaRepository $repository, StorageProvider $provider): void
    {
        $this->policyCalls++;
    }

    public function browse(KopiaRepository $repository, StorageProvider $provider, string $rootId, string $path = ''): array
    {
        return ['path' => $path, 'entries' => [], 'total' => 0, 'truncated' => false];
    }

    public function deleteSnapshot(KopiaRepository $repository, StorageProvider $provider, string $snapshotId): void
    {
        $this->deletedSnapshots[] = $snapshotId;
    }

    public function runMaintenance(KopiaRepository $repository, StorageProvider $provider, bool $full): void
    {
        $this->maintenanceCalls[] = $full;

        if ($this->failMaintenance !== null) {
            throw $this->failMaintenance;
        }
    }
}

beforeEach(function () {
    databases_fake_dns();
    Carbon::setTestNow('2026-12-23 04:00:00');
    $this->agents = FakeAgentGateway::install();
    $this->kopia = new FakeKopiaRunner;
    app()->instance(KopiaRunner::class, $this->kopia);
    [$this->user, $this->organization] = actingAsMember(Role::Admin);
    $this->engine = databases_instance($this->organization, 'postgresql');
    $this->db = databases_active_db($this->engine, 'app');
    $this->provider = databases_provider($this->organization);
});

afterEach(fn () => Carbon::setTestNow());

function configureKopiaRepo(object $test, array $overrides = []): KopiaRepository
{
    $test->post('/databases/kopia', [
        'storage_provider_id' => $test->provider->id,
        'prefix' => 'kopia',
        'compression' => 'zstd',
        'object_lock_enabled' => true,
        'object_lock_days' => 30,
        'default_for_new' => true,
        'retention_hourly' => 24,
        'retention_daily' => 14,
        'retention_weekly' => 4,
        'retention_monthly' => 6,
        'retention_annual' => 0,
        ...$overrides,
    ])->assertSessionHasNoErrors();

    return KopiaRepository::query()->where('organization_id', $test->organization->id)->sole();
}

it('configures an org Kopia repository with a sealed password and gates Recovery Kit export by reauth', function () {
    $repo = configureKopiaRepo($this);

    expect($this->kopia->initCalls)->toBe(1)
        ->and($repo->status)->toBe(KopiaRepository::STATUS_READY)
        ->and($repo->kopia_repo_id)->toBe('fake-repo-id-1234')
        ->and($repo->default_for_new)->toBeTrue()
        ->and(strlen($repo->repository_password))->toBe(64)
        ->and(DB::table('databases_kopia_repositories')->where('id', $repo->id)->value('repository_password'))->toStartWith(Sealer::PREFIX)
        ->and($repo->toArray())->not->toHaveKey('repository_password');

    // Policy updates call applyPolicy instead of re-initializing.
    $this->put('/databases/kopia', [
        'storage_provider_id' => $this->provider->id,
        'prefix' => 'kopia',
        'compression' => 's2-default',
        'default_for_new' => false,
    ])->assertSessionHasNoErrors();
    expect($this->kopia->policyCalls)->toBe(1)
        ->and($repo->fresh()->compression)->toBe('s2-default');

    // Recovery kit requires recent re-authentication and is audited.
    $this->postJson('/databases/kopia/recovery-kit')->assertStatus(423);
    $this->assertDatabaseMissing('identity_audit_log', ['action' => 'databases.kopia_recovery_kit_exported']);

    $kit = $this->withSession(['identity.reauthenticated_at' => time()])
        ->postJson('/databases/kopia/recovery-kit')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');

    expect($kit->json('password'))->toBe($repo->fresh()->repository_password)
        ->and($kit->json('command'))->toContain('kopia repository connect s3')
        ->and($kit->json('prefix'))->toBe("acme/kopia/org-{$this->organization->id}/");
    $this->assertDatabaseHas('identity_audit_log', ['action' => 'databases.kopia_recovery_kit_exported']);

    // Foreign user cannot access recovery kit.
    [$stranger] = memberOf();
    $this->actingAs($stranger)->withSession(['identity.reauthenticated_at' => time()])
        ->postJson('/databases/kopia/recovery-kit')
        ->assertNotFound();
});

it('runs Kopia database and keystore backups, forgets ephemeral secrets, restores, and drills', function () {
    $repo = configureKopiaRepo($this);

    // Manual SQL backup with backend=kopia and no storage_provider_id.
    $this->post("/databases/databases/{$this->db->id}/backups", [
        'backend' => 'kopia',
    ])->assertSessionHasNoErrors();

    $command = $this->agents->last('kopia.db.backup');
    expect(databases_schema_errors($command))->toBe([])
        ->and($command['payload']['kopia']['password'])->toBe($repo->repository_password)
        ->and($command['payload']['kopia']['access_key_id'])->toBe($this->provider->access_key_id)
        ->and($command['payload']['uncompressed'])->toBeTrue();

    $this->agents->succeed($command['handle'], [
        'snapshot_id' => 'snap-pg-001',
        'root_id' => 'kroot-pg-001',
        'source_host' => "forest-org-{$this->organization->id}",
        'source_path' => $command['payload']['source_path'],
        'size_bytes' => 2048,
        'uncompressed_bytes' => 8192,
        'plaintext_sha256' => str_repeat('b', 64),
        'format' => 'pg_dump_custom',
        'table_counts' => ['public.users' => 42],
        'duration_ms' => 320,
    ]);

    $backup = Backup::query()->sole();
    expect($backup->backend)->toBe(BackupBackend::Kopia)
        ->and($backup->kopia_snapshot_id)->toBe('snap-pg-001')
        ->and($backup->kopia_root_id)->toBe('kroot-pg-001')
        ->and($backup->kopia_format)->toBe('pg_dump_custom')
        ->and($backup->encryption_mode)->toBe('cp')
        ->and($backup->isRestorable())->toBeTrue();

    // Ephemeral secrets are forgotten from the stored fleet command payload once settled.
    $stored = $this->agents->commands[$command['handle']->id]['payload']['kopia'];
    expect($stored['access_key_id'])->toBe('[forgotten]')
        ->and($stored['secret_access_key'])->toBe('[forgotten]')
        ->and($stored['password'])->toBe('[forgotten]');

    // Direct download and single-backup key export are refused for Kopia backups.
    $this->get("/databases/backups/{$backup->id}/download")->assertStatus(302)->assertSessionHasErrors('backup');
    $this->withSession(['identity.reauthenticated_at' => time()])->postJson("/databases/backups/{$backup->id}/key")->assertUnprocessable();

    // Restore dispatches kopia.db.restore and forgets secrets on settle.
    databases_active_db($this->engine, 'app_restored');
    $this->post("/databases/backups/{$backup->id}/restore", [
        'database_instance_id' => $this->engine->id,
        'database' => 'app_restored',
        'confirm' => 'app_restored',
    ])->assertSessionHasNoErrors();

    $restoreCmd = $this->agents->last('kopia.db.restore');
    expect(databases_schema_errors($restoreCmd))->toBe([])
        ->and($restoreCmd['payload']['root_id'])->toBe('kroot-pg-001');
    $this->agents->succeed($restoreCmd['handle'], ['bytes' => 8192, 'duration_ms' => 450]);
    expect(Restore::query()->sole()->status->value)->toBe('succeeded')
        ->and($this->agents->commands[$restoreCmd['handle']->id]['payload']['kopia']['password'])->toBe('[forgotten]');

    // Kopia schedule + drill dispatches kopia.db.drill and verifies the backup on pass.
    $this->post("/databases/instances/{$this->engine->id}/schedules", [
        'name' => 'Kopia hourly',
        'backend' => 'kopia',
        'database_ids' => [$this->db->id],
        'cron' => '0 * * * *',
        'drill' => 'weekly',
    ])->assertSessionHasNoErrors();
    $schedule = BackupSchedule::query()->sole();
    $backup->forceFill(['schedule_id' => $schedule->id])->save();

    $this->post("/databases/schedules/{$schedule->id}/drill")->assertSessionHasNoErrors();
    $drillCmd = $this->agents->last('kopia.db.drill');
    expect(databases_schema_errors($drillCmd))->toBe([])
        ->and($drillCmd['payload']['root_id'])->toBe('kroot-pg-001');

    $this->agents->succeed($drillCmd['handle'], [
        'status' => 'passed',
        'checks' => [],
        'download_ms' => 100,
        'restore_ms' => 200,
        'duration_ms' => 300,
        'tables' => 1,
    ]);
    expect(Drill::query()->sole()->status)->toBe(DrillStatus::Passed)
        ->and($backup->fresh()->verified_at)->not->toBeNull();

    // Keystore (Valkey) backup works over Kopia too.
    $valkey = databases_instance($this->organization, 'valkey');
    $kv = databases_active_db($valkey, 'default');
    $this->post("/databases/databases/{$kv->id}/backups", ['backend' => 'kopia'])->assertSessionHasNoErrors();
    $kvCmd = $this->agents->last('kopia.db.backup');
    expect(databases_schema_errors($kvCmd))->toBe([])
        ->and($kvCmd['payload']['engine'])->toBe('valkey');

    // Deleting a Kopia backup deletes the snapshot manifest via the runner.
    $this->delete("/databases/backups/{$backup->id}")->assertSessionHasNoErrors();
    expect($this->kopia->deletedSnapshots)->toBe(['snap-pg-001']);
});

it('alerts when Kopia maintenance fails, guards deletes, and serves baked binaries', function () {
    $repo = configureKopiaRepo($this);

    // Cannot delete linked storage provider or repo with active Kopia schedule.
    $this->delete("/databases/storage/{$this->provider->id}")->assertSessionHasErrors('provider');

    $this->post("/databases/instances/{$this->engine->id}/schedules", [
        'name' => 'Kopia daily',
        'backend' => 'kopia',
        'database_ids' => [$this->db->id],
        'cron' => '0 3 * * *',
    ])->assertSessionHasNoErrors();
    $schedule = BackupSchedule::query()->sole();
    $this->delete('/databases/kopia')->assertSessionHasErrors('kopia');

    // Maintenance failure sets status and observes databases.kopia_maintenance_failed alert.
    $observed = [];
    app()->instance(AlertConditions::class, new class($observed) implements AlertConditions
    {
        public function __construct(public array &$observed) {}

        public function observe(string $organizationId, string $key, ?bool $holds, Closure $alert, ?Closure $recovery = null, int $forSeconds = 0, bool $announceRecovery = true): void
        {
            $data = $holds ? $alert() : ($recovery ? $recovery() : null);
            $this->observed[] = ['key' => $key, 'firing' => $holds, 'type' => $data instanceof AlertData ? $data->type : null];
        }

        public function clearExcept(string $organizationId, string $prefix, array $keep = []): void {}
    });

    $this->kopia->failMaintenance = new RuntimeException('S3 unreachable');
    expect(app(RunKopiaMaintenance::class)($repo, true))->toBeFalse()
        ->and($repo->fresh()->last_maintenance_status)->toBe('failed')
        ->and($observed[0])->toMatchArray(['firing' => true, 'type' => RunKopiaMaintenance::ALERT_FAILED]);

    // Recovery clears the alert.
    $this->kopia->failMaintenance = null;
    expect(app(RunKopiaMaintenance::class)($repo->fresh(), false))->toBeTrue()
        ->and($repo->fresh()->last_maintenance_status)->toBe('succeeded')
        ->and($observed[1])->toMatchArray(['firing' => false, 'type' => RunKopiaMaintenance::ALERT_FAILED]);

    // Baked Kopia binary route returns 200 with SHA-256 header when present, 404 when absent.
    $binDir = rtrim(sys_get_temp_dir(), '/').'/kopia-bin-route-'.bin2hex(random_bytes(5));
    mkdir($binDir, 0755, true);
    file_put_contents("{$binDir}/kopia-linux-amd64", 'fake-binary-bytes');
    config()->set('databases.kopia.binaries_path', $binDir);

    try {
        $this->get('/install/kopia/kopia-linux-amd64')
            ->assertOk()
            ->assertHeader('X-Checksum-Sha256', hash('sha256', 'fake-binary-bytes'));
        $this->get('/install/kopia/kopia-linux-arm64')->assertNotFound();
    } finally {
        File::deleteDirectory($binDir);
    }

    // Once schedule is removed, disconnecting Kopia leaves storage provider intact.
    $schedule->delete();
    $this->delete('/databases/kopia')->assertSessionHasNoErrors();
    expect(KopiaRepository::query()->count())->toBe(0)
        ->and(StorageProvider::query()->whereKey($this->provider->id)->exists())->toBeTrue();
});
