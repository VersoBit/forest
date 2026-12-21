<?php

namespace Forest\Builds\Application\Actions;

use Forest\Builds\Application\BuildProgress;
use Forest\Builds\Application\JobPayload;
use Forest\Builds\Contracts\BuildStatus;
use Forest\Builds\Domain\Models\Build;
use Forest\Builds\Domain\Models\Builder;
use Forest\Builds\Events\BuildUpdated;
use Forest\Sites\Contracts\NodeRuntime;
use Forest\Sites\Contracts\SiteDirectory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Hand the oldest eligible queued build to a polling builder. The claim is a conditional UPDATE, so
 * two builders polling at once never get the same build.
 */
final class AssignBuild
{
    private const CANDIDATE_BATCH = 10;

    public function __construct(
        private readonly JobPayload $payloads,
        private readonly BuildProgress $progress,
        private readonly SiteDirectory $sites,
    ) {}

    /**
     * @return ?array{build: Build, job: array<string, mixed>}
     */
    public function __invoke(Builder $builder, ?string $runId = null, ?string $name = null, bool $supportsNode26 = false): ?array
    {
        if (! $builder->enabled) {
            return null;
        }

        if ($supportsNode26) {
            return $this->assign($builder, $this->candidates($builder)->get(), $runId, $name, true);
        }

        $cursor = null;

        do {
            $candidates = $this->candidates($builder, $cursor)->get();

            if ($candidates->isEmpty()) {
                return null;
            }

            $cursor = $candidates->last();
            $eligible = $this->withoutNode26($candidates);

            if ($eligible->isNotEmpty() && ($assigned = $this->assign($builder, $eligible, $runId, $name, false)) !== null) {
                return $assigned;
            }
        } while (true);
    }

    private function candidates(Builder $builder, ?Build $after = null): \Illuminate\Database\Eloquent\Builder
    {
        return Build::query()
            ->where('status', BuildStatus::Queued)
            ->whereIn('mode', $builder->modes)
            ->when($builder->organization_id !== null, fn ($q) => $q->where('organization_id', $builder->organization_id))
            // Pinned (on-server) builds go only to the builder on their server; unpinned ones only to pool builders.
            ->where(fn ($q) => $q
                ->when($builder->server_id !== null, fn ($q) => $q->orWhere('builder_server_id', $builder->server_id))
                ->when($builder->pool, fn ($q) => $q->orWhereNull('builder_server_id'))
                ->when($builder->server_id === null && ! $builder->pool, fn ($q) => $q->whereRaw('1 = 0')))
            ->when($after !== null, function ($q) use ($after) {
                $createdAt = $after->getRawOriginal('created_at');
                $q->where(function ($q) use ($after, $createdAt) {
                    $q->where('created_at', '>', $createdAt)
                        ->orWhere(fn ($q) => $q->where('created_at', $createdAt)->where('id', '>', $after->id));
                });
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::CANDIDATE_BATCH);
    }

    /**
     * Drop opt-in Node builds for an old poller using site metadata only, without reading secrets.
     *
     * @param  Collection<int, Build>  $candidates
     * @return Collection<int, Build>
     */
    private function withoutNode26(Collection $candidates): Collection
    {
        $sites = $this->sites->findMany($candidates->pluck('site_id')->unique()->values()->all());

        return $candidates->filter(fn (Build $candidate) => ! NodeRuntime::isIsolated(($sites[$candidate->site_id] ?? null)?->nodeVersion))->values();
    }

    /**
     * @param  iterable<Build>  $candidates
     * @return ?array{build: Build, job: array<string, mixed>}
     */
    private function assign(Builder $builder, iterable $candidates, ?string $runId, ?string $name, bool $supportsNode26): ?array
    {
        foreach ($candidates as $candidate) {
            $key = $candidate->mode === 'native' ? JobPayload::artifactKey($candidate) : null;

            $claimed = Build::query()->whereKey($candidate->id)->where('status', BuildStatus::Queued)->update([
                'status' => BuildStatus::Assigned,
                'builder_id' => $builder->id,
                'assigned_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
                'builder_name' => $name,
                'builder_run_id' => $runId,
                'heartbeat_at' => now(),
                'artifact_key' => $key,
                'updated_at' => now(),
            ]);

            if ($claimed !== 1) {
                continue;
            }

            $build = $candidate->refresh();

            // Recheck after claiming: the site may have switched to Node 26 after candidate selection. Skip without
            // fetching credentials, logging or failing the build, and restore it to the queue untouched.
            if (! $supportsNode26 && $this->needsNode26($build)) {
                $this->release($build, $builder);

                continue;
            }

            try {
                $job = $this->payloads->for($build);
            } catch (Throwable $e) {
                $this->progress->fail($build, 'Could not prepare the build: '.$e->getMessage());

                continue;
            }

            // The site may also have switched while the payload was being prepared (or the payload itself may carry
            // node_version). Never hand that job to a poller that does not advertise Node 26 support.
            if (! $supportsNode26 && (
                $this->needsNode26($build)
                || (isset($job['node_version']) && NodeRuntime::isIsolated((string) $job['node_version']))
            )) {
                $this->release($build, $builder);

                continue;
            }

            $this->progress->log($build, ["Assigned to builder {$builder->name} (attempt {$build->attempts}).\n"]);
            BuildUpdated::dispatch($build->id, $build->status->value, $build->progress, null);

            return ['build' => $build, 'job' => $job];
        }

        return null;
    }

    private function needsNode26(Build $build): bool
    {
        return NodeRuntime::isIsolated($this->sites->find($build->site_id)?->nodeVersion);
    }

    /**
     * Return a claimed build to the queue when an old poller must not receive it, undoing the claim fields and
     * attempt increment without logging, dispatching events or marking it failed.
     */
    private function release(Build $build, Builder $builder): void
    {
        Build::query()
            ->whereKey($build->id)
            ->where('status', BuildStatus::Assigned)
            ->where('builder_id', $builder->id)
            ->update([
                'status' => BuildStatus::Queued,
                'builder_id' => null,
                'builder_name' => null,
                'builder_run_id' => null,
                'assigned_at' => null,
                'heartbeat_at' => null,
                'artifact_key' => null,
                'attempts' => DB::raw('case when attempts > 0 then attempts - 1 else 0 end'),
                'updated_at' => now(),
            ]);
    }
}
