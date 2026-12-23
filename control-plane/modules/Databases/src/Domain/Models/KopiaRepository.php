<?php

namespace Forest\Databases\Domain\Models;

use Forest\Kernel\Security\Casts\Sealed;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Per-organization direct-to-S3 Kopia repository configuration.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $storage_provider_id
 * @property string $prefix
 * @property string $repository_password
 * @property string $compression
 * @property bool $object_lock_enabled
 * @property int $object_lock_days
 * @property bool $default_for_new
 * @property ?int $retention_hourly
 * @property ?int $retention_daily
 * @property ?int $retention_weekly
 * @property ?int $retention_monthly
 * @property ?int $retention_annual
 * @property string $status pending|ready|failed
 * @property ?string $status_message
 * @property ?string $kopia_repo_id
 * @property ?Carbon $initialized_at
 * @property ?Carbon $verified_at
 * @property ?Carbon $last_maintenance_at
 * @property ?string $last_maintenance_status
 * @property ?string $last_maintenance_error
 * @property ?string $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ?StorageProvider $storageProvider
 */
class KopiaRepository extends Model
{
    use HasUlids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    public const COMPRESSIONS = ['zstd', 'zstd-fastest', 'zstd-better-compression', 's2-default', 'none'];

    protected $table = 'databases_kopia_repositories';

    /** @var list<string> */
    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['repository_password'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'repository_password' => Sealed::class,
            'object_lock_enabled' => 'boolean',
            'object_lock_days' => 'integer',
            'default_for_new' => 'boolean',
            'retention_hourly' => 'integer',
            'retention_daily' => 'integer',
            'retention_weekly' => 'integer',
            'retention_monthly' => 'integer',
            'retention_annual' => 'integer',
            'initialized_at' => 'datetime',
            'verified_at' => 'datetime',
            'last_maintenance_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<StorageProvider, $this>
     */
    public function storageProvider(): BelongsTo
    {
        return $this->belongsTo(StorageProvider::class);
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY && $this->storageProvider !== null;
    }

    /**
     * Full bucket prefix (trailing slash) combining the storage provider prefix, repository prefix, and org id.
     */
    public function fullPrefix(?StorageProvider $provider = null): string
    {
        $provider ??= $this->storageProvider;
        $parts = array_filter([
            trim((string) $provider?->prefix, '/'),
            trim($this->prefix, '/'),
            'org-'.strtolower($this->organization_id),
        ], fn (string $p) => $p !== '');

        return implode('/', $parts).'/';
    }

    public function sourceHost(): string
    {
        return 'forest-org-'.strtolower($this->organization_id);
    }

    /**
     * @return array{hourly: ?int, daily: ?int, weekly: ?int, monthly: ?int, annual: ?int}
     */
    public function retention(): array
    {
        return [
            'hourly' => $this->retention_hourly,
            'daily' => $this->retention_daily,
            'weekly' => $this->retention_weekly,
            'monthly' => $this->retention_monthly,
            'annual' => $this->retention_annual,
        ];
    }
}
