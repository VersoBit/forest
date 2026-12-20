<?php

namespace Forest\Previews;

use Forest\Config\Contracts\Reconcilable;
use Forest\Databases\Events\DatabaseCreated;
use Forest\Databases\Events\RestoreFinished;
use Forest\Deployments\Events\DeploymentFailed;
use Forest\Deployments\Events\DeploymentSucceeded;
use Forest\Fleet\Events\CommandFailed;
use Forest\Fleet\Events\CommandFinished;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Previews\Application\Jobs\CleanupIdlePreviews;
use Forest\Previews\Application\Listeners\HandlePreviewEvents;
use Forest\Previews\Domain\Models\Preview;
use Forest\Previews\Domain\Models\PreviewSettings;
use Forest\Previews\Domain\Policies\PreviewPolicy;
use Forest\Previews\Infrastructure\Config\PreviewsReconciler;
use Forest\SourceControl\Events\PullRequestClosed;
use Forest\SourceControl\Events\PullRequestCommented;
use Forest\SourceControl\Events\PullRequestOpened;
use Forest\SourceControl\Events\PullRequestUpdated;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class PreviewsServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/previews.php', 'previews');
    }

    protected function bootModule(): void
    {
        Gate::policy(Preview::class, PreviewPolicy::class);
        Gate::policy(PreviewSettings::class, PreviewPolicy::class);

        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register(PreviewPolicy::VIEW, [Role::Admin, Role::Developer, Role::Viewer], 'View pull request previews, their URLs and access credentials', 'previews');
        $registry->register(PreviewPolicy::MANAGE, [Role::Admin, Role::Developer], 'Configure previews, approve previews of forks, redeploy and delete previews', 'previews');

        // forest.yaml's `previews` (Config, docs/plans/CONFIG_AS_CODE.md).
        $this->app->tag([PreviewsReconciler::class], Reconcilable::TAG);

        Event::listen(PullRequestOpened::class, [HandlePreviewEvents::class, 'opened']);
        Event::listen(PullRequestUpdated::class, [HandlePreviewEvents::class, 'updated']);
        Event::listen(PullRequestClosed::class, [HandlePreviewEvents::class, 'closed']);
        Event::listen(PullRequestCommented::class, [HandlePreviewEvents::class, 'commented']);
        Event::listen(DatabaseCreated::class, [HandlePreviewEvents::class, 'databaseCreated']);
        Event::listen(RestoreFinished::class, [HandlePreviewEvents::class, 'restoreFinished']);
        Event::listen(CommandFinished::class, [HandlePreviewEvents::class, 'commandFinished']);
        Event::listen(CommandFailed::class, [HandlePreviewEvents::class, 'commandFailed']);
        Event::listen(DeploymentSucceeded::class, [HandlePreviewEvents::class, 'deploymentSucceeded']);
        Event::listen(DeploymentFailed::class, [HandlePreviewEvents::class, 'deploymentFailed']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new CleanupIdlePreviews)->hourly()->name('previews:cleanup')->withoutOverlapping();
        });
    }
}
