import { requestJson } from '@/lib/http';
import { useCallback, useEffect, useState } from 'react';

export interface PolledJsonState<T> {
    data: T | null;
    /** The raw failure: callers distinguish HttpError statuses (e.g. a 503 unreachable backend). */
    error: unknown;
    loading: boolean;
    reload: () => void;
}

/**
 * GET a JSON endpoint, re-fetching on an interval while enabled. Requests are cancelled on unmount and when the
 * URL changes; the last data stays visible while a new range loads.
 */
export function usePolledJson<T>(url: string | null, options: { interval?: number; enabled?: boolean } = {}): PolledJsonState<T> {
    const { interval = 60_000, enabled = true } = options;
    const [data, setData] = useState<T | null>(null);
    const [error, setError] = useState<unknown>(null);
    const [loading, setLoading] = useState(true);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        if (!enabled || !url) return;
        const controller = new AbortController();
        let active = true;

        const load = async () => {
            setLoading(true);
            try {
                const body = await requestJson<T>(url, 'GET', undefined, { signal: controller.signal });
                if (!active) return;
                setData(body);
                setError(null);
            } catch (caught) {
                if (!active || controller.signal.aborted) return;
                setError(caught);
            } finally {
                if (active) setLoading(false);
            }
        };

        void load();
        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') void load();
        }, interval);

        return () => {
            active = false;
            controller.abort();
            window.clearInterval(timer);
        };
    }, [url, enabled, interval, attempt]);

    const reload = useCallback(() => setAttempt((value) => value + 1), []);

    return { data, error, loading, reload };
}
