import { requestJson } from '@/lib/http';
import { useCallback, useEffect, useRef, useState } from 'react';

interface JsonState<T> {
    data: T | null;
    error: string | null;
    /** Raw failure object: callers may inspect HttpError statuses (e.g. a 503 unreachable backend). */
    rawError: unknown;
    loading: boolean;
    /** Re-fetch now (keeps the current data while loading). */
    reload: () => Promise<void>;
    /** Replace the data locally (optimistic updates). */
    setData: (updater: T | ((current: T | null) => T)) => void;
}

// Shared across mounts so switching panel tabs back and forth renders instantly from the last response.
const cache = new Map<string, unknown>();
// Concurrent mounts of the same URL (e.g. several settings sections of one panel) share one request.
const inflight = new Map<string, Promise<unknown>>();

function fetchShared(url: string): Promise<unknown> {
    const pending = inflight.get(url);
    if (pending) return pending;
    const request = requestJson<unknown>(url).finally(() => inflight.delete(url));
    inflight.set(url, request);

    return request;
}

export interface UseJsonOptions {
    interval?: number | false;
    unwrap?: boolean;
    enabled?: boolean;
    /** Set false for live/polled views that should cancel in-flight requests and bypass cross-mount cache. */
    cache?: boolean;
}

/**
 * GET a JSON endpoint (`{data: T}` envelope unwrapped by default), optionally polling.
 * `url === null` or `enabled === false` pauses the hook with `loading: false`.
 * Polling pauses while the document is hidden and catches up immediately when it becomes visible again.
 */
export function useJson<T>(url: string | null, options: UseJsonOptions = {}): JsonState<T> {
    const { interval = false, unwrap = true, enabled = true, cache: useCache = true } = options;
    const activeUrl = enabled ? url : null;
    const [data, setDataState] = useState<T | null>(() => (useCache && activeUrl ? ((cache.get(activeUrl) as T | undefined) ?? null) : null));
    const [error, setError] = useState<string | null>(null);
    const [rawError, setRawError] = useState<unknown>(null);
    const [loading, setLoading] = useState(() => activeUrl !== null && (!useCache || !cache.has(activeUrl)));
    const current = useRef(activeUrl);
    current.current = activeUrl;
    const abortRef = useRef<AbortController | null>(null);
    const wasHidden = useRef(typeof document !== 'undefined' && document.visibilityState !== 'visible');

    const reload = useCallback(async () => {
        if (!activeUrl) {
            abortRef.current?.abort();
            abortRef.current = null;
            setLoading(false);

            return;
        }

        let controller: AbortController | null = null;
        if (!useCache) {
            abortRef.current?.abort();
            controller = new AbortController();
            abortRef.current = controller;
        }

        setLoading(true);
        try {
            const body = (
                useCache ? await fetchShared(activeUrl) : await requestJson<unknown>(activeUrl, 'GET', undefined, { signal: controller?.signal })
            ) as { data: T } | T;
            const value = (unwrap ? (body as { data: T }).data : body) as T;
            if (useCache) cache.set(activeUrl, value);
            if (current.current === activeUrl && !controller?.signal.aborted) {
                setDataState(value);
                setError(null);
                setRawError(null);
            }
        } catch (e) {
            if (controller?.signal.aborted || (e instanceof DOMException && e.name === 'AbortError')) return;
            if (current.current === activeUrl) {
                setError(e instanceof Error ? e.message : 'Could not load');
                setRawError(e);
            }
        } finally {
            if (current.current === activeUrl && !controller?.signal.aborted) setLoading(false);
        }
    }, [activeUrl, unwrap, useCache]);

    useEffect(() => {
        if (useCache) {
            setDataState(activeUrl ? ((cache.get(activeUrl) as T | undefined) ?? null) : null);
        }
        void reload();

        return () => {
            if (!useCache) {
                abortRef.current?.abort();
                abortRef.current = null;
            }
        };
    }, [activeUrl, useCache, reload]);

    useEffect(() => {
        if (!activeUrl || !interval) return;
        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') void reload();
        }, interval);

        const onVisibilityChange = () => {
            if (document.visibilityState === 'visible') {
                if (wasHidden.current) {
                    wasHidden.current = false;
                    void reload();
                }
            } else {
                wasHidden.current = true;
            }
        };

        document.addEventListener('visibilitychange', onVisibilityChange);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisibilityChange);
        };
    }, [activeUrl, interval, reload]);

    const setData = useCallback(
        (updater: T | ((current: T | null) => T)) => {
            setDataState((previous) => {
                const next = typeof updater === 'function' ? (updater as (current: T | null) => T)(previous) : updater;
                if (useCache && activeUrl) cache.set(activeUrl, next);

                return next;
            });
        },
        [activeUrl, useCache],
    );

    return { data, error, rawError, loading, reload, setData };
}
