/**
 * fetch() helpers for JSON endpoints the canvas panel talks to (session auth + CSRF).
 *
 * Mutation endpoints that answer an Inertia-style `back()` redirect are treated as success without following the
 * redirect (the panel re-fetches its own JSON instead of reloading the page).
 */
export class HttpError extends Error {
    constructor(
        message: string,
        public status: number,
        /** Laravel validation errors (422), first message per field. */
        public errors: Record<string, string> = {},
    ) {
        super(message);
    }
}

function cookieHeader(): string {
    if (typeof document === 'undefined') {
        return '';
    }

    try {
        return document.cookie;
    } catch {
        return '';
    }
}

function xsrfCookieNameFor(cookies: string): string {
    return /(?:^|;\s*)XSRF-TOKEN=/.test(cookies) && !/(?:^|;\s*)__Host-XSRF-TOKEN=/.test(cookies) ? 'XSRF-TOKEN' : '__Host-XSRF-TOKEN';
}

/**
 * The CSRF cookie: host-only `__Host-XSRF-TOKEN` (preview environments share the panel's registrable domain), or
 * `XSRF-TOKEN` on a plain-HTTP dev install (the prefix needs Secure).
 */
export function xsrfCookieName(): string {
    return xsrfCookieNameFor(cookieHeader());
}

export function inertiaHttpOptions(): { xsrfCookieName: string; xsrfHeaderName: string } {
    return { xsrfCookieName: xsrfCookieName(), xsrfHeaderName: 'X-XSRF-TOKEN' };
}

export function xsrfToken(): string {
    const cookies = cookieHeader();

    if (!cookies) {
        return '';
    }

    const name = xsrfCookieNameFor(cookies);
    const raw = cookies
        .split(/;\s*/)
        .find((part) => part.startsWith(`${name}=`))
        ?.slice(name.length + 1);

    if (!raw) {
        return '';
    }

    try {
        return decodeURIComponent(raw);
    } catch {
        return '';
    }
}

export type HttpMethod = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

/**
 * CSRF headers for same-origin JSON requests: prefer the live XSRF cookie (rotated by Inertia sessions without a
 * full page load) and fall back to the initial `<meta name="csrf-token">` only when no cookie is available.
 */
export function csrfHeaders(): Record<string, string> {
    const xsrf = xsrfToken();

    if (xsrf) {
        return { 'X-XSRF-TOKEN': xsrf };
    }

    const token = typeof document === 'undefined' ? undefined : document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;

    return token ? { 'X-CSRF-TOKEN': token } : {};
}

export interface HttpRequestInit {
    method?: HttpMethod;
    body?: unknown;
    signal?: AbortSignal;
    redirect?: RequestRedirect;
}

/** Same-origin JSON fetch (session auth + CSRF headers); returns the raw Response for callers that inspect it. */
export function httpFetch(url: string, init: HttpRequestInit = {}): Promise<Response> {
    const { method = 'GET', body, signal, redirect } = init;

    return fetch(url, {
        method,
        credentials: 'same-origin',
        redirect,
        signal,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
            ...csrfHeaders(),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
}

export async function requestJson<T = unknown>(
    url: string,
    method: HttpMethod = 'GET',
    body?: unknown,
    init: { signal?: AbortSignal } = {},
): Promise<T> {
    const response = await httpFetch(url, { method, body, signal: init.signal, redirect: 'manual' });

    // `return back()` style endpoints: the action succeeded.
    if (response.type === 'opaqueredirect' || response.status === 204) {
        return null as T;
    }

    const payload = (await response.json().catch(() => ({}))) as T & { message?: string; errors?: Record<string, string[]> };

    if (!response.ok) {
        const errors = Object.fromEntries(Object.entries(payload.errors ?? {}).map(([key, messages]) => [key, messages[0] ?? '']));
        const first = Object.values(errors)[0];

        throw new HttpError(first || payload.message || `Request failed (HTTP ${response.status})`, response.status, errors);
    }

    return payload;
}

export function errorMessage(error: unknown, fallback = 'Something went wrong'): string {
    return error instanceof Error && error.message ? error.message : fallback;
}
