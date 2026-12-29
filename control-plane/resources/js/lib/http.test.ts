// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { jsonRequest } from '../../../modules/Alerting/resources/js/components/alerting-ui';
import { postJson as databasePostJson } from '../../../modules/Databases/resources/js/components/database-ui';
import { requestJson as serverRequestJson } from '../../../modules/Servers/resources/js/components/server-ui';
import { getJson as telemetryGetJson } from '../../../modules/Telemetry/resources/js/lib';
import { postJson as terminalPostJson } from '../../../modules/Terminal/resources/js/lib';
import { csrfHeaders, HttpError, httpFetch, requestJson } from './http';

let cookie = '';

function setCookie(value: string): void {
    cookie = value;
}

function setMeta(content: string | null): void {
    let element = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');

    if (content === null) {
        element?.remove();

        return;
    }

    if (!element) {
        element = document.createElement('meta');
        element.name = 'csrf-token';
        document.head.appendChild(element);
    }

    element.content = content;
}

function response(body: unknown, status = 200): Response {
    return {
        ok: status >= 200 && status < 300,
        status,
        type: 'basic',
        json: async () => body,
    } as Response;
}

function nonJsonResponse(status: number): Response {
    return {
        ok: status >= 200 && status < 300,
        status,
        type: 'basic',
        json: async () => {
            throw new SyntaxError('not json');
        },
    } as unknown as Response;
}

function stubFetch(...responses: Response[]) {
    let index = 0;
    const mock = vi.fn(async (url: RequestInfo | URL, init?: RequestInit) => {
        void url;
        void init;
        const next = responses[Math.min(index, responses.length - 1)];
        index += 1;

        return next;
    });
    vi.stubGlobal('fetch', mock);

    return mock;
}

function requestCall(mock: ReturnType<typeof stubFetch>, call = 0): { url: string; init: RequestInit; headers: Record<string, string> } {
    const [url, init] = mock.mock.calls[call] as [string, RequestInit];

    return { url: String(url), init, headers: (init.headers ?? {}) as Record<string, string> };
}

async function capture(promise: Promise<unknown>): Promise<unknown> {
    try {
        await promise;
    } catch (error) {
        return error;
    }

    throw new Error('Expected promise to reject');
}

beforeEach(() => {
    cookie = '';
    document.head.innerHTML = '';
    vi.spyOn(document, 'cookie', 'get').mockImplementation(() => cookie);
});

afterEach(() => {
    document.head.innerHTML = '';
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('CSRF headers', () => {
    it('prefers the live __Host-XSRF-TOKEN cookie over a stale meta token', () => {
        setMeta('stale-meta');
        setCookie('__Host-XSRF-TOKEN=' + encodeURIComponent('fresh-host'));

        expect(csrfHeaders()).toEqual({ 'X-XSRF-TOKEN': 'fresh-host' });
    });

    it('prefers the plain XSRF-TOKEN cookie over a stale meta token when the host cookie is absent', () => {
        setMeta('stale-meta');
        setCookie('XSRF-TOKEN=' + encodeURIComponent('fresh plain'));

        expect(csrfHeaders()).toEqual({ 'X-XSRF-TOKEN': 'fresh plain' });
    });

    it('prefers __Host-XSRF-TOKEN when both CSRF cookies exist', () => {
        setCookie('XSRF-TOKEN=' + encodeURIComponent('plain') + '; __Host-XSRF-TOKEN=' + encodeURIComponent('host'));

        expect(csrfHeaders()).toEqual({ 'X-XSRF-TOKEN': 'host' });
    });

    it('falls back to the meta csrf-token only when no usable cookie is present', () => {
        setMeta('meta-token');

        expect(csrfHeaders()).toEqual({ 'X-CSRF-TOKEN': 'meta-token' });

        setCookie('__Host-XSRF-TOKEN=%E0%A4%A');

        expect(csrfHeaders()).toEqual({ 'X-CSRF-TOKEN': 'meta-token' });

        setMeta(null);

        expect(csrfHeaders()).toEqual({});
    });
});

describe('HTTP helpers', () => {
    it('sends the live cookie header and never a stale meta header', async () => {
        setMeta('stale-meta');
        setCookie('__Host-XSRF-TOKEN=' + encodeURIComponent('live-token'));
        const mock = stubFetch(response({ data: { ok: true } }));

        await expect(requestJson<{ data: { ok: boolean } }>('/things', 'POST', { name: 'x' })).resolves.toEqual({ data: { ok: true } });

        const { url, init, headers } = requestCall(mock);
        expect(url).toBe('/things');
        expect(init.method).toBe('POST');
        expect(init.credentials).toBe('same-origin');
        expect(init.redirect).toBe('manual');
        expect(headers['X-XSRF-TOKEN']).toBe('live-token');
        expect(headers['X-CSRF-TOKEN']).toBeUndefined();
        expect(headers.Accept).toBe('application/json');
        expect(headers['X-Requested-With']).toBe('XMLHttpRequest');
        expect(headers['Content-Type']).toBe('application/json');
        expect(init.body).toBe(JSON.stringify({ name: 'x' }));
    });

    it('falls back to the meta csrf-token on requests when the cookie is absent', async () => {
        setMeta('meta-token');
        const mock = stubFetch(response({}));

        await requestJson('/things');

        const { headers } = requestCall(mock);
        expect(headers['X-CSRF-TOKEN']).toBe('meta-token');
        expect(headers['X-XSRF-TOKEN']).toBeUndefined();
    });

    it('returns the raw response from httpFetch without following redirects by default', async () => {
        const raw = response({ ok: false }, 302);
        const mock = stubFetch(raw);

        await expect(httpFetch('/redirect')).resolves.toBe(raw);

        expect(requestCall(mock).init.redirect).toBeUndefined();
    });

    it('treats 204 responses and opaque redirects as successful empty results', async () => {
        stubFetch(response(null, 204));
        await expect(requestJson('/things', 'DELETE')).resolves.toBeNull();

        stubFetch({ ok: false, status: 0, type: 'opaqueredirect', json: async () => ({}) } as Response);
        await expect(requestJson('/things', 'POST')).resolves.toBeNull();
    });

    it('constructs HttpError with message, status and validation errors', () => {
        const error = new HttpError('Invalid input', 422, { name: 'Required' });

        expect(error).toBeInstanceOf(Error);
        expect(error.message).toBe('Invalid input');
        expect(error.status).toBe(422);
        expect(error.errors).toEqual({ name: 'Required' });
        expect(new HttpError('Nope', 403).errors).toEqual({});
    });

    it('throws HttpError with the first validation error and per-field messages', async () => {
        stubFetch(response({ message: 'The given data was invalid.', errors: { email: ['Email is required.'], name: ['Too short', 'Other'] } }, 422));

        const failure = await capture(requestJson('/things', 'POST', {}));

        expect(failure).toBeInstanceOf(HttpError);
        expect(failure).toMatchObject({
            status: 422,
            message: 'Email is required.',
            errors: { email: 'Email is required.', name: 'Too short' },
        });
    });

    it('falls back to the payload message or HTTP status for non-validation errors', async () => {
        stubFetch(response({ message: 'Forbidden resource' }, 403));
        expect(await capture(requestJson('/things'))).toMatchObject({ status: 403, message: 'Forbidden resource' });

        stubFetch(nonJsonResponse(502));
        expect(await capture(requestJson('/things'))).toMatchObject({ status: 502, message: 'Request failed (HTTP 502)' });
    });
});

describe('module helpers', () => {
    it('Alerting jsonRequest sends the live CSRF cookie and returns status/body', async () => {
        setMeta('stale-meta');
        setCookie('__Host-XSRF-TOKEN=' + encodeURIComponent('alert-token'));
        const mock = stubFetch(response({ count: 3, latest: [] }));

        await expect(jsonRequest<{ count: number; latest: string[] }>('GET', '/notifications/unread')).resolves.toEqual({
            ok: true,
            status: 200,
            body: { count: 3, latest: [] },
        });

        const { url, init, headers } = requestCall(mock);
        expect(url).toBe('/notifications/unread');
        expect(init.method).toBe('GET');
        expect(headers['X-XSRF-TOKEN']).toBe('alert-token');
        expect(headers['X-CSRF-TOKEN']).toBeUndefined();
        expect(headers['Content-Type']).toBeUndefined();
    });

    it('Alerting jsonRequest preserves failure status and null body and falls back to meta', async () => {
        setMeta('meta-token');
        const mock = stubFetch(nonJsonResponse(500));

        await expect(jsonRequest('POST', '/notifications/read-all')).resolves.toEqual({ ok: false, status: 500, body: null });

        const { headers } = requestCall(mock);
        expect(headers['X-CSRF-TOKEN']).toBe('meta-token');
        expect(headers['X-XSRF-TOKEN']).toBeUndefined();
    });

    it('Databases postJson sends the live CSRF cookie and parses JSON', async () => {
        setMeta('stale-meta');
        setCookie('__Host-XSRF-TOKEN=' + encodeURIComponent('db-token'));
        const mock = stubFetch(response({ password: 'secret' }));

        await expect(databasePostJson<{ password: string }>('/databases/users/u1/reveal')).resolves.toEqual({ password: 'secret' });

        const { url, init, headers } = requestCall(mock);
        expect(url).toBe('/databases/users/u1/reveal');
        expect(init.method).toBe('POST');
        expect(headers['X-XSRF-TOKEN']).toBe('db-token');
        expect(headers['X-CSRF-TOKEN']).toBeUndefined();
    });

    it('Databases postJson maps 403 to the friendly permission message', async () => {
        stubFetch(response({ message: 'Forbidden' }, 403));

        await expect(databasePostJson('/databases/users/u1/reveal')).rejects.toThrow('You are not allowed to do this.');
    });

    it('Databases postJson reports other failures as HTTP status', async () => {
        stubFetch(response({ message: 'Server error' }, 500));

        await expect(databasePostJson('/databases/users/u1/reveal')).rejects.toThrow('HTTP 500');
    });

    it('Servers requestJson passes method/signal and the live CSRF cookie', async () => {
        setMeta('stale-meta');
        setCookie('XSRF-TOKEN=' + encodeURIComponent('server-token'));
        const controller = new AbortController();
        const mock = stubFetch(response({ data: [] }));

        await expect(serverRequestJson<{ data: unknown[] }>('/servers/s1/metrics', { method: 'POST', signal: controller.signal })).resolves.toEqual({
            data: [],
        });

        const { url, init, headers } = requestCall(mock);
        expect(url).toBe('/servers/s1/metrics');
        expect(init.method).toBe('POST');
        expect(init.signal).toBe(controller.signal);
        expect(headers['X-XSRF-TOKEN']).toBe('server-token');
        expect(headers['X-CSRF-TOKEN']).toBeUndefined();
    });

    it('Servers requestJson surfaces the server message and status', async () => {
        setMeta('meta-token');
        const mock = stubFetch(response({ message: 'Agent offline' }, 503));

        const failure = await capture(serverRequestJson('/servers/s1/metrics'));

        expect(failure).toBeInstanceOf(HttpError);
        expect(failure).toMatchObject({ status: 503, message: 'Agent offline' });

        const { headers } = requestCall(mock);
        expect(headers['X-CSRF-TOKEN']).toBe('meta-token');
        expect(headers['X-XSRF-TOKEN']).toBeUndefined();
    });

    it('Terminal postJson returns the raw Response with a JSON body and the live CSRF cookie', async () => {
        setMeta('stale-meta');
        setCookie('__Host-XSRF-TOKEN=' + encodeURIComponent('term-token'));
        const raw = response({ url: 'wss://relay/1' }, 201);
        const mock = stubFetch(raw);

        await expect(terminalPostJson('/terminal/sessions/1/ticket', {})).resolves.toBe(raw);

        const { url, init, headers } = requestCall(mock);
        expect(url).toBe('/terminal/sessions/1/ticket');
        expect(init.method).toBe('POST');
        expect(init.credentials).toBe('same-origin');
        expect(headers['X-XSRF-TOKEN']).toBe('term-token');
        expect(headers['X-CSRF-TOKEN']).toBeUndefined();
        expect(headers['Content-Type']).toBe('application/json');
        expect(init.body).toBe('{}');
    });

    it('Telemetry getJson sends the live CSRF cookie, signal and parses JSON', async () => {
        setMeta('stale-meta');
        setCookie('__Host-XSRF-TOKEN=' + encodeURIComponent('telemetry-token'));
        const controller = new AbortController();
        const mock = stubFetch(response({ lines: [] }));

        await expect(telemetryGetJson<{ lines: unknown[] }>('/telemetry/logs/data', controller.signal)).resolves.toEqual({ lines: [] });

        const { url, init, headers } = requestCall(mock);
        expect(url).toBe('/telemetry/logs/data');
        expect(init.method).toBe('GET');
        expect(init.signal).toBe(controller.signal);
        expect(headers['X-XSRF-TOKEN']).toBe('telemetry-token');
        expect(headers['X-CSRF-TOKEN']).toBeUndefined();
    });

    it('Telemetry getJson throws the shared HttpError(message, status, errors)', async () => {
        setMeta('meta-token');
        stubFetch(response({ message: 'Loki unreachable' }, 503));

        const failure = await capture(telemetryGetJson('/telemetry/logs/data'));

        expect(failure).toBeInstanceOf(HttpError);
        expect(failure).toMatchObject({ status: 503, message: 'Loki unreachable', errors: {} });
    });
});
