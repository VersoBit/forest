<?php

namespace Forest\Projects;

use Forest\Config\Contracts\Reconcilable;
use Forest\Databases\Events\DatabaseCreated;
use Forest\Databases\Events\DatabaseDeleted;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationCreated;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Kernel\Support\SharedProps;
use Forest\Projects\Application\Canvas\ForestNavigation;
use Forest\Projects\Application\Console\BackfillProjectsCommand;
use Forest\Projects\Application\Listeners\CreateDefaultProject;
use Forest\Projects\Application\Listeners\DeleteOrganizationProjects;
use Forest\Projects\Application\Listeners\PlaceCreatedServices;
use Forest\Projects\Contracts\ConfigEnvironments;
use Forest\Projects\Contracts\PreviewEnvironments;
use Forest\Projects\Contracts\ProjectDirectory;
use Forest\Projects\Contracts\VariableReferences;
use Forest\Projects\Domain\Models\Project;
use Forest\Projects\Domain\Policies\ProjectPolicy;
use Forest\Projects\Infrastructure\ActionConfigEnvironments;
use Forest\Projects\Infrastructure\ActionPreviewEnvironments;
use Forest\Projects\Infrastructure\Config\ProjectsReconciler;
use Forest\Projects\Infrastructure\EloquentProjectDirectory;
use Forest\Projects\Infrastructure\ReferenceResolver;
use Forest\Sites\Events\ComposeServiceExtracted;
use Forest\Sites\Events\SiteCreated;
use Forest\Sites\Events\SiteDeleted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class ProjectsServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        ProjectDirectory::class => EloquentProjectDirectory::class,
    ];

    /**
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        // Stateful per resolution run.
        VariableReferences::class => ReferenceResolver::class,
        // Uses the request-scoped audit log.
        PreviewEnvironments::class => ActionPreviewEnvironments::class,
        ConfigEnvironments::class => ActionConfigEnvironments::class,
    ];

    protected function bootModule(): void
    {
        Gate::policy(Project::class, ProjectPolicy::class);
        // forest.yaml's `environments` (Config, docs/plans/CONFIG_AS_CODE.md).
        $this->app->tag([ProjectsReconciler::class], Reconcilable::TAG);

        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register(ProjectPolicy::VIEW, [Role::Admin, Role::Developer, Role::Viewer], 'View projects, environments and their canvas', 'projects');
        $registry->register(ProjectPolicy::MANAGE, [Role::Admin, Role::Developer], 'Create, rename and delete projects and environments; arrange and create services on the canvas', 'projects');

        Event::listen(OrganizationCreated::class, CreateDefaultProject::class);
        Event::listen(OrganizationDeleted::class, DeleteOrganizationProjects::class);
        Event::listen(SiteCreated::class, [PlaceCreatedServices::class, 'siteCreated']);
        Event::listen(SiteDeleted::class, [PlaceCreatedServices::class, 'siteDeleted']);
        Event::listen(DatabaseCreated::class, [PlaceCreatedServices::class, 'databaseCreated']);
        Event::listen(ComposeServiceExtracted::class, [PlaceCreatedServices::class, 'composeServiceExtracted']);
        Event::listen(DatabaseDeleted::class, [PlaceCreatedServices::class, 'databaseDeleted']);

        // app(), not $this->app: under the FrankenPHP worker the latter is the base app, not the request sandbox.
        $this->app->make(SharedProps::class)->register('forest', fn (Request $request) => app(ForestNavigation::class)->for($request));

        if ($this->app->runningInConsole()) {
            $this->commands([BackfillProjectsCommand::class]);
        }
    }
}
