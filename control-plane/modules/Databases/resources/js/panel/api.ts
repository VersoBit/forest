import { toast } from '@/components/forest';
import { useJson } from '@/hooks/use-json';
import { errorMessage, requestJson, type HttpMethod } from '@/lib/http';
import { type ServicePanelContext } from '@/lib/registry';
import {
    type BackupRow,
    type Connection,
    type DatabaseInstance,
    type DatabaseRow,
    type DatabaseUserRow,
    type InstanceOptions,
    type KopiaRepositorySummary,
    type RestoreRow,
    type RestoreTarget,
    type ScheduleRow,
    type StorageOption,
} from '../types';

/** GET /databases/databases/{database} (JSON): everything the database panel shows. */
export interface DatabasePanelData {
    database: DatabaseRow;
    instance: DatabaseInstance;
    connection: Connection;
    users: DatabaseUserRow[];
    schedules: ScheduleRow[];
    backups: BackupRow[];
    restores: RestoreRow[];
    storage_providers: StorageOption[];
    kopia?: KopiaRepositorySummary | null;
    restore_targets: RestoreTarget[];
    options: InstanceOptions;
    can: { manage: boolean; reveal: boolean; restore: boolean; manage_storage: boolean };
}

const BUSY = ['pending', 'running', 'deleting'];

/** One shared, polled request for all database tabs (fast while something is in progress). */
export function useDatabasePanel(ctx: ServicePanelContext) {
    const url = `/databases/databases/${ctx.service.ref_id}`;
    const first = useJson<DatabasePanelData>(url, { interval: 20000 });
    const data = first.data;
    const busy = Boolean(
        data &&
        (BUSY.includes(data.database.status) ||
            ['pending', 'upgrading', 'deleting'].includes(data.instance.status) ||
            data.instance.rotating_password ||
            data.users.some((user) => BUSY.includes(user.status)) ||
            data.backups.some((backup) => BUSY.includes(backup.status)) ||
            data.restores.some((restore) => BUSY.includes(restore.status))),
    );
    // A second subscription only adds the fast poll while busy (same cached URL).
    useJson<DatabasePanelData>(busy ? url : null, { interval: 3000 });

    return first;
}

/** Run a Databases mutation (they answer with a redirect back; the panel re-fetches instead). */
export async function mutate(
    method: HttpMethod,
    url: string,
    body: unknown,
    done: { success: string; reload: () => Promise<void> },
): Promise<boolean> {
    try {
        await requestJson(url, method, body);
        toast.success(done.success);
        await done.reload();

        return true;
    } catch (error) {
        toast.error('Something went wrong', errorMessage(error));

        return false;
    }
}

export function formatBytes(bytes: number | null | undefined): string {
    if (bytes === null || bytes === undefined) return '—';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let value = bytes;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }

    return `${value.toFixed(value < 10 && unit > 0 ? 1 : 0)} ${units[unit]}`;
}

/** Status words of the Databases module in the Forest status language. */
export function resourceStatus(status: string): string {
    return status === 'pending' ? 'provisioning' : status === 'deleting' ? 'removed' : status;
}
