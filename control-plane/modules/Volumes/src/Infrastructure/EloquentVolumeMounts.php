<?php

namespace Forest\Volumes\Infrastructure;

use Forest\Sites\Contracts\Data\SharedPath;
use Forest\Volumes\Contracts\AttachableType;
use Forest\Volumes\Contracts\Data\Mount;
use Forest\Volumes\Contracts\VolumeKind;
use Forest\Volumes\Contracts\VolumeMounts;
use Forest\Volumes\Domain\Enums\VolumeStatus;
use Forest\Volumes\Domain\Models\Attachment;

final class EloquentVolumeMounts implements VolumeMounts
{
    public function forSite(string $siteId, string $serverId): array
    {
        return Attachment::query()
            ->with('volume')
            ->where('attachable_type', AttachableType::Site)
            ->where('attachable_id', strtolower($siteId))
            ->whereHas('volume', fn ($q) => $q->where('server_id', $serverId)->whereIn('status', [VolumeStatus::Active, VolumeStatus::Pending]))
            ->orderBy('mount_path')
            ->get()
            ->filter(fn (Attachment $attachment) => $attachment->volume->kind->mountable())
            ->map(fn (Attachment $attachment) => new Mount($attachment->volume_id, $attachment->volume->mountSource(), $attachment->mount_path, $attachment->read_only))
            ->values()
            ->all();
    }

    public function sharedPaths(string $siteId): array
    {
        return Attachment::query()
            ->with('volume')
            ->where('attachable_type', AttachableType::Site)
            ->where('attachable_id', strtolower($siteId))
            ->whereHas('volume', fn ($q) => $q->where('kind', VolumeKind::SharedPath))
            ->get()
            ->sortBy(fn (Attachment $attachment) => (int) ($attachment->volume->options['position'] ?? 0))
            ->map(fn (Attachment $attachment) => new SharedPath($attachment->mount_path, $attachment->volume->sharedFile() ? 'file' : 'directory'))
            ->values()
            ->all();
    }
}
