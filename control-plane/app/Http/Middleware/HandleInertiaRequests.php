<?php

namespace App\Http\Middleware;

use Closure;
use Forest\Kernel\Support\SharedProps;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\View;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Pages rendered from the root view get a Content-Security-Policy whose nonce the view's scripts (@vite, @routes,
     * the theme script) carry. Other responses (Horizon, files, JSON) keep the edge's baseline policy.
     */
    public function handle(Request $request, Closure $next)
    {
        $nonce = Vite::useCspNonce();
        $response = parent::handle($request, $next);

        if ($response instanceof Response && $response->getOriginalContent() instanceof View
            && $response->getOriginalContent()->name() === $this->rootView && ! Vite::isRunningHot()) {
            $response->headers->set('Content-Security-Policy', self::contentSecurityPolicy($nonce));
        }

        return $response;
    }

    public static function contentSecurityPolicy(string $nonce): string
    {
        // The configured icon library: the icon picker fetches its index (connect-src) and icons are images.
        // Both allowances stay out of the policy while FOREST_ICONS_URL is empty or invalid.
        $iconsOrigin = self::iconServer()['origin'];
        $imgSrc = $iconsOrigin !== '' ? "img-src 'self' data: blob: {$iconsOrigin}" : "img-src 'self' data: blob:";
        $iconsConnect = $iconsOrigin !== '' ? " {$iconsOrigin}" : '';

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            // React style props, Radix, Monaco, xterm and the Inertia progress bar set inline styles.
            "style-src 'self' 'unsafe-inline'",
            $imgSrc,
            "font-src 'self' data:",
            // wss: Reverb (same host behind the edge; listed for browsers whose 'self' does not cover wss).
            trim("connect-src 'self' wss:{$iconsConnect}"),
            // Monaco's editor and TypeScript workers.
            "worker-src 'self' blob:",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            // The GitHub App manifest flow submits a real form to GitHub (or a GitHub Enterprise host).
            "form-action 'self' https:",
        ]);
    }

    /**
     * @return array{url: string, origin: string}
     */
    private static function iconServer(): array
    {
        $raw = trim((string) config('kernel.icons_url'));
        $none = ['url' => '', 'origin' => ''];

        if ($raw === '') {
            return $none;
        }

        $parts = parse_url($raw);
        if (! is_array($parts) || preg_match('~^[a-z][a-z0-9+.-]*://([^/?#]*)~i', $raw, $authority) !== 1 || str_ends_with($authority[1], ':')) {
            return $none;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass']) || ! self::validHost($host)) {
            return $none;
        }

        $port = $parts['port'] ?? null;
        if ($port !== null && (! is_int($port) || $port < 1 || $port > 65535)) {
            return $none;
        }

        $origin = $scheme.'://'.$host.($port !== null ? ':'.$port : '');

        // The client appends /search.json and /i/... to this base. Never send query parameters or fragments.
        return ['url' => $origin.rtrim($parts['path'] ?? '', '/'), 'origin' => $origin];
    }

    private static function validHost(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');
        $icons = self::iconServer();

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            // Cool Icons-compatible icon server base URL (canvas icon picker, picked icons); null when off or invalid.
            'icons_url' => $icons['url'] ?: null,
            'auth' => [
                'user' => $request->user(),
            ],
            // One-shot session flashes (`back()->with('success', ...)`), rendered as toasts by the app layout.
            'flash' => fn () => self::flash($request),
            // Props registered by modules (e.g. Projects' `forest` navigation model).
            ...app(SharedProps::class)->for($request),
        ]);
    }

    /**
     * @return array{success?: string, error?: string, warning?: string, status?: string}
     */
    public static function flash(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }

        $flash = [];

        foreach (['success', 'error', 'warning', 'status'] as $key) {
            $value = $request->session()->get($key);

            if (is_string($value) && $value !== '') {
                $flash[$key] = $value;
            }
        }

        return $flash;
    }
}
