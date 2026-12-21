<?php

namespace App\Providers;

use Forest\Kernel\Support\SharedProps;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Tighten\Ziggy\Ziggy;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Registered before the module providers, which add their shared Inertia props to it.
        $this->app->singleton(SharedProps::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // SSR-only Ziggy metadata; resources/js/ssr.jsx strips it before rendering and serializing the page.
        Inertia::configureSsrRequestUsing(fn (PendingRequest $request): PendingRequest => $request->withOptions([
            'json' => ['ssr' => ['ziggy' => (new Ziggy)->jsonSerialize()]],
        ]));
    }
}
