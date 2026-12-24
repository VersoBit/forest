import {
    AGE_IDENTITY,
    BackupBadges,
    DrillHistory,
    ProtectionFields,
    needsIdentity,
    protectionFrom,
    protectionPayload,
    useKeyExport,
    type ProtectionValue,
} from '@/components/backup-protection';
import {
    Button,
    Callout,
    DataTable,
    Dialog,
    Field,
    Input,
    RelativeTime,
    Section,
    Select,
    StatusBadge,
    Switch,
    Tag,
    toast,
} from '@/components/forest';
import { formatBytes } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { Archive, CalendarClock, FlaskConical, FolderSearch, KeyRound, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    CONSISTENCY_OPTIONS,
    GIB,
    type BackupBackend,
    type BackupSchedule,
    type Consistency,
    type KopiaRepositorySummary,
    type ServerOption,
    type StorageProvider,
    type Volume,
    type VolumeBackup,
} from '../types';
import { useVolumeAction } from './api';
import { SnapshotBrowserDialog } from './snapshot-browser-dialog';

interface Props {
    volume: Volume;
    backups: VolumeBackup[];
    schedules: BackupSchedule[];
    providers: StorageProvider[];
    kopia?: KopiaRepositorySummary | null;
    servers: ServerOption[];
    canManage: boolean;
    canBrowse?: boolean;
}

interface ScheduleForm {
    backend: BackupBackend;
    storage_provider_id: string;
    cron: string;
    retention_count: string;
    retention_days: string;
    consistency: Consistency;
    enabled: boolean;
}

/** Backups of a volume: run one now, schedules with retention, the snapshots with restore (into a new volume or selective files). */
export function BackupsSection({ volume, backups, schedules, providers, kopia = null, servers, canManage, canBrowse = false }: Props) {
    const supportsFkb1 = volume.kind === 'docker' || volume.kind === 'sized';
    const supportsKopia = supportsFkb1 || (volume.kind === 'shared_path' && volume.shared_type === 'directory');
    const kopiaReady = !!kopia?.ready;
    const defaultBackend: BackupBackend = !supportsFkb1 ? 'kopia' : kopiaReady && kopia?.default_for_new ? 'kopia' : 'fkb1';

    const [backingUp, setBackingUp] = useState(false);
    const [editing, setEditing] = useState<BackupSchedule | 'new' | null>(null);
    const [restoring, setRestoring] = useState<VolumeBackup | null>(null);
    const [browsing, setBrowsing] = useState<VolumeBackup | null>(null);
    const [deleting, setDeleting] = useState<VolumeBackup | null>(null);
    const [now, setNow] = useState({ backend: defaultBackend, storage_provider_id: providers[0]?.id ?? '', consistency: 'none' as Consistency });
    const [schedule, setSchedule] = useState<ScheduleForm>(emptySchedule(providers, defaultBackend));
    const [restore, setRestore] = useState({ server_id: '', name: '', size_gib: '', swap: false, identity: '' });
    const [protection, setProtection] = useState<ProtectionValue>(protectionFrom());
    const action = useVolumeAction();
    const keys = useKeyExport((message) => toast.error(message));
    const drillServers = servers.filter((server) => server.id !== volume.server?.id);
    const providerName = (id: string | null) => providers.find((provider) => provider.id === id)?.name ?? 'Deleted storage';

    useEffect(() => {
        setProtection(protectionFrom(editing && editing !== 'new' ? editing : undefined));
        if (editing === 'new') setSchedule(emptySchedule(providers, defaultBackend));
        else if (editing)
            setSchedule({
                backend: editing.backend ?? 'fkb1',
                storage_provider_id: editing.storage_provider_id ?? providers[0]?.id ?? '',
                cron: editing.cron,
                retention_count: editing.retention_count?.toString() ?? '',
                retention_days: editing.retention_days?.toString() ?? '',
                consistency: editing.consistency,
                enabled: editing.enabled,
            });
        action.setErrors({});
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [editing]);

    useEffect(() => {
        if (restoring) {
            setRestore({
                server_id: volume.server?.id ?? servers[0]?.id ?? '',
                name: `${restoring.volume_name}-restored`.slice(0, 63),
                size_gib: '',
                swap: false,
                identity: '',
            });
            action.setErrors({});
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [restoring]);

    if (!supportsKopia) {
        return (
            <Section title="Backups" description="Only Docker, sized, and shared directory volumes are backed up by Forest.">
                <p className="text-fg-muted text-sm">
                    {volume.kind === 'shared_path'
                        ? 'Single shared files are kept with their site on every server.'
                        : 'Host paths are the server’s own files.'}
                </p>
            </Section>
        );
    }

    if (!supportsFkb1 && !kopiaReady && backups.length === 0 && schedules.length === 0) {
        return (
            <Section title="Backups" description="Shared directory volumes are backed up using your organization Kopia repository (Direct to S3).">
                <Callout tone="info">Configure Kopia under Settings → Backup storage to back up this shared directory.</Callout>
            </Section>
        );
    }

    const saveSchedule = async () => {
        const body = {
            ...schedule,
            storage_provider_id: schedule.backend === 'kopia' ? (kopia?.storage_provider_id ?? null) : schedule.storage_provider_id,
            retention_count: schedule.retention_count ? Number(schedule.retention_count) : null,
            retention_days: schedule.retention_days ? Number(schedule.retention_days) : null,
            ...protectionPayload(protection, false),
        };
        const ok =
            editing === 'new'
                ? await action.run('POST', `/volumes/${volume.id}/schedules`, body, 'Schedule saved')
                : await action.run('PUT', `/volumes/schedules/${(editing as BackupSchedule).id}`, body, 'Schedule saved');
        if (ok !== null) setEditing(null);
    };

    const enableKopiaQuick = () => {
        if (!kopiaReady) return;
        void action.run(
            'POST',
            `/volumes/${volume.id}/schedules`,
            {
                backend: 'kopia',
                storage_provider_id: kopia?.storage_provider_id ?? null,
                cron: '0 * * * *',
                retention_count: 24,
                consistency: 'none',
                enabled: true,
            },
            'Kopia schedule enabled',
        );
    };

    return (
        <Section
            title="Backups"
            description="Consistent snapshots in your backup storage (FKB1 archives or deduplicated Kopia snapshots with single-file restore)."
            bare
            aside={
                canManage &&
                ((providers.length > 0 && supportsFkb1) || kopiaReady) && (
                    <>
                        {kopiaReady && schedules.length === 0 && (
                            <Button size="sm" onClick={enableKopiaQuick}>
                                Enable Kopia schedule
                            </Button>
                        )}
                        <Button size="sm" icon={<CalendarClock />} onClick={() => setEditing('new')}>
                            Add schedule
                        </Button>
                        <Button
                            size="sm"
                            variant="primary"
                            icon={<Archive />}
                            onClick={() => {
                                setNow({ backend: defaultBackend, storage_provider_id: providers[0]?.id ?? '', consistency: 'none' });
                                setBackingUp(true);
                            }}
                            disabled={volume.status !== 'active' && volume.kind !== 'shared_path'}
                        >
                            Back up now
                        </Button>
                    </>
                )
            }
        >
            {providers.length === 0 && !kopiaReady && (
                <Callout tone="info">Add backup storage (Settings → Backup storage) to back up volumes.</Callout>
            )}

            {schedules.length > 0 && (
                <DataTable<BackupSchedule>
                    label="Backup schedules"
                    rows={schedules}
                    rowKey={(row) => row.id}
                    columns={[
                        {
                            id: 'cron',
                            header: 'Schedule (UTC)',
                            cell: (row) => (
                                <span className="flex items-center gap-2">
                                    <span className="font-mono text-xs">{row.cron}</span>
                                    {!row.enabled && <Tag tone="faint">Paused</Tag>}
                                </span>
                            ),
                        },
                        { id: 'storage', header: 'Storage', cell: (row) => <span className="text-sm">{providerName(row.storage_provider_id)}</span> },
                        {
                            id: 'retention',
                            header: 'Keeps',
                            hideOnMobile: true,
                            cell: (row) => (
                                <span className="text-fg-muted text-xs">
                                    {[row.retention_count && `${row.retention_count} backups`, row.retention_days && `${row.retention_days} days`]
                                        .filter(Boolean)
                                        .join(' · ') || 'Everything'}
                                </span>
                            ),
                        },
                        {
                            id: 'protection',
                            header: 'Keys · drills',
                            hideOnMobile: true,
                            cell: (row) => (
                                <span className="flex flex-wrap items-center gap-1">
                                    {row.backend === 'kopia' && <Tag tone="info">Kopia</Tag>}
                                    <Tag icon={<KeyRound />}>
                                        {row.backend === 'kopia' ? 'org Kopia key' : row.encryption_mode === 'customer' ? 'your key' : 'Forest'}
                                    </Tag>
                                    <Tag>{row.drill === 'off' ? 'no drills' : `${row.drill} drills`}</Tag>
                                    {row.drills[0] && (
                                        <Tag
                                            tone={
                                                row.drills[0].status === 'passed' ? 'success' : row.drills[0].status === 'failed' ? 'danger' : 'faint'
                                            }
                                        >
                                            {row.drills[0].status}
                                        </Tag>
                                    )}
                                </span>
                            ),
                        },
                        { id: 'next', header: 'Next run', hideOnMobile: true, cell: (row) => <RelativeTime value={row.next_run_at} fallback="—" /> },
                    ]}
                    rowActions={
                        canManage
                            ? (row) => [
                                  // forest.yaml's schedule is edited in the file.
                                  {
                                      label: row.managed ? 'Set by forest.yaml' : 'Edit',
                                      icon: <Pencil />,
                                      disabled: !!row.managed,
                                      onSelect: () => setEditing(row),
                                  },
                                  {
                                      label: 'Drill now',
                                      icon: <FlaskConical />,
                                      onSelect: () => void action.run('POST', `/volumes/schedules/${row.id}/drill`, {}, 'Restore drill started'),
                                  },
                                  { type: 'separator' },
                                  {
                                      label: 'Delete schedule',
                                      icon: <Trash2 />,
                                      danger: true,
                                      disabled: !!row.managed,
                                      onSelect: () => void action.run('DELETE', `/volumes/schedules/${row.id}`, undefined, 'Schedule deleted'),
                                  },
                              ]
                            : undefined
                    }
                />
            )}

            <DataTable<VolumeBackup>
                label="Backups"
                rows={backups}
                rowKey={(row) => row.id}
                empty={{ icon: <Archive />, title: 'No backups yet', description: 'Back up now or add a schedule.', size: 'sm' }}
                columns={[
                    {
                        id: 'created',
                        header: 'Taken',
                        cell: (row) => (
                            <span className="flex items-center gap-2">
                                <RelativeTime value={row.created_at} />
                                {row.trigger !== 'manual' && <Tag tone="faint">{row.trigger}</Tag>}
                            </span>
                        ),
                    },
                    {
                        id: 'size',
                        header: 'Size',
                        align: 'right',
                        cell: (row) => <span className="text-fg-muted tabular text-xs">{formatBytes(row.size_bytes)}</span>,
                    },
                    {
                        id: 'storage',
                        header: 'Storage',
                        hideOnMobile: true,
                        cell: (row) => <span className="text-sm">{providerName(row.storage_provider_id)}</span>,
                    },
                    { id: 'protection', header: 'Protection', hideOnMobile: true, cell: (row) => <BackupBadges backup={row} /> },
                    {
                        id: 'status',
                        header: 'Status',
                        align: 'right',
                        cell: (row) => (
                            <span title={row.error ?? undefined}>
                                <StatusBadge
                                    status={row.status === 'pruned' ? 'removed' : row.status}
                                    label={row.status === 'pruned' ? 'Pruned' : undefined}
                                />
                            </span>
                        ),
                    },
                ]}
                rowActions={
                    canManage || canBrowse
                        ? (row) => [
                              ...(canBrowse && row.backend === 'kopia' && row.restorable
                                  ? [
                                        {
                                            label: 'Browse & restore files…',
                                            icon: <FolderSearch />,
                                            onSelect: () => setBrowsing(row),
                                        },
                                    ]
                                  : []),
                              ...(canManage && supportsFkb1
                                  ? [
                                        {
                                            label: 'Restore into a new volume',
                                            icon: <RotateCcw />,
                                            disabled: !row.restorable || row.volume_kind === 'shared_path',
                                            onSelect: () => setRestoring(row),
                                        },
                                    ]
                                  : []),
                              ...(canManage && row.restorable && row.backend !== 'kopia' && row.encryption_mode === 'cp'
                                  ? [
                                        {
                                            label: 'Export backup key…',
                                            icon: <KeyRound />,
                                            onSelect: () => void keys.exportKey(`/volumes/backups/${row.id}/key`),
                                        },
                                    ]
                                  : []),
                              ...(canManage
                                  ? [
                                        { type: 'separator' as const },
                                        {
                                            label: 'Delete backup',
                                            icon: <Trash2 />,
                                            danger: true,
                                            disabled: row.status === 'pending',
                                            onSelect: () => setDeleting(row),
                                        },
                                    ]
                                  : []),
                          ]
                        : undefined
                }
            />

            <Dialog
                open={backingUp}
                onOpenChange={setBackingUp}
                title={`Back up ${volume.name}`}
                footer={
                    <>
                        <Button variant="ghost" onClick={() => setBackingUp(false)}>
                            Cancel
                        </Button>
                        <Button
                            variant="primary"
                            loading={action.busy}
                            disabled={now.backend !== 'kopia' && !now.storage_provider_id}
                            onClick={async () => {
                                const payload = {
                                    backend: now.backend,
                                    storage_provider_id: now.backend === 'kopia' ? (kopia?.storage_provider_id ?? null) : now.storage_provider_id,
                                    consistency: now.consistency,
                                };
                                if ((await action.run('POST', `/volumes/${volume.id}/backups`, payload, 'Backup started')) !== null)
                                    setBackingUp(false);
                            }}
                        >
                            Back up
                        </Button>
                    </>
                }
            >
                <div className="grid gap-4">
                    {supportsFkb1 && kopiaReady && (
                        <Field label="Backup engine" error={action.errors.backend}>
                            <Select
                                value={now.backend}
                                onValueChange={(value) => setNow({ ...now, backend: value as BackupBackend })}
                                options={[
                                    { value: 'fkb1', label: 'Standard (FKB1)' },
                                    { value: 'kopia', label: 'Kopia (Direct to S3)' },
                                ]}
                            />
                        </Field>
                    )}
                    {now.backend === 'kopia' ? (
                        <p className="text-fg-muted text-xs">
                            Streams straight into your organization Kopia repository ({kopia?.bucket}/{kopia?.full_prefix}) with deduplication.
                        </p>
                    ) : (
                        <Field label="Storage" error={action.errors.storage_provider_id}>
                            <Select
                                value={now.storage_provider_id}
                                onValueChange={(value) => setNow({ ...now, storage_provider_id: value })}
                                options={providerOptions(providers)}
                            />
                        </Field>
                    )}
                    <Field
                        label="Consistency"
                        error={action.errors.consistency}
                        hint="Pausing or stopping the services that write to it gives a consistent snapshot."
                    >
                        <Select
                            value={now.consistency}
                            onValueChange={(value) => setNow({ ...now, consistency: value })}
                            options={CONSISTENCY_OPTIONS}
                        />
                    </Field>
                </div>
            </Dialog>

            <Dialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
                title={editing === 'new' ? 'Add backup schedule' : 'Edit backup schedule'}
                footer={
                    <>
                        <Button variant="ghost" onClick={() => setEditing(null)}>
                            Cancel
                        </Button>
                        <Button
                            variant="primary"
                            loading={action.busy}
                            disabled={!schedule.cron.trim() || (schedule.backend !== 'kopia' && !schedule.storage_provider_id)}
                            onClick={() => void saveSchedule()}
                        >
                            Save schedule
                        </Button>
                    </>
                }
            >
                <div className="grid gap-4">
                    <Field label="Cron (UTC)" required error={action.errors.cron} hint="e.g. 0 3 * * * for every day at 03:00 UTC.">
                        <Input mono value={schedule.cron} onChange={(event) => setSchedule({ ...schedule, cron: event.target.value })} />
                    </Field>
                    {supportsFkb1 && kopiaReady && (
                        <Field label="Backup engine" error={action.errors.backend}>
                            <Select
                                value={schedule.backend}
                                onValueChange={(value) => setSchedule({ ...schedule, backend: value as BackupBackend })}
                                options={[
                                    { value: 'fkb1', label: 'Standard (FKB1)' },
                                    { value: 'kopia', label: 'Kopia (Direct to S3)' },
                                ]}
                            />
                        </Field>
                    )}
                    {schedule.backend === 'kopia' ? (
                        <p className="text-fg-muted text-xs">
                            Uses the organization Kopia repository ({kopia?.bucket}/{kopia?.full_prefix}).
                        </p>
                    ) : (
                        <Field label="Storage" error={action.errors.storage_provider_id}>
                            <Select
                                value={schedule.storage_provider_id}
                                onValueChange={(value) => setSchedule({ ...schedule, storage_provider_id: value })}
                                options={providerOptions(providers)}
                            />
                        </Field>
                    )}
                    <div className="grid grid-cols-2 gap-4">
                        <Field label="Keep at most" error={action.errors.retention_count}>
                            <Input
                                type="number"
                                min={1}
                                value={schedule.retention_count}
                                onChange={(event) => setSchedule({ ...schedule, retention_count: event.target.value })}
                                suffix={<span className="text-fg-faint text-xs">backups</span>}
                            />
                        </Field>
                        <Field label="Keep for" error={action.errors.retention_days}>
                            <Input
                                type="number"
                                min={1}
                                value={schedule.retention_days}
                                onChange={(event) => setSchedule({ ...schedule, retention_days: event.target.value })}
                                suffix={<span className="text-fg-faint text-xs">days</span>}
                            />
                        </Field>
                    </div>
                    <Field label="Consistency" error={action.errors.consistency}>
                        <Select
                            value={schedule.consistency}
                            onValueChange={(value) => setSchedule({ ...schedule, consistency: value })}
                            options={CONSISTENCY_OPTIONS}
                        />
                    </Field>
                    <Field label="Enabled" inline>
                        <Switch checked={schedule.enabled} onCheckedChange={(checked) => setSchedule({ ...schedule, enabled: checked })} />
                    </Field>
                    <ProtectionFields
                        value={protection}
                        onChange={setProtection}
                        errors={action.errors}
                        servers={drillServers}
                        withQuery={false}
                        kopia={schedule.backend === 'kopia'}
                    />
                    {editing && editing !== 'new' && (
                        <Field label="Last drills">
                            <DrillHistory drills={editing.drills} />
                        </Field>
                    )}
                </div>
            </Dialog>

            <Dialog
                open={restoring !== null}
                onOpenChange={(open) => !open && setRestoring(null)}
                title="Restore into a new volume"
                description="The backup is unpacked into a new volume after its checksum is verified. The current volume is not touched."
                footer={
                    <>
                        <Button variant="ghost" onClick={() => setRestoring(null)}>
                            Cancel
                        </Button>
                        <Button
                            variant="primary"
                            loading={action.busy}
                            disabled={
                                !restore.name.trim() ||
                                !restore.server_id ||
                                (restoring !== null && needsIdentity(restoring) && !AGE_IDENTITY.test(restore.identity.trim()))
                            }
                            onClick={async () => {
                                const body = {
                                    server_id: restore.server_id,
                                    name: restore.name.trim(),
                                    swap: restore.swap,
                                    // Customer-held keys: for this restore only, never stored.
                                    ...(restoring && needsIdentity(restoring) ? { identity: restore.identity.trim() } : {}),
                                    ...(restore.size_gib ? { size_bytes: Math.round(Number(restore.size_gib) * GIB) } : {}),
                                };
                                const ok = await action.run('POST', `/volumes/backups/${restoring?.id}/restore`, body, 'Restore started');
                                setRestore((current) => ({ ...current, identity: '' }));
                                if (ok !== null) setRestoring(null);
                            }}
                        >
                            Restore
                        </Button>
                    </>
                }
            >
                <div className="grid gap-4">
                    <Field label="Server" error={action.errors.server_id}>
                        <Select
                            value={restore.server_id}
                            onValueChange={(value) => setRestore({ ...restore, server_id: value, swap: value === volume.server?.id && restore.swap })}
                            options={servers.map((server) => ({ value: server.id, label: server.name }))}
                        />
                    </Field>
                    {restoring && needsIdentity(restoring) && (
                        <Field
                            label="Your age private key"
                            error={action.errors.identity}
                            hint="This backup is encrypted to your age key. It is sent to the server for this restore only and never stored."
                        >
                            <Input
                                type="password"
                                mono
                                autoComplete="off"
                                placeholder="AGE-SECRET-KEY-1…"
                                value={restore.identity}
                                onChange={(event) => setRestore({ ...restore, identity: event.target.value })}
                            />
                        </Field>
                    )}
                    <Field label="New volume name" required error={action.errors.name}>
                        <Input mono value={restore.name} onChange={(event) => setRestore({ ...restore, name: event.target.value })} />
                    </Field>
                    {restoring?.volume_kind === 'sized' && (
                        <Field
                            label="Size"
                            error={action.errors.size_bytes}
                            hint={`At least ${formatBytes(Math.max(restoring.volume_size_bytes ?? 0, Math.ceil((restoring.uncompressed_bytes ?? 0) * 1.2)))} (leave empty for that).`}
                        >
                            <Input
                                type="number"
                                min={1}
                                value={restore.size_gib}
                                onChange={(event) => setRestore({ ...restore, size_gib: event.target.value })}
                                suffix={<span className="text-fg-faint text-xs">GiB</span>}
                            />
                        </Field>
                    )}
                    <Field
                        label="Swap it in"
                        inline
                        error={action.errors.swap}
                        hint="When ready, the services using this volume switch to the restored one and redeploy. Same server only."
                    >
                        <Switch
                            checked={restore.swap}
                            disabled={restore.server_id !== volume.server?.id || restoring?.volume_id !== volume.id}
                            onCheckedChange={(checked) => setRestore({ ...restore, swap: checked })}
                        />
                    </Field>
                </div>
            </Dialog>

            <Dialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                size="sm"
                title="Delete this backup?"
                footer={
                    <>
                        <Button variant="ghost" onClick={() => setDeleting(null)}>
                            Cancel
                        </Button>
                        <Button
                            variant="danger"
                            loading={action.busy}
                            onClick={async () => {
                                if ((await action.run('DELETE', `/volumes/backups/${deleting?.id}`, undefined, 'Backup deleted')) !== null)
                                    setDeleting(null);
                            }}
                        >
                            Delete backup
                        </Button>
                    </>
                }
            >
                <p className="text-fg-muted text-sm">
                    The snapshot is removed from {providerName(deleting?.storage_provider_id ?? null)}. This cannot be undone.
                </p>
            </Dialog>

            {keys.dialog}

            <SnapshotBrowserDialog
                backup={browsing}
                volumeName={volume.name}
                canManage={canManage}
                onClose={() => setBrowsing(null)}
                onRestored={() => router.reload({ only: ['operations'] })}
            />

            {canManage && ((providers.length > 0 && supportsFkb1) || kopiaReady) && schedules.length === 0 && (
                <p className="text-fg-faint flex items-center gap-1 text-xs">
                    <Plus className="size-3" aria-hidden /> No schedule: back it up regularly with Add schedule.
                </p>
            )}
        </Section>
    );
}

function emptySchedule(providers: StorageProvider[], backend: BackupBackend): ScheduleForm {
    return {
        backend,
        storage_provider_id: providers[0]?.id ?? '',
        cron: '0 3 * * *',
        retention_count: '7',
        retention_days: '',
        consistency: 'none',
        enabled: true,
    };
}

function providerOptions(providers: StorageProvider[]) {
    return providers.map((provider) => ({ value: provider.id, label: `${provider.name} (${provider.bucket})` }));
}
