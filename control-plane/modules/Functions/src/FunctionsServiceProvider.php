<?php

namespace Forest\Functions;

use Forest\Config\Contracts\Reconcilable;
use Forest\Deployments\Contracts\FunctionSources;
use Forest\Functions\Application\Listeners\ForgetDeletedFunction;
use Forest\Functions\Infrastructure\Config\FunctionSchedulesReconciler;
use Forest\Functions\Infrastructure\Config\FunctionsReconciler;
use Forest\Functions\Infrastructure\FunctionsCapacity;
use Forest\Functions\Infrastructure\FunctionScheduleSources;
use Forest\Functions\Infrastructure\StoredFunctionSources;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Limits\Contracts\CapacitySources;
use Forest\Processes\Contracts\ScheduleSources;
use Forest\Sites\Events\SiteDeleted;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

/**
 * Cloud Functions (docs/plans/FUNCTIONS.md): code written in Forest, versioned, deployed by Deployments to the servers'
 * function gateway, which starts instances on demand and scales them to zero.
 */
class FunctionsServiceProvider extends ModuleServiceProvider
{
    public const VIEW = 'functions.view';

    public const CREATE = 'functions.create';

    public const EDIT = 'functions.edit';

    public const DEPLOY = 'functions.deploy';

    /**
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        FunctionSources::class => StoredFunctionSources::class,
        ScheduleSources::class => FunctionScheduleSources::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/functions.php', 'functions');
    }

    protected function bootModule(): void
    {
        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register(self::VIEW, [Role::Admin, Role::Developer, Role::Viewer], 'View functions, their code and versions', 'functions');
        $registry->register(self::CREATE, [Role::Admin, Role::Developer], 'Create functions', 'functions');
        $registry->register(self::EDIT, [Role::Admin, Role::Developer], 'Edit function code (drafts)', 'functions');
        $registry->register(self::DEPLOY, [Role::Admin, Role::Developer], 'Deploy function versions, roll back and change scaling', 'functions');

        Event::listen(SiteDeleted::class, ForgetDeletedFunction::class);
        // forest.yaml's function units (Config, docs/plans/CONFIG_AS_CODE.md): settings and code (phase A), schedules (B).
        $this->app->tag([FunctionsReconciler::class, FunctionSchedulesReconciler::class], Reconcilable::TAG);
        $this->app->make(CapacitySources::class)->register(FunctionsCapacity::class);

        // Code is stored exactly as written: no trimmed lines or emptied files.
        $code = fn (Request $request) => $request->is('sites/*/function/draft', 'sites/*/function/deploy', 'api/v1/functions/*/deploy');
        TrimStrings::skipWhen($code);
        ConvertEmptyStringsToNull::skipWhen($code);
    }
}
