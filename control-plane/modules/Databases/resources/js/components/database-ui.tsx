import { HttpError, requestJson } from '@/lib/http';

/** Preserve Databases' established "Pending" and "Succeeded" labels on the shared StatusBadge. */
export function databaseStatusLabel(status: string): string | undefined {
    if (status === 'pending') return 'Pending';
    if (status === 'succeeded') return 'Succeeded';

    return undefined;
}

/** Request helper for JSON endpoints (session auth + CSRF). */
export async function postJson<T>(url: string): Promise<T> {
    try {
        return await requestJson<T>(url, 'POST');
    } catch (error) {
        if (error instanceof HttpError) {
            throw new Error(error.status === 403 ? 'You are not allowed to do this.' : `HTTP ${error.status}`, { cause: error });
        }

        throw error;
    }
}
