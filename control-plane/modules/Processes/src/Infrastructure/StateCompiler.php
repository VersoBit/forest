<?php

namespace Forest\Processes\Infrastructure;

use Forest\Deployments\Contracts\Data\LiveRelease;
use Forest\Deployments\Contracts\LiveReleases;
use Forest\Kernel\Support\PayloadHash;
use Forest\Limits\Contracts\ResourceLimits;
use Forest\Processes\Application\OctaneRoutes;
use Forest\Processes\Contracts\ScheduleSources;
use Forest\Processes\Domain\Models\Daemon;
use Forest\Processes\Domain\Models\OctaneRoute;
use Forest\Processes\Domain\Models\Schedule;
use Forest\Processes\Domain\Models\Worker;
use Forest\Servers\Contracts\FrankenPhpRuntime;
use Forest\Sites\Contracts\Data\LaravelSettings;
use Forest\Sites\Contracts\Data\SiteData;
use Forest\Sites\Contracts\NodeRuntime;
use Forest\Sites\Contracts\OctaneServer;
use Forest\Sites\Contracts\SecretVariables;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Sites\Contracts\SiteRuntime;
use Forest\Sites\Contracts\TargetStatus;
use Illuminate\Support\Collection;

/**
 * Compiles the complete desired proc.apply and cron.apply payloads of one server from every site
 * targeting it — ready targets only (the site user must exist before anything runs as it), and only once
 * the site has a live release on that server (Deployments' {@see LiveReleases}): before the first deploy
 * there is no `current/` to run in, so a site's programs and schedules start on its first activation.
 *
 * Every program / job env carries the live release's site variables (the ones its `.env` was written
 * with — Node and Deno don't read `.env`) plus FOREST_RELEASE_ID / FOREST_DEPLOYMENT_ID, so a deploy changes
 * the program definitions and proc.apply restarts them with the new release's environment.
 *
 * Ids cross the agent boundary upper-case (FOREST_SITE_ID / FOREST_SERVER_ID), like telemetry.configure.
 *
 * Resource limits (effective: the environment's defaults under the service's own) put programs in slices: a site's
 * web process, Octane and Horizon share the site's slice (with its own PHP-FPM master, see Sites), each worker and
 * daemon has its own, shared by its instances. Slices of PHP-FPM sites are sent from their first ready target on,
 * before any release: the pool's master runs in it.
 */
final class StateCompiler
{
    /** @var array<string, OctaneRoute> draining Octane routes of the server being compiled, by site id */
    private array $draining = [];

    /** @var array<string, array<string, int|string>> proc.apply `slices` of the server being compiled, by name */
    private array $slices = [];

    /** @var array<string, string> worker / daemon id by program name */
    private array $refs = [];

    public function __construct(
        private readonly SiteDirectory $sites,
        private readonly LiveReleases $releases,
        private readonly ScheduleSources $sources,
        private readonly SecretVariables $secrets,
    ) {}

    public function compile(string $serverId): CompiledState
    {
        $live = $this->releases->onServer($serverId);
        $deployed = array_values(array_filter(
            $this->sites->forServer($serverId),
            fn (SiteData $site) => $site->target($serverId)?->status === TargetStatus::Ready && isset($live[$site->id]),
        ));
        // Programs and Processes' own schedules run in a site's release directory; containers and functions have
        // none (functions only get the jobs other modules add, e.g. their schedules).
        $sites = array_values(array_filter($deployed, fn (SiteData $site) => ! $site->runtime->usesDocker()));

        $siteIds = array_map(fn (SiteData $site) => $site->id, $sites);
        $workers = Worker::query()->whereIn('site_id', $siteIds)->orderBy('created_at')->orderBy('id')->get()->groupBy('site_id');
        $daemons = Daemon::query()->whereIn('site_id', $siteIds)->orderBy('created_at')->orderBy('id')->get()->groupBy('site_id');
        $schedules = Schedule::query()->whereIn('site_id', $siteIds)->where('enabled', true)->orderBy('created_at')->orderBy('id')->get()->groupBy('site_id');
        $this->slices = $this->refs = [];

        // PHP-FPM masters of limited sites run in the site's slice from the pool's creation on.
        foreach ($this->sites->forServer($serverId) as $site) {
            if ($site->runtime === SiteRuntime::PhpFpm && $site->target($serverId)?->status === TargetStatus::Ready) {
                $this->siteLimits($site);
            }
        }

        $this->draining = OctaneRoute::query()->where('server_id', $serverId)->whereIn('site_id', $siteIds)
            ->where('status', 'draining')->get()->keyBy('site_id')->all();

        $programs = [];
        $programMeta = [];
        $jobs = [];
        $jobMeta = [];

        foreach ($sites as $site) {
            $isLeader = $site->target($serverId)?->isLeader() ?? false;

            $release = $live[$site->id];
            $secretNames = $this->secrets->names([...($this->sites->environment($site->id)->variables ?? []), ...$release->environment]);

            foreach ($this->sitePrograms($site, $serverId, $release, $workers->get($site->id, new Collection), $daemons->get($site->id, new Collection)) as [$program, $kind, $label]) {
                $program = $this->withMask($program, $secretNames);
                $programs[] = $program;
                // `hash` tells restartForSite() which programs a proc.apply restarts anyway (changed definition).
                $programMeta[$program['name']] = array_filter(['site_id' => $site->id, 'kind' => $kind, 'label' => $label, 'numprocs' => $program['numprocs'] ?? 1, 'hash' => PayloadHash::of($program), 'ref_id' => $this->refs[$program['name']] ?? null], fn ($v) => $v !== null);
            }

            foreach ($this->siteJobs($site, $serverId, $release, $isLeader, $schedules->get($site->id, new Collection)) as [$job, $kind, $label]) {
                $job = $this->withMask($job, $secretNames);
                $jobs[] = $job;
                $jobMeta[$job['name']] = [
                    'site_id' => $site->id,
                    'kind' => $kind,
                    'label' => $label,
                    'schedule' => $job['schedule'],
                    'timezone' => $job['timezone'] ?? 'UTC',
                    'heartbeat' => $job['heartbeat'] ?? true,
                ];
            }
        }

        foreach ($deployed as $site) {
            foreach ($this->sourcedJobs($site, $serverId) as [$job, $kind, $label]) {
                $jobs[] = $job;
                $jobMeta[$job['name']] = [
                    'site_id' => $site->id,
                    'kind' => $kind,
                    'label' => $label,
                    'schedule' => $job['schedule'],
                    'timezone' => $job['timezone'],
                    'heartbeat' => $job['heartbeat'],
                ];
            }
        }

        usort($programs, fn (array $a, array $b) => strcmp($a['name'], $b['name']));
        usort($jobs, fn (array $a, array $b) => strcmp($a['name'], $b['name']));
        ksort($programMeta);
        ksort($jobMeta);

        ksort($this->slices);

        return new CompiledState($programs, $jobs, $programMeta, $jobMeta, array_values($this->slices));
    }

    /**
     * Program definitions of a site: [program, kind, label].
     *
     * @param  Collection<int, Worker>  $workers
     * @param  Collection<int, Daemon>  $daemons
     * @return list<array{0: array<string, mixed>, 1: string, 2: string}>
     */
    private function sitePrograms(SiteData $site, string $serverId, LiveRelease $release, Collection $workers, Collection $daemons): array
    {
        $out = [];
        $php = $site->phpBinary();
        $laravel = $site->framework->isLaravel() && $site->runtime->isPhp();
        $dedicated = $site->usesDedicatedFrankenPhp();
        $dedicatedBinary = $dedicated ? $site->dedicatedFrankenPhpBinary() : null;
        $dedicatedDir = $dedicated ? FrankenPhpRuntime::versionedDir((string) $site->phpVersion) : null;
        $dedicatedIni = $dedicated ? FrankenPhpRuntime::phpIniDir((string) $site->phpVersion) : null;
        $dedicatedReady = $dedicated && $dedicatedBinary !== null && $dedicatedDir !== null && $dedicatedIni !== null;

        // Opt-in PHP (8.6) FrankenPHP sites never run inside the shared PHP 8.5 edge: a dedicated, versioned process
        // serves them on 127.0.0.1:<php_port>, and the edge reverse-proxies to it. Without the versioned binary path
        // the program is dropped (fail closed; never the shared edge).
        if ($dedicatedReady && $site->phpPort !== null) {
            $out[] = [$this->program(
                $site, $serverId, $release, ProgramNames::frankenphp($site->slug),
                [
                    $dedicatedBinary, 'php-server',
                    '--listen=127.0.0.1:'.$site->phpPort,
                    '--root='.$site->documentRoot(),
                    '--no-compress',
                ],
                ['stop_timeout_s' => max(1, (int) config('processes.octane_stop_timeout', 10))],
                [
                    'PHPRC' => $dedicatedIni,
                    'PATH' => $dedicatedDir.':/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
                ],
            ), 'frankenphp', 'FrankenPHP PHP '.$site->phpVersion];
        }

        // JavaScript runtimes serve the site themselves (Caddy proxies to app_port): supervise the
        // package's conventional start script in the current release.
        $npm = NodeRuntime::hostBinary('npm', $site->runtime, $site->nodeVersion) ?? 'npm';
        $start = match ($site->runtime) {
            SiteRuntime::Node => [$npm, 'run', 'start'],
            SiteRuntime::Bun => ['bun', 'run', 'start'],
            SiteRuntime::Deno => ['deno', 'task', 'start'],
            default => null,
        };

        if ($start !== null && $site->appPort !== null) {
            $out[] = [$this->program($site, $serverId, $release, ProgramNames::app($site->slug), $start, [], [
                // The site's NODE_ENV wins; PORT/HOST must match what Caddy proxies to.
                'NODE_ENV' => $release->environment['NODE_ENV'] ?? 'production',
                'PORT' => (string) $site->appPort,
                'HOST' => '127.0.0.1',
                'PATH' => NodeRuntime::hostPath($site->runtime, $site->nodeVersion),
            ]), 'app', 'Web process'];
        }

        if ($laravel && $site->laravel->horizon) {
            $out[] = [$this->program($site, $serverId, $release, ProgramNames::horizon($site->slug), [$php, 'artisan', 'horizon'], [
                'stop_timeout_s' => max(1, (int) config('processes.horizon_stop_timeout', 120)),
            ]), 'horizon', 'Horizon'];
        }

        // Octane runs while enabled, and while draining after it was switched off (until the edge stopped proxying to it).
        $draining = $this->draining[$site->id] ?? null;

        // A bounded stop: the edge holds requests while Octane restarts, and only for so long (processes.octane_stop_timeout).
        $octaneStop = ['stop_timeout_s' => max(1, (int) config('processes.octane_stop_timeout', 10))];

        if ($laravel && OctaneRoutes::wantsOctane($site)) {
            $octaneServer = $site->laravel->octaneServer ?? OctaneServer::Swoole;
            $missingDedicated = $dedicated && $octaneServer === OctaneServer::FrankenPhp && ! $dedicatedReady;
            if (! $missingDedicated) {
                $command = self::octaneCommand($php, $octaneServer, (int) $site->laravel->octanePort);
                if ($dedicated && $octaneServer === OctaneServer::FrankenPhp) {
                    $command = $this->checkedFrankenPhpOctaneCommand($site, $command);
                }
                $out[] = [$this->program($site, $serverId, $release, ProgramNames::octane($site->slug), $command, $octaneStop, $this->octaneEnv($site, $octaneServer)), 'octane', 'Octane'];
            }
        } elseif ($draining !== null) {
            $missingDedicated = $dedicated && $draining->octane_server === OctaneServer::FrankenPhp && ! $dedicatedReady;
            if (! $missingDedicated) {
                $command = self::octaneCommand($php, $draining->octane_server, $draining->port);
                if ($dedicated && $draining->octane_server === OctaneServer::FrankenPhp) {
                    $command = $this->checkedFrankenPhpOctaneCommand($site, $command);
                }
                $out[] = [$this->program($site, $serverId, $release, ProgramNames::octane($site->slug), $command, $octaneStop, $this->octaneEnv($site, $draining->octane_server)), 'octane', 'Octane (stopping)'];
            }
        }

        // The web process, Horizon and Octane share the site's slice.
        $siteLimits = $this->siteLimits($site);
        $out = array_map(fn (array $entry) => [$this->limited($entry[0], ...$siteLimits), $entry[1], $entry[2]], $out);

        foreach ($workers as $worker) {
            if (! $worker->runsOn($serverId)) {
                continue;
            }

            $command = $this->workerCommand($site, $worker);

            if ($command === null) {
                continue;
            }

            $name = ProgramNames::worker($site->slug, $worker->id);
            $this->refs[$name] = $worker->id;
            $out[] = [$this->limited($this->program($site, $serverId, $release, $name, $command, [
                'numprocs' => max(1, min(64, $worker->processes)),
                // queue:work finishes the current job on SIGTERM; give it the job timeout plus a margin.
                'stop_timeout_s' => max(1, $worker->timeout + 15),
            ], $worker->env ?? []), $worker->resourceLimits(), ResourceLimits::sliceName('worker', $worker->id)), 'worker', self::workerLabel($worker)];
        }

        foreach ($daemons as $daemon) {
            if (! $daemon->runsOn($serverId)) {
                continue;
            }

            $name = ProgramNames::daemon($site->slug, $daemon->id);
            $this->refs[$name] = $daemon->id;
            $out[] = [$this->limited($this->program($site, $serverId, $release, $name, ['/bin/bash', '-c', $daemon->command], [
                'numprocs' => max(1, min(64, $daemon->instances)),
                'restart' => $daemon->restart,
                'stop_signal' => $daemon->stop_signal,
                'stop_timeout_s' => max(1, $daemon->stop_timeout),
                'user' => $daemon->user ?: $site->unixUser,
                'cwd' => $daemon->directory ?: $site->currentPath(),
            ], $daemon->env ?? []), $daemon->resourceLimits(), ResourceLimits::sliceName('daemon', $daemon->id)), 'daemon', $daemon->name];
        }

        return $out;
    }

    /**
     * The site's effective limits and its slice name (the slice is declared when it has cgroup limits).
     *
     * @return array{0: ResourceLimits, 1: string}
     */
    private function siteLimits(SiteData $site): array
    {
        $limits = $site->limits;
        $slice = ResourceLimits::sliceName('site', $site->slug);

        if ($limits->hasCgroupLimits()) {
            $this->slices[$slice] = $limits->slice($slice);
        }

        return [$limits, $slice];
    }

    /**
     * A program with its limits: restart policy, give-up count, log caps and OOM preference on the program, and the
     * slice (declared in `slices`) when memory, CPUs or processes are limited.
     *
     * @param  array<string, mixed>  $program
     * @return array<string, mixed>
     */
    private function limited(array $program, ResourceLimits $limits, string $slice): array
    {
        $program = [...$program, ...$limits->program()];

        if ($limits->hasCgroupLimits()) {
            $this->slices[$slice] = $limits->slice($slice);
            $program['slice'] = $slice;
        }

        return $program;
    }

    /**
     * @param  Collection<int, Schedule>  $schedules
     * @return list<array{0: array<string, mixed>, 1: string, 2: string}>
     */
    private function siteJobs(SiteData $site, string $serverId, LiveRelease $release, bool $isLeader, Collection $schedules): array
    {
        $out = [];

        if ($isLeader && $site->framework->isLaravel() && $site->runtime->isPhp() && $site->laravel->scheduler) {
            $out[] = [[
                'name' => ProgramNames::scheduler($site->slug),
                'schedule' => '* * * * *',
                'command' => $site->phpBinary().' artisan schedule:run',
                'user' => $site->unixUser,
                'cwd' => $site->currentPath(),
                'env' => $this->env($site, $serverId, $release),
                'timezone' => 'UTC',
                // Laravel handles overlapping itself (withoutOverlapping); a slow run must not skip the next minute.
                'overlap' => 'allow',
                'timeout_s' => max(1, (int) config('processes.scheduler_timeout', 3600)),
                'heartbeat' => true,
                'site' => $site->slug,
            ], 'scheduler', 'Laravel scheduler'];
        }

        foreach ($schedules as $schedule) {
            if (! $isLeader && ! $schedule->all_servers) {
                continue;
            }

            $out[] = [[
                'name' => ProgramNames::cron($site->slug, $schedule->id),
                'schedule' => $schedule->expression,
                'command' => $schedule->command,
                'user' => $schedule->user ?: $site->unixUser,
                'cwd' => $site->currentPath(),
                'env' => $this->env($site, $serverId, $release),
                'timezone' => $schedule->timezone ?: 'UTC',
                'overlap' => $schedule->overlap,
                'timeout_s' => max(1, $schedule->timeout),
                'heartbeat' => $schedule->heartbeat,
                'site' => $site->slug,
            ], 'custom', $schedule->name];
        }

        return $out;
    }

    /**
     * Jobs other modules add for the site ({@see ScheduleSources}).
     *
     * @return list<array{0: array<string, mixed>, 1: string, 2: string}>
     */
    private function sourcedJobs(SiteData $site, string $serverId): array
    {
        $out = [];

        foreach ($this->sources->jobs($site, $serverId, $site->target($serverId)?->isLeader() ?? false) as $job) {
            $out[] = [[
                'name' => ProgramNames::name($site->slug, "{$job->kind}-{$job->key}"),
                'schedule' => $job->schedule,
                'command' => $job->command,
                'user' => $job->user,
                'cwd' => $job->cwd,
                'timezone' => $job->timezone ?: 'UTC',
                'overlap' => $job->overlap,
                'timeout_s' => max(1, $job->timeoutSeconds),
                'heartbeat' => $job->heartbeat,
                'site' => $site->slug,
            ], $job->kind, $job->label];
        }

        return $out;
    }

    /**
     * @return list<string>|null
     */
    private function workerCommand(SiteData $site, Worker $worker): ?array
    {
        if ($worker->command !== null && $worker->command !== '') {
            return ['/bin/bash', '-c', $worker->command];
        }

        if (! $site->runtime->isPhp()) {
            return null;
        }

        $argv = [$site->phpBinary(), 'artisan', 'queue:work'];

        if ($worker->connection) {
            $argv[] = $worker->connection;
        }

        if ($worker->queues() !== []) {
            $argv[] = '--queue='.implode(',', $worker->queues());
        }

        $argv[] = "--sleep={$worker->sleep}";
        $argv[] = "--tries={$worker->tries}";
        $argv[] = "--timeout={$worker->timeout}";
        $argv[] = "--memory={$worker->memory}";

        if ($worker->backoff !== null) {
            $argv[] = "--backoff={$worker->backoff}";
        }

        if ($worker->max_jobs) {
            $argv[] = "--max-jobs={$worker->max_jobs}";
        }

        if ($worker->max_time) {
            $argv[] = "--max-time={$worker->max_time}";
        }

        return $argv;
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, mixed>  $overrides
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function program(SiteData $site, string $serverId, LiveRelease $release, string $name, array $command, array $overrides = [], array $env = []): array
    {
        return array_filter([
            'name' => $name,
            'command' => $command,
            'user' => $site->unixUser,
            'cwd' => $site->currentPath(),
            'env' => $this->env($site, $serverId, $release, $env),
            'numprocs' => 1,
            'autostart' => true,
            'restart' => 'always',
            'stop_signal' => 'TERM',
            'stop_timeout_s' => 30,
            'site' => $site->slug,
            ...$overrides,
        ], fn ($value) => $value !== null);
    }

    /**
     * Names the secret variables of a program's or job's env: the agent masks their values in its logs and keeps them
     * on the tmpfs only (its state files never hold them).
     *
     * @param  array<string, mixed>  $entry
     * @param  list<string>  $secretNames  the site's
     * @return array<string, mixed>
     */
    private function withMask(array $entry, array $secretNames): array
    {
        $env = (array) ($entry['env'] ?? []);
        $mask = array_values(array_filter(array_unique([...$secretNames, ...$this->secrets->names($env)]), fn (string $name) => array_key_exists($name, $env)));
        sort($mask);

        return $mask === [] ? $entry : [...$entry, 'mask' => $mask];
    }

    /**
     * The release's site variables, then the program's own env, then Forest's ids (which always win).
     *
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function env(SiteData $site, string $serverId, LiveRelease $release, array $extra = []): array
    {
        $variables = array_filter($release->environment, fn ($value, $key) => preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $key) === 1, ARRAY_FILTER_USE_BOTH);

        return [
            ...array_map('strval', $variables),
            ...NodeRuntime::hostProcessEnv($site->runtime, $site->nodeVersion),
            ...array_map('strval', $extra),
            'FOREST_SITE' => $site->slug,
            'FOREST_SITE_ID' => strtoupper($site->id),
            'FOREST_SERVER_ID' => strtoupper($serverId),
            'FOREST_RELEASE_ID' => strtoupper($release->releaseId),
            'FOREST_DEPLOYMENT_ID' => strtoupper($release->deploymentId),
        ];
    }

    /**
     * Octane's FrankenPHP server finds `frankenphp` via PATH. Opt-in PHP (8.6) sites get the versioned executable's
     * directory first (explicit path) plus its own PHPRC, never the shared PHP 8.5 edge binary (/usr/local/bin is
     * deliberately absent from this PATH).
     *
     * @return array<string, string>
     */
    private function octaneEnv(SiteData $site, OctaneServer $server): array
    {
        if (! $site->usesDedicatedFrankenPhp() || $server !== OctaneServer::FrankenPhp) {
            return [];
        }

        return [
            'PATH' => FrankenPhpRuntime::versionedDir((string) $site->phpVersion).':/usr/local/sbin:/usr/sbin:/usr/bin:/sbin:/bin',
            'PHPRC' => (string) FrankenPhpRuntime::phpIniDir((string) $site->phpVersion),
        ];
    }

    /**
     * Fail closed when the versioned FrankenPHP executable is missing: Octane would otherwise offer to download an
     * unverified binary (or resolve a binary from another PATH entry).
     *
     * @param  list<string>  $command
     * @return list<string>
     */
    private function checkedFrankenPhpOctaneCommand(SiteData $site, array $command): array
    {
        $binary = (string) $site->dedicatedFrankenPhpBinary();
        $script = 'test -x '.escapeshellarg($binary).' || { echo "Forest: versioned FrankenPHP binary missing; refusing to start Octane" >&2; exit 1; }; exec '
            .implode(' ', array_map('escapeshellarg', $command));

        return ['/bin/bash', '-c', $script];
    }

    /**
     * `php artisan octane:start` on 127.0.0.1:<port>. FrankenPHP gets its own Caddy admin port (the default :2019
     * belongs to the edge) and RoadRunner its RPC port: both port + LaravelSettings::OCTANE_AUX_PORT_OFFSET, which
     * Sites keeps free when allocating the port.
     *
     * @return list<string>
     */
    public static function octaneCommand(string $php, OctaneServer $server, int $port): array
    {
        $aux = $port + LaravelSettings::OCTANE_AUX_PORT_OFFSET;

        return [
            $php, 'artisan', 'octane:start', "--server={$server->value}", '--host=127.0.0.1', "--port={$port}",
            ...match ($server) {
                OctaneServer::FrankenPhp => ["--admin-port={$aux}"],
                OctaneServer::RoadRunner => ["--rpc-port={$aux}"],
                OctaneServer::Swoole => [],
            },
        ];
    }

    public static function workerLabel(Worker $worker): string
    {
        if ($worker->command) {
            return 'Worker: '.mb_strimwidth($worker->command, 0, 60, '…');
        }

        $queues = $worker->queues() === [] ? 'default' : implode(', ', $worker->queues());

        return 'Queue worker ('.($worker->connection ? "{$worker->connection}: " : '').$queues.')';
    }
}
