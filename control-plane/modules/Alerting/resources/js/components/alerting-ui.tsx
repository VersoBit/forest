import { httpFetch } from '@/lib/http';

/** JSON request with session cookie + CSRF token (for endpoints outside Inertia visits). */
export async function jsonRequest<T>(method: 'GET' | 'POST', url: string): Promise<{ ok: boolean; status: number; body: T | null }> {
    const response = await httpFetch(url, { method });

    let body: T | null;
    try {
        body = (await response.json()) as T;
    } catch {
        body = null;
    }

    return { ok: response.ok, status: response.status, body };
}
