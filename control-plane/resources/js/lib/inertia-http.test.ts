// @vitest-environment jsdom
import { http } from '@inertiajs/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { inertiaHttpOptions } from './http';

class FakeXMLHttpRequest {
    static last: FakeXMLHttpRequest | undefined;

    status = 204;

    responseText = '';

    upload = {};

    onabort: (() => void) | null = null;

    onerror: (() => void) | null = null;

    onload: (() => void) | null = null;

    private readonly headers: Record<string, string> = {};

    constructor() {
        FakeXMLHttpRequest.last = this;
    }

    open(): void {}

    setRequestHeader(name: string, value: string): void {
        this.headers[name.toLowerCase()] = value;
    }

    getAllResponseHeaders(): string {
        return '';
    }

    send(): void {
        this.onload?.();
    }

    abort(): void {
        this.onabort?.();
    }

    header(name: string): string | undefined {
        return this.headers[name.toLowerCase()];
    }
}

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('Inertia HTTP client XSRF', () => {
    it('sends the prefixed CSRF cookie in X-XSRF-TOKEN through the Inertia XHR client', async () => {
        const previous = http.getClient();
        vi.stubGlobal('XMLHttpRequest', FakeXMLHttpRequest);
        vi.spyOn(document, 'cookie', 'get').mockReturnValue('__Host-XSRF-TOKEN=' + encodeURIComponent('csrf token'));

        try {
            http.setClient(inertiaHttpOptions());

            await http.getClient().request({ method: 'post', url: '/login', data: {} });

            expect(FakeXMLHttpRequest.last?.header('X-XSRF-TOKEN')).toBe('csrf token');
            expect(FakeXMLHttpRequest.last?.header('X-Requested-With')).toBe('XMLHttpRequest');
        } finally {
            http.setClient(previous);
        }
    });

    it('falls back to XSRF-TOKEN on a plain-HTTP install', () => {
        vi.spyOn(document, 'cookie', 'get').mockReturnValue('XSRF-TOKEN=' + encodeURIComponent('dev token'));

        expect(inertiaHttpOptions()).toEqual({ xsrfCookieName: 'XSRF-TOKEN', xsrfHeaderName: 'X-XSRF-TOKEN' });
    });
});
