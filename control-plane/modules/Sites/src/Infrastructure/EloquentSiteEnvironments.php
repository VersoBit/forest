<?php

namespace Forest\Sites\Infrastructure;

use Forest\Sites\Application\Actions\SaveEnvironment;
use Forest\Sites\Contracts\Exceptions\EnvironmentChanged;
use Forest\Sites\Contracts\SiteEnvironments;
use Forest\Sites\Domain\Models\EnvironmentVersion;
use Forest\Sites\Domain\Models\Site;
use Illuminate\Support\Facades\DB;

final class EloquentSiteEnvironments implements SiteEnvironments
{
    public function __construct(private readonly SaveEnvironment $save) {}

    public function set(string $siteId, #[\SensitiveParameter] array $values, ?string $userId, string $auditAction, ?int $baseVersion = null): ?int
    {
        $site = Site::query()->findOrFail(strtolower($siteId));

        return DB::transaction(function () use ($site, $values, $userId, $auditAction, $baseVersion) {
            $current = EnvironmentVersion::query()->where('site_id', $site->id)->orderByDesc('version')->lockForUpdate()->first();

            if ($baseVersion !== null && $current !== null && $current->version !== $baseVersion) {
                throw new EnvironmentChanged("Someone saved version {$current->version} of the variables in the meantime.");
            }

            $variables = [...array_map('strval', $current->variables ?? []), ...array_map('strval', $values)];

            return ($this->save)($site, $variables, $current->exposed ?? [], $userId, $auditAction)?->version;
        });
    }

    public function redact(string $siteId, string $key, string $replacement): int
    {
        return DB::transaction(function () use ($siteId, $key, $replacement) {
            $rewritten = 0;

            foreach (EnvironmentVersion::query()->where('site_id', strtolower($siteId))->lockForUpdate()->get() as $version) {
                $variables = $version->variables;

                if (! array_key_exists($key, $variables) || (string) $variables[$key] === $replacement) {
                    continue;
                }

                $variables[$key] = $replacement;
                $version->forceFill(['variables' => $variables])->save();
                $rewritten++;
            }

            return $rewritten;
        });
    }
}
