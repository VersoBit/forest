<?php

namespace Forest\Identity;

use Forest\Identity\Application\Console\CreateAdminCommand;
use Forest\Identity\Application\Console\SyncPermissionsCommand;
use Forest\Identity\Application\Listeners\SyncPermissionsAfterMigrations;
use Forest\Identity\Application\Registration;
use Forest\Identity\Contracts\AuditLog;
use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Identity\Contracts\OrganizationDirectory;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Reauthentication;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Domain\Models\Organization;
use Forest\Identity\Domain\Models\PersonalAccessToken;
use Forest\Identity\Domain\Models\User;
use Forest\Identity\Domain\Policies\OrganizationPolicy;
use Forest\Identity\Http\Middleware\EnsureCurrentOrganization;
use Forest\Identity\Http\Middleware\EnsureOrganizationPermission;
use Forest\Identity\Http\Middleware\EnsureReauthenticated;
use Forest\Identity\Infrastructure\CastSealedTwoFactorEncrypter;
use Forest\Identity\Infrastructure\DatabaseAuditLog;
use Forest\Identity\Infrastructure\EloquentOrganizationDirectory;
use Forest\Identity\Infrastructure\InMemoryPermissionRegistry;
use Forest\Identity\Infrastructure\ResolvedCurrentOrganization;
use Forest\Identity\Infrastructure\SessionReauthentication;
use Forest\Identity\Infrastructure\SpatieOrganizationAccess;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Kernel\Support\SharedProps;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;

class IdentityServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        PermissionRegistry::class => InMemoryPermissionRegistry::class,
        OrganizationDirectory::class => EloquentOrganizationDirectory::class,
    ];

    public function register(): void
    {
        // Identity owns the auth routes; Fortify is used for its 2FA actions only.
        Fortify::ignoreRoutes();
        // Two-factor secrets and recovery codes are sealed by User's casts (bound to the row), not APP_KEY.
        Fortify::encryptUsing(new CastSealedTwoFactorEncrypter);

        $this->mergeConfigFrom($this->modulePath().'/config/identity.php', 'identity');

        // Request-scoped: reset between requests (Octane) and jobs.
        $this->app->scoped(ResolvedCurrentOrganization::class);
        $this->app->scoped(CurrentOrganization::class, ResolvedCurrentOrganization::class);
        $this->app->scoped(SpatieOrganizationAccess::class);
        $this->app->scoped(OrganizationAccess::class, SpatieOrganizationAccess::class);
        $this->app->scoped(AuditLog::class, DatabaseAuditLog::class);
        $this->app->scoped(Reauthentication::class, SessionReauthentication::class);
    }

    protected function bootModule(): void
    {
        Relation::morphMap(['user' => User::class]);
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        Gate::policy(Organization::class, OrganizationPolicy::class);

        /** @var Router $router */
        $router = $this->app->make('router');
        $router->aliasMiddleware('org', EnsureCurrentOrganization::class);
        $router->aliasMiddleware('org.can', EnsureOrganizationPermission::class);
        $router->aliasMiddleware('reauthenticated', EnsureReauthenticated::class);

        $this->registerPermissions($this->app->make(PermissionRegistry::class));

        Event::listen(MigrationsEnded::class, SyncPermissionsAfterMigrations::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SyncPermissionsCommand::class, CreateAdminCommand::class]);
        }

        $this->shareInertiaProps();
    }

    private function registerPermissions(PermissionRegistry $registry): void
    {
        $registry->register('organization.update', [Role::Admin], 'Rename the organization', 'organization');
        $registry->register('organization.delete', [], 'Delete the organization', 'organization');
        $registry->register('members.view', [Role::Admin, Role::Developer, Role::Viewer], 'View members and teams', 'members');
        $registry->register('members.manage', [Role::Admin], 'Invite, remove and change roles of members', 'members');
        $registry->register('teams.manage', [Role::Admin], 'Create teams and manage their members', 'members');
        $registry->register('audit.view', [Role::Admin], 'View the audit log', 'audit');
    }

    /**
     * Shared props for every Inertia page: current organization, switcher list and permissions.
     *
     * Registered on the boot-time {@see SharedProps} registry rather than with `Inertia::share()`: under the
     * FrankenPHP worker (Octane) Inertia's shared props are flushed before every request. Everything is
     * resolved from the current container (`app()`), never from `$this->app`, which under the worker is the
     * long-lived base application instead of the per-request sandbox.
     */
    private function shareInertiaProps(): void
    {
        $this->app->make(SharedProps::class)->register('organization', function (Request $request) {
            $user = $request->user();

            if (! $user instanceof User) {
                return null;
            }

            $current = app(ResolvedCurrentOrganization::class)->model();
            $access = app(SpatieOrganizationAccess::class);

            return [
                'current' => $current ? [
                    ...$current->toData()->toArray(),
                    'role' => $access->roleOf($user->id, $current->id)?->value,
                    'permissions' => $access->permissionsOf($user, $current->id),
                ] : null,
                'all' => $user->organizations()->orderBy('name')->get(['identity_organizations.id', 'name', 'slug', 'personal'])
                    ->map(fn (Organization $organization) => [
                        'id' => $organization->id,
                        'name' => $organization->name,
                        'slug' => $organization->slug,
                        'personal' => $organization->personal,
                    ])->values(),
            ];
        }, authenticated: false);

        // Guests only: whether the login and welcome pages offer "Sign up" (open, invite or closed).
        $this->app->make(SharedProps::class)->register('registration', function (Request $request) {
            return $request->user() ? null : app(Registration::class)->mode();
        }, authenticated: false);
    }
}
