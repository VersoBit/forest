<?php

namespace Forest\Providers;

use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Providers\Contracts\ProviderGateway;
use Forest\Providers\Domain\Models\ProviderCredential;
use Forest\Providers\Domain\Policies\ProviderCredentialPolicy;
use Forest\Providers\Infrastructure\AdapterFactory;
use Forest\Providers\Infrastructure\EloquentProviderGateway;
use Illuminate\Support\Facades\Gate;

class ProvidersServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        ProviderGateway::class => EloquentProviderGateway::class,
        AdapterFactory::class => AdapterFactory::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/providers.php', 'providers');
    }

    protected function bootModule(): void
    {
        Gate::policy(ProviderCredential::class, ProviderCredentialPolicy::class);

        $permissions = $this->app->make(PermissionRegistry::class);
        $permissions->register('providers.view', [Role::Admin, Role::Developer, Role::Viewer], 'View cloud provider credentials and catalogs', 'providers');
        $permissions->register('providers.manage', [Role::Admin], 'Add, rotate and remove cloud provider credentials', 'providers');
    }
}
