<?php

namespace Forest\ControlPlane;

use Forest\ControlPlane\Application\Jobs\CheckForRelease;
use Forest\ControlPlane\Application\Operators;
use Forest\ControlPlane\Application\ReleaseCheck;
use Forest\ControlPlane\Contracts\HostChannel;
use Forest\ControlPlane\Infrastructure\FileHostChannel;
use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Kernel\Support\SharedProps;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;

/**
 * Instance-operator features of the control plane itself: the release check and "Update Forest", and the host channel
 * (request.json → forest-ctl on the host) that also enrolls the control plane's own machine as a server. Shown only to
 * the operator organization's owners and admins.
 */
class ControlPlaneServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/controlplane.php', 'controlplane');
        // Config read at resolve time: tests point it at a temporary directory. The panel URL is FOREST_URL, as Fleet
        // builds install URLs (fleet.panel_url, else app.url).
        $this->app->bind(HostChannel::class, fn () => new FileHostChannel(
            (string) config('controlplane.host_channel_dir'),
            (int) config('controlplane.stale_after_minutes', 15),
            (string) (config('fleet.panel_url') ?: config('app.url')),
        ));
    }

    protected function bootModule(): void
    {
        $this->app->make(PermissionRegistry::class)->register(Operators::PERMISSION, [Role::Admin], 'Update Forest and add the control plane\'s own machine as a server (operator organization only)', 'controlplane');

        // The top-bar "Update available" item: null for everyone who doesn't operate the install.
        $this->app->make(SharedProps::class)->register('forestUpdate', function (Request $request) {
            if (! $this->app->make(Operators::class)->canManage($request->user(), $this->app->make(CurrentOrganization::class)->id())) {
                return null;
            }

            $releases = $this->app->make(ReleaseCheck::class);

            return [
                'current' => $releases->currentVersion(),
                'latest' => $releases->latest()['tag'] ?? null,
                'update_available' => $releases->updateAvailable(),
                'settings_url' => '/settings/forest-updates',
            ];
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new CheckForRelease)->everySixHours()->name('controlplane:release-check')->withoutOverlapping();
        });
    }
}
