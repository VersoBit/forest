// @vitest-environment jsdom
import type Echo from 'laravel-echo';
import type Pusher from 'pusher-js';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { xsrfToken } from './http';

const REVERB_ENV_KEYS = ['VITE_REVERB_APP_KEY', 'VITE_REVERB_SCHEME', 'VITE_REVERB_PORT', 'VITE_REVERB_HOST'] as const;

class FakeXMLHttpRequest {
    static requests: FakeXMLHttpRequest[] = [];

    readyState = 0;

    status = 0;

    responseText = '';

    withCredentials = false;

    onreadystatechange: (() => void) | null = null;

    method = '';

    url = '';

    body: string | null = null;

    private readonly headers: Record<string, string> = {};

    open(method: string, url: string): void {
        this.method = method;
        this.url = url;
        FakeXMLHttpRequest.requests.push(this);
    }

    setRequestHeader(name: string, value: string): void {
        this.headers[name.toLowerCase()] = value;
    }

    send(body: string | null): void {
        this.body = body;
    }

    abort(): void {}

    header(name: string): string | undefined {
        return this.headers[name.toLowerCase()];
    }
}

function setMeta(name: string, content: string | null): void {
    let element = document.querySelector<HTMLMetaElement>(`meta[name="${name}"]`);

    if (content === null) {
        element?.remove();

        return;
    }

    if (!element) {
        element = document.createElement('meta');
        element.name = name;
        document.head.appendChild(element);
    }

    element.content = content;
}

let cookie = '';

let cookieUnavailable = false;

function setCookie(value: string): void {
    cookie = value;
}

async function createEchoClient(): Promise<Echo<'reverb'>> {
    vi.resetModules();

    // @ts-expect-error The browser bundle has no declaration file.
    const { default: WebPusher } = (await import('pusher-js/dist/web/pusher.js')) as { default: typeof Pusher };
    WebPusher.isReady = false;
    vi.doMock('pusher-js', () => ({ default: WebPusher }));

    const { echo } = await import('./echo');
    const client = echo();

    expect(client).not.toBeNull();

    return client!;
}

function authorize(client: Echo<'reverb'>, channel: string): FakeXMLHttpRequest {
    const pusher = (client.connector as unknown as { pusher: Pusher }).pusher;
    pusher.connection.state = 'connected';
    pusher.connection.socket_id = '123.456';

    client.private(channel);

    const request = FakeXMLHttpRequest.requests.at(-1);

    expect(request).toBeDefined();

    return request!;
}

beforeEach(() => {
    REVERB_ENV_KEYS.forEach((name) => vi.stubEnv(name, undefined));
    FakeXMLHttpRequest.requests = [];
    cookieUnavailable = false;
    setCookie('');
    document.head.innerHTML = '';
    vi.stubGlobal('XMLHttpRequest', FakeXMLHttpRequest);
    vi.spyOn(document, 'cookie', 'get').mockImplementation(() => {
        if (cookieUnavailable) {
            throw new Error('cookie unavailable');
        }

        return cookie;
    });
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    vi.unstubAllEnvs();
    vi.doUnmock('pusher-js');
    document.head.innerHTML = '';
});

describe('echo authorization', () => {
    it('resolves the current __Host-XSRF-TOKEN cookie on every private channel auth request', async () => {
        setMeta('forest-reverb-key', 'reverb-key');
        setMeta('csrf-token', 'meta-token');
        setCookie('__Host-XSRF-TOKEN=' + encodeURIComponent('encrypted-token-1'));

        const client = await createEchoClient();

        expect(client.options).toMatchObject({
            broadcaster: 'reverb',
            key: 'reverb-key',
            wsHost: window.location.hostname,
            wsPort: Number(window.location.port || 80),
            wssPort: Number(window.location.port || 80),
            forceTLS: false,
            enabledTransports: ['ws', 'wss'],
            channelAuthorization: {
                endpoint: '/broadcasting/auth',
                transport: 'ajax',
                headers: { Accept: 'application/json' },
            },
        });

        const first = authorize(client, 'fleet.commands.one');

        expect(first.method).toBe('POST');
        expect(first.url).toBe('/broadcasting/auth');
        expect(first.header('accept')).toBe('application/json');
        expect(first.header('content-type')).toBe('application/x-www-form-urlencoded');
        expect(first.header('x-xsrf-token')).toBe('encrypted-token-1');
        expect(first.header('x-csrf-token')).toBeUndefined();
        expect(first.body).toContain('channel_name=private-fleet.commands.one');
        expect(first.body).not.toContain('encrypted-token-1');
        expect(first.body).not.toContain('meta-token');

        setCookie('__Host-XSRF-TOKEN=' + encodeURIComponent('encrypted-token-2'));

        const second = authorize(client, 'fleet.commands.two');

        expect(second.header('x-xsrf-token')).toBe('encrypted-token-2');
        expect(second.header('x-csrf-token')).toBeUndefined();
        expect(second.body).not.toContain('encrypted-token-2');
    });

    it('uses the ordinary XSRF-TOKEN cookie when the __Host- cookie is absent', async () => {
        setMeta('forest-reverb-key', 'reverb-key');
        setMeta('csrf-token', 'meta-token');
        setCookie('XSRF-TOKEN=' + encodeURIComponent('plain+token/123=='));

        const client = await createEchoClient();
        const request = authorize(client, 'builds.one');

        expect(request.header('x-xsrf-token')).toBe('plain+token/123==');
        expect(request.header('x-csrf-token')).toBeUndefined();

        setCookie('XSRF-TOKEN=plain; ' + '__Host-XSRF-TOKEN=' + encodeURIComponent('host-token'));

        const requestWithBoth = authorize(client, 'builds.two');

        expect(requestWithBoth.header('x-xsrf-token')).toBe('host-token');
    });

    it('falls back to the meta CSRF token only when no CSRF cookie is present', async () => {
        setMeta('forest-reverb-key', 'reverb-key');
        setMeta('csrf-token', 'meta-token-1');

        const client = await createEchoClient();
        const first = authorize(client, 'servers.one');

        expect(first.header('x-csrf-token')).toBe('meta-token-1');
        expect(first.header('x-xsrf-token')).toBeUndefined();
        expect(first.body).not.toContain('meta-token-1');

        setMeta('csrf-token', 'meta-token-2');

        const second = authorize(client, 'servers.two');

        expect(second.header('x-csrf-token')).toBe('meta-token-2');
        expect(second.header('x-xsrf-token')).toBeUndefined();
    });

    it('omits undecodable or unavailable CSRF cookies and falls back safely', async () => {
        setMeta('forest-reverb-key', 'reverb-key');
        setMeta('csrf-token', 'meta-token');
        setCookie('__Host-XSRF-TOKEN=%E0%A4%A');

        const client = await createEchoClient();
        const malformed = authorize(client, 'servers.malformed');

        expect(malformed.header('x-xsrf-token')).toBeUndefined();
        expect(malformed.header('x-csrf-token')).toBe('meta-token');

        setMeta('csrf-token', null);
        setCookie('__Host-XSRF-TOKEN=');

        const empty = authorize(client, 'servers.empty');

        expect(empty.header('x-xsrf-token')).toBeUndefined();
        expect(empty.header('x-csrf-token')).toBeUndefined();

        cookieUnavailable = true;

        const unavailable = authorize(client, 'servers.unavailable');

        expect(unavailable.header('x-xsrf-token')).toBeUndefined();
        expect(unavailable.header('x-csrf-token')).toBeUndefined();
    });

    it('returns no token without a document or with an undecodable cookie', () => {
        const originalDocument = globalThis.document;

        vi.stubGlobal('document', undefined);

        try {
            expect(xsrfToken()).toBe('');
        } finally {
            vi.stubGlobal('document', originalDocument);
        }

        setCookie('__Host-XSRF-TOKEN=%E0%A4%A');
        expect(xsrfToken()).toBe('');
    });

    it('stays null when broadcasting is not configured', async () => {
        vi.resetModules();

        const { echo } = await import('./echo');

        expect(echo()).toBeNull();
    });
});
