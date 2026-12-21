<?php

namespace Forest\Volumes\Application\Actions;

use Forest\Sites\Contracts\ComposeInspector;
use Forest\Volumes\Contracts\AttachableType;
use Forest\Volumes\Contracts\VolumeKind;
use Forest\Volumes\Domain\Enums\VolumeStatus;
use Forest\Volumes\Domain\Models\Attachment;
use Forest\Volumes\Domain\Models\Volume;
use Illuminate\Support\Facades\DB;

/**
 * A compose stack goes live on a server: each named volume of its (rendered) file is a docker volume of that server,
 * attached to the services that mount it. Compose names the Docker volume <project>_<key> unless the file sets `name:`
 * (or it is `external`: then its key). Only <project>_<key> volumes are the stack's own: a `name:` could point at any
 * Docker volume of the server (another stack's, a protected one), so those and `external` ones are recorded as
 * external — never deleted by Forest. Volumes the file dropped keep their data, unattached.
 */
final class SyncComposeVolumes
{
    public function __construct(private readonly ComposeInspector $inspector) {}

    public function __invoke(string $organizationId, string $siteId, string $serverId, string $project, string $yaml): void
    {
        $summary = $this->inspector->parse($yaml);

        if (! $summary->valid()) {
            return;
        }

        /** @var array<string, list<array{service: string, target: string, read_only: bool}>> $mounts by volume key */
        $mounts = [];

        foreach ($summary->services as $service) {
            foreach ($service->namedMounts as $mount) {
                $mounts[$mount['volume']][] = ['service' => $service->name, 'target' => $mount['target'], 'read_only' => $mount['read_only']];
            }
        }

        DB::transaction(function () use ($organizationId, $siteId, $serverId, $project, $summary, $mounts) {
            $existing = Volume::query()
                ->where('server_id', $serverId)
                ->where('options->compose->site_id', $siteId)
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (Volume $volume) => (string) $volume->composeKey());

            foreach ($summary->volumeDefinitions + array_fill_keys($summary->volumes, ['name' => null, 'external' => false]) as $key => $definition) {
                $key = (string) $key;
                // External volumes are never prefixed with the project.
                $dockerName = $definition['name'] ?? ($definition['external'] ? $key : "{$project}_{$key}");
                $external = (bool) $definition['external'] || $dockerName !== "{$project}_{$key}";

                if (preg_match(Volume::DOCKER_NAME, $dockerName) !== 1) {
                    continue;
                }

                $volume = $existing->get($key) ?? Volume::query()->create([
                    'organization_id' => $organizationId,
                    'server_id' => $serverId,
                    'name' => $this->name($serverId, "{$project}-{$key}"),
                    'kind' => VolumeKind::Docker,
                    'docker_name' => $dockerName,
                    'options' => ['compose' => ['site_id' => $siteId, 'key' => $key], 'external' => $external],
                    // Compose creates it with the stack's `up`.
                    'status' => VolumeStatus::Active,
                ]);

                if ($volume->docker_name !== $dockerName || $volume->external() !== $external) {
                    $volume->forceFill(['docker_name' => $dockerName, 'options' => [...(array) $volume->options, 'external' => $external]])->save();
                }

                $this->attach($volume, $siteId, $mounts[$key] ?? []);
                $existing->forget($key);
            }

            // Dropped from the file: the data stays (Docker keeps the volume), the attachments go.
            foreach ($existing as $volume) {
                $volume->attachments()->delete();
            }
        });
    }

    /** A name no other volume of the server has (a user may have taken <project>-<key>). */
    private function name(string $serverId, string $name): string
    {
        $name = mb_substr($name, 0, 100);
        $candidate = $name;

        for ($i = 2; Volume::query()->where('server_id', $serverId)->where('name', $candidate)->exists(); $i++) {
            $candidate = "{$name}-{$i}";
        }

        return $candidate;
    }

    /**
     * @param  list<array{service: string, target: string, read_only: bool}>  $mounts
     */
    private function attach(Volume $volume, string $siteId, array $mounts): void
    {
        $current = $volume->attachments()->get();
        $wanted = [];

        foreach ($mounts as $mount) {
            $wanted["{$mount['service']}\n{$mount['target']}"] = $mount;
        }

        foreach ($current as $attachment) {
            /** @var Attachment $attachment */
            $key = "{$attachment->service}\n{$attachment->mount_path}";

            if (! isset($wanted[$key])) {
                $attachment->delete();

                continue;
            }

            if ($attachment->read_only !== $wanted[$key]['read_only']) {
                $attachment->forceFill(['read_only' => $wanted[$key]['read_only']])->save();
            }

            unset($wanted[$key]);
        }

        foreach ($wanted as $mount) {
            $volume->attachments()->create([
                'attachable_type' => AttachableType::ComposeService,
                'attachable_id' => $siteId,
                'service' => mb_substr($mount['service'], 0, 128),
                'mount_path' => mb_substr($mount['target'], 0, 1024),
                'read_only' => $mount['read_only'],
            ]);
        }
    }
}
