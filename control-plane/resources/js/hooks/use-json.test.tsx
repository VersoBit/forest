// @vitest-environment jsdom
import { HttpError } from '@/lib/http';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useJson } from './use-json';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

function Probe({
    url,
    enabled = true,
    interval = false,
    cache = false,
}: {
    url: string | null;
    enabled?: boolean;
    interval?: number | false;
    cache?: boolean;
}) {
    const state = useJson<{ value: number }>(url, { enabled, interval, unwrap: false, cache });

    return (
        <div>
            <span data-testid="loading">{String(state.loading)}</span>
            <span data-testid="value">{state.data ? String(state.data.value) : 'none'}</span>
            <span data-testid="status">{state.rawError instanceof HttpError ? String(state.rawError.status) : 'none'}</span>
        </div>
    );
}

describe('useJson', () => {
    beforeEach(() => {
        vi.restoreAllMocks();
    });

    afterEach(() => {
        cleanup();
        vi.useRealTimers();
    });

    it('stays idle with loading=false when disabled or url is null', async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        const { rerender } = render(<Probe url="/api/test" enabled={false} />);
        expect(screen.getByTestId('loading').textContent).toBe('false');
        expect(fetchMock).not.toHaveBeenCalled();

        rerender(<Probe url={null} enabled />);
        await act(async () => {
            await Promise.resolve();
        });
        expect(screen.getByTestId('loading').textContent).toBe('false');
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('exposes rawError with HttpError status 503 when uncached fetch fails', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response(JSON.stringify({ message: 'metrics backend unreachable' }), { status: 503 })),
        );

        render(<Probe url="/api/metrics" cache={false} />);

        await waitFor(() => {
            expect(screen.getByTestId('status').textContent).toBe('503');
        });
        expect(screen.getByTestId('loading').textContent).toBe('false');
    });

    it('aborts in-flight uncached requests on URL change and unmount', async () => {
        const signals: AbortSignal[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((_url: string, init?: RequestInit) => {
                if (init?.signal) signals.push(init.signal);
                return new Promise<Response>(() => {});
            }),
        );

        const { rerender, unmount } = render(<Probe url="/api/a" cache={false} />);
        expect(signals).toHaveLength(1);
        expect(signals[0].aborted).toBe(false);

        rerender(<Probe url="/api/b" cache={false} />);
        expect(signals[0].aborted).toBe(true);
        expect(signals).toHaveLength(2);
        expect(signals[1].aborted).toBe(false);

        unmount();
        expect(signals[1].aborted).toBe(true);
    });

    it('pauses polling while hidden and catches up immediately on visibilitychange', async () => {
        vi.useFakeTimers();
        let visibility: DocumentVisibilityState = 'visible';
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });

        let count = 0;
        const fetchMock = vi.fn(async () => new Response(JSON.stringify({ value: ++count }), { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);

        render(<Probe url="/api/poll" interval={60_000} cache={false} />);
        await act(async () => {
            await Promise.resolve();
            await Promise.resolve();
        });
        expect(fetchMock).toHaveBeenCalledTimes(1);

        visibility = 'hidden';
        act(() => {
            document.dispatchEvent(new Event('visibilitychange'));
            vi.advanceTimersByTime(120_000);
        });
        expect(fetchMock).toHaveBeenCalledTimes(1);

        visibility = 'visible';
        await act(async () => {
            document.dispatchEvent(new Event('visibilitychange'));
            await Promise.resolve();
            await Promise.resolve();
        });
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });
});
