import { requestJson } from '@/lib/http';

/** GET a JSON endpoint of this app (session auth), surfacing `{ message }` bodies as errors. */
export function getJson<T>(url: string, signal?: AbortSignal): Promise<T> {
    return requestJson<T>(url, 'GET', undefined, { signal });
}

export function queryString(params: Record<string, string | number | boolean | null | undefined>): string {
    const search = new URLSearchParams();

    Object.entries(params).forEach(([key, value]) => {
        if (value !== null && value !== undefined && value !== '' && value !== false) {
            search.set(key, value === true ? '1' : String(value));
        }
    });

    const text = search.toString();

    return text ? `?${text}` : '';
}

export function formatDuration(ms: number): string {
    if (ms === 0) return '0ms';
    if (ms < 1) return `${Math.round(ms * 1000)}µs`;
    if (ms < 1000) return `${ms < 10 ? ms.toFixed(1) : Math.round(ms)}ms`;
    if (ms < 60_000) return `${(ms / 1000).toFixed(2)}s`;

    return `${(ms / 60_000).toFixed(1)}m`;
}
