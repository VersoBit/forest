<?php

namespace Forest\Kernel;

use Forest\Kernel\Http\HostSessionGuard;
use Forest\Kernel\Network\EndpointGuard;
use Forest\Kernel\Security\Casts\SealedGuard;
use Forest\Kernel\Security\Console\CheckKeysCommand;
use Forest\Kernel\Security\Console\GenerateKekCommand;
use Forest\Kernel\Security\Console\RotateDataKeyCommand;
use Forest\Kernel\Security\Console\RotateKekCommand;
use Forest\Kernel\Security\KeyEncryptionKeys;
use Forest\Kernel\Security\KeyRing;
use Forest\Kernel\Security\SealedColumns;
use Forest\Kernel\Security\Sealer;
use Forest\Kernel\Support\ModuleServiceProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;

/**
 * Shared infrastructure every module may use: the key hierarchy (KEK, data keys, Sealer and the
 * Sealed / SealedArray casts). Registered before the modules.
 */
class KernelServiceProvider extends ModuleServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        KeyEncryptionKeys::class => KeyEncryptionKeys::class,
        KeyRing::class => KeyRing::class,
        Sealer::class => Sealer::class,
        SealedColumns::class => SealedColumns::class,
        EndpointGuard::class => EndpointGuard::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/kernel.php', 'kernel');
    }

    protected function bootModule(): void
    {
        // The session guard with a `__Host-` remember-me cookie (config/auth.php guards.web.driver).
        Auth::extend('forest-session', function ($app, string $name, array $config) {
            $guard = new HostSessionGuard(
                $name,
                Auth::createUserProvider($config['provider'] ?? null),
                $app['session.store'],
                rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
                timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
                hashKey: $app['config']->get('app.key'),
            );
            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            if (isset($config['remember'])) {
                $guard->setRememberDuration($config['remember']);
            }

            return $guard;
        });

        // A sealed value bound to another row (replicate(), a changed key) is refused before it is written.
        Event::listen('eloquent.saving: *', fn (string $event, array $payload) => SealedGuard::check($payload[0]));

        if ($this->app->runningInConsole()) {
            $this->commands([CheckKeysCommand::class, GenerateKekCommand::class, RotateKekCommand::class, RotateDataKeyCommand::class]);
        }
    }
}
