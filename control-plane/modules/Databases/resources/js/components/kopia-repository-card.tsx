import { ReauthDialog } from '@/components/backup-protection';
import { Button } from '@/components/forest/button';
import { Callout } from '@/components/forest/callout';
import { ConfirmDestructive } from '@/components/forest/confirm-destructive';
import { Dialog } from '@/components/forest/dialog';
import { Field } from '@/components/forest/field';
import { Input } from '@/components/forest/input';
import { RelativeTime } from '@/components/forest/relative-time';
import { Section } from '@/components/forest/section';
import { Select } from '@/components/forest/select';
import { StatusBadge } from '@/components/forest/status';
import { Switch } from '@/components/forest/switch';
import { Tag } from '@/components/forest/tag';
import { toast } from '@/components/forest/toast';
import { HttpError, errorMessage, requestJson } from '@/lib/http';
import { router, useForm } from '@inertiajs/react';
import { Copy, Download, KeyRound, Lock, RefreshCw, ShieldAlert, ShieldCheck, Trash2 } from 'lucide-react';
import { useState, type FormEventHandler } from 'react';
import { type KopiaRepositorySummary, type StorageProviderRow } from '../types';

interface Props {
    repository: KopiaRepositorySummary | null;
    providers: StorageProviderRow[];
    compressions: string[];
    canManage: boolean;
}

interface RecoveryKit {
    repository_id: string;
    bucket: string;
    endpoint: string;
    region: string | null;
    prefix: string;
    source_host: string;
    password: string;
    command: string;
    filename: string;
}

export function KopiaRepositoryCard({ repository, providers, compressions, canManage }: Props) {
    const [editing, setEditing] = useState(false);
    const [disconnecting, setDisconnecting] = useState(false);
    const [verifying, setVerifying] = useState(false);
    const [maintaining, setMaintaining] = useState(false);
    const [kit, setKit] = useState<RecoveryKit | null>(null);
    const [reauthOpen, setReauthOpen] = useState(false);
    const [kopiaError, setKopiaError] = useState<string | null>(null);

    const form = useForm({
        storage_provider_id: repository?.storage_provider_id ?? providers[0]?.id ?? '',
        prefix: repository?.prefix ?? 'kopia',
        compression: repository?.compression ?? 'zstd',
        object_lock_enabled: repository?.object_lock_enabled ?? false,
        object_lock_days: String(repository?.object_lock_days ?? 30),
        default_for_new: repository?.default_for_new ?? false,
        retention_hourly: String(repository?.retention.hourly ?? 24),
        retention_daily: String(repository?.retention.daily ?? 14),
        retention_weekly: String(repository?.retention.weekly ?? 4),
        retention_monthly: String(repository?.retention.monthly ?? 6),
        retention_annual: String(repository?.retention.annual ?? 0),
    });

    const openEdit = () => {
        form.clearErrors();
        setKopiaError(null);
        form.setData({
            storage_provider_id: repository?.storage_provider_id ?? providers[0]?.id ?? '',
            prefix: repository?.prefix ?? 'kopia',
            compression: repository?.compression ?? 'zstd',
            object_lock_enabled: repository?.object_lock_enabled ?? false,
            object_lock_days: String(repository?.object_lock_days ?? 30),
            default_for_new: repository?.default_for_new ?? false,
            retention_hourly: String(repository?.retention.hourly ?? 24),
            retention_daily: String(repository?.retention.daily ?? 14),
            retention_weekly: String(repository?.retention.weekly ?? 4),
            retention_monthly: String(repository?.retention.monthly ?? 6),
            retention_annual: String(repository?.retention.annual ?? 0),
        });
        setEditing(true);
    };

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        setKopiaError(null);
        form.transform((data) => ({
            ...data,
            prefix: data.prefix.trim() || 'kopia',
            object_lock_days: Number(data.object_lock_days) || 30,
            retention_hourly: data.retention_hourly === '' ? null : Number(data.retention_hourly),
            retention_daily: data.retention_daily === '' ? null : Number(data.retention_daily),
            retention_weekly: data.retention_weekly === '' ? null : Number(data.retention_weekly),
            retention_monthly: data.retention_monthly === '' ? null : Number(data.retention_monthly),
            retention_annual: data.retention_annual === '' ? null : Number(data.retention_annual),
        }));
        const options = {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
            onError: (errors: Record<string, string>) => {
                if (errors.kopia) setKopiaError(errors.kopia);
            },
        };
        if (repository) {
            form.put(route('databases.kopia.update'), options);
        } else {
            form.post(route('databases.kopia.store'), options);
        }
    };

    const runVerify = () => {
        setVerifying(true);
        setKopiaError(null);
        router.post(
            route('databases.kopia.verify'),
            {},
            {
                preserveScroll: true,
                onError: (errors) => setKopiaError(errors.kopia ?? 'Verification failed.'),
                onFinish: () => setVerifying(false),
            },
        );
    };

    const runMaintenance = (full: boolean) => {
        setMaintaining(true);
        setKopiaError(null);
        router.post(
            route('databases.kopia.maintenance'),
            { full },
            {
                preserveScroll: true,
                onError: (errors) => setKopiaError(errors.kopia ?? 'Maintenance failed.'),
                onFinish: () => setMaintaining(false),
            },
        );
    };

    const fetchRecoveryKit = async () => {
        setKopiaError(null);
        try {
            const data = await requestJson<RecoveryKit>(route('databases.kopia.recovery-kit'), 'POST');
            setKit(data);
            setReauthOpen(false);
        } catch (e) {
            if (e instanceof HttpError && e.status === 423) {
                setReauthOpen(true);
            } else {
                setKopiaError(e instanceof HttpError ? (Object.values(e.errors)[0] ?? e.message) : errorMessage(e));
            }
        }
    };

    const disconnect = () =>
        new Promise<void>((resolve) => {
            router.delete(route('databases.kopia.destroy'), {
                preserveScroll: true,
                onSuccess: () => setDisconnecting(false),
                onError: (errors) => {
                    setKopiaError(errors.kopia ?? 'Could not disconnect Kopia repository.');
                    setDisconnecting(false);
                },
                onFinish: () => resolve(),
            });
        });

    const downloadKit = () => {
        if (!kit) return;
        const body = [
            'Forest Kopia Recovery Kit',
            `Bucket: ${kit.bucket}`,
            `Endpoint: ${kit.endpoint}`,
            ...(kit.region ? [`Region: ${kit.region}`] : []),
            `Prefix: ${kit.prefix}`,
            `Source Host: ${kit.source_host}`,
            `Repository Password: ${kit.password}`,
            '',
            'Connect command:',
            kit.command,
            '',
        ].join('\n');
        const url = URL.createObjectURL(new Blob([body], { type: 'text/plain' }));
        const a = document.createElement('a');
        a.href = url;
        a.download = kit.filename;
        a.click();
        URL.revokeObjectURL(url);
    };

    const copy = async (label: string, text: string) => {
        try {
            await navigator.clipboard.writeText(text);
            toast.success(`${label} copied`);
        } catch {
            toast.error('Clipboard unavailable');
        }
    };

    return (
        <Section
            title="Kopia deduplicated backups (Direct to S3)"
            description="Optional per-organization Kopia repository shared across databases, keystores, and site volumes. Existing FKB1 backups and PITR continue unchanged."
            aside={
                canManage &&
                providers.length > 0 && (
                    <Button size="sm" variant={repository ? 'ghost' : 'primary'} onClick={openEdit}>
                        {repository ? 'Edit policy' : 'Configure Kopia'}
                    </Button>
                )
            }
        >
            {kopiaError && <Callout tone="danger">{kopiaError}</Callout>}

            {!repository ? (
                <Callout tone="info">
                    {providers.length === 0
                        ? 'Add an S3-compatible bucket above first, then configure Kopia for deduplicated snapshots and single-file volume restores.'
                        : 'Kopia is not enabled for this organization yet. Configure it once to opt databases, Redis/Valkey keystores, and site volumes (including shared directories) into deduplicated snapshots.'}
                </Callout>
            ) : (
                <div className="border-border bg-surface-1 grid gap-4 rounded-lg border p-4">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="grid gap-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <StatusBadge
                                    status={repository.ready ? 'active' : repository.status === 'failed' ? 'failed' : 'queued'}
                                    label={repository.ready ? 'Ready' : repository.status}
                                />
                                <span className="font-mono text-sm">
                                    {repository.bucket}/{repository.full_prefix}
                                </span>
                                {repository.object_lock_enabled ? (
                                    <Tag tone="success" icon={<Lock />}>
                                        Object Lock {repository.object_lock_days}d
                                    </Tag>
                                ) : (
                                    <Tag tone="warning" icon={<ShieldAlert />}>
                                        No Object Lock
                                    </Tag>
                                )}
                                {repository.default_for_new && <Tag tone="info">Default for new schedules</Tag>}
                            </div>
                            <p className="text-fg-muted text-xs">
                                Storage: {repository.storage_provider_name} · Compression: <span className="font-mono">{repository.compression}</span>{' '}
                                · GFS: {repository.retention.hourly ?? '—'}h / {repository.retention.daily ?? '—'}d /{' '}
                                {repository.retention.weekly ?? '—'}w / {repository.retention.monthly ?? '—'}m / {repository.retention.annual ?? '—'}y
                            </p>
                            <p className="text-fg-faint flex flex-wrap gap-3 text-xs">
                                <span>Verified: {repository.verified_at ? <RelativeTime value={repository.verified_at} /> : 'never'}</span>
                                <span>
                                    Maintenance:{' '}
                                    {repository.last_maintenance_at ? (
                                        <>
                                            <RelativeTime value={repository.last_maintenance_at} /> ({repository.last_maintenance_status ?? 'ok'})
                                        </>
                                    ) : (
                                        'not run yet'
                                    )}
                                </span>
                            </p>
                            {repository.status_message && <p className="text-danger text-xs">{repository.status_message}</p>}
                            {repository.last_maintenance_error && (
                                <p className="text-danger text-xs">Last maintenance error: {repository.last_maintenance_error}</p>
                            )}
                        </div>
                        {canManage && (
                            <div className="flex flex-wrap gap-1.5">
                                <Button size="sm" variant="ghost" icon={<ShieldCheck />} loading={verifying} onClick={runVerify}>
                                    Verify
                                </Button>
                                <Button size="sm" variant="ghost" icon={<RefreshCw />} loading={maintaining} onClick={() => runMaintenance(true)}>
                                    Run maintenance
                                </Button>
                                <Button size="sm" variant="ghost" icon={<KeyRound />} onClick={() => void fetchRecoveryKit()}>
                                    Recovery kit
                                </Button>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    className="text-danger hover:text-danger"
                                    icon={<Trash2 />}
                                    onClick={() => setDisconnecting(true)}
                                >
                                    Disconnect
                                </Button>
                            </div>
                        )}
                    </div>

                    {!repository.object_lock_enabled && (
                        <Callout tone="warning">
                            S3 Object Lock is off. For direct-to-S3 ransomware protection, use a dedicated bucket with Object Lock enabled (without a
                            bucket-level default retention policy) and let Kopia manage per-object COMPLIANCE locks.
                        </Callout>
                    )}
                </div>
            )}

            <Dialog
                open={editing}
                onOpenChange={(open) => !open && setEditing(false)}
                title={repository ? 'Edit Kopia repository policy' : 'Configure Kopia repository'}
                description="Maintenance runs centrally on the control plane; managed servers receive ephemeral credentials only during snapshot and restore commands."
                size="lg"
                footer={
                    <>
                        <Button variant="ghost" onClick={() => setEditing(false)}>
                            Cancel
                        </Button>
                        <Button
                            variant="primary"
                            type="submit"
                            form="kopia-repo-form"
                            loading={form.processing}
                            disabled={!form.data.storage_provider_id}
                        >
                            {repository ? 'Save policy' : 'Initialize repository'}
                        </Button>
                    </>
                }
            >
                <form id="kopia-repo-form" onSubmit={submit} className="grid gap-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Bucket" error={form.errors.storage_provider_id} required>
                            <Select
                                value={form.data.storage_provider_id}
                                onValueChange={(value) => form.setData('storage_provider_id', value)}
                                disabled={repository !== null}
                                options={providers.map((p) => ({ value: p.id, label: `${p.name} (${p.bucket})` }))}
                            />
                        </Field>
                        <Field label="Prefix" hint="org-<id>/ is appended automatically." error={form.errors.prefix}>
                            <Input
                                value={form.data.prefix}
                                onChange={(e) => form.setData('prefix', e.target.value)}
                                disabled={repository !== null}
                                mono
                                placeholder="kopia"
                            />
                        </Field>
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Compression" error={form.errors.compression}>
                            <Select
                                value={form.data.compression}
                                onValueChange={(value) => form.setData('compression', value)}
                                options={compressions.map((c) => ({ value: c, label: c }))}
                            />
                        </Field>
                        <Field inline label="Default for new schedules" hint="Pre-select Kopia on new DB and volume schedules.">
                            <Switch checked={form.data.default_for_new} onCheckedChange={(value) => form.setData('default_for_new', value)} />
                        </Field>
                    </div>
                    {!repository && (
                        <div className="border-border bg-surface-1 grid gap-3 rounded-md border p-3">
                            <Field
                                inline
                                label="Enable S3 Object Lock (COMPLIANCE)"
                                hint="Bucket must have Object Lock enabled with NO bucket-level default retention policy."
                            >
                                <Switch
                                    checked={form.data.object_lock_enabled}
                                    onCheckedChange={(value) => form.setData('object_lock_enabled', value)}
                                />
                            </Field>
                            {form.data.object_lock_enabled && (
                                <Field label="Object Lock period (days)" error={form.errors.object_lock_days}>
                                    <Input
                                        type="number"
                                        min={1}
                                        max={3650}
                                        value={form.data.object_lock_days}
                                        onChange={(e) => form.setData('object_lock_days', e.target.value)}
                                    />
                                </Field>
                            )}
                        </div>
                    )}
                    <div className="grid gap-2">
                        <p className="text-sm font-medium">Global retention defaults (GFS)</p>
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-5">
                            <Field label="Hourly" error={form.errors.retention_hourly}>
                                <Input
                                    type="number"
                                    min={0}
                                    value={form.data.retention_hourly}
                                    onChange={(e) => form.setData('retention_hourly', e.target.value)}
                                />
                            </Field>
                            <Field label="Daily" error={form.errors.retention_daily}>
                                <Input
                                    type="number"
                                    min={0}
                                    value={form.data.retention_daily}
                                    onChange={(e) => form.setData('retention_daily', e.target.value)}
                                />
                            </Field>
                            <Field label="Weekly" error={form.errors.retention_weekly}>
                                <Input
                                    type="number"
                                    min={0}
                                    value={form.data.retention_weekly}
                                    onChange={(e) => form.setData('retention_weekly', e.target.value)}
                                />
                            </Field>
                            <Field label="Monthly" error={form.errors.retention_monthly}>
                                <Input
                                    type="number"
                                    min={0}
                                    value={form.data.retention_monthly}
                                    onChange={(e) => form.setData('retention_monthly', e.target.value)}
                                />
                            </Field>
                            <Field label="Annual" error={form.errors.retention_annual}>
                                <Input
                                    type="number"
                                    min={0}
                                    value={form.data.retention_annual}
                                    onChange={(e) => form.setData('retention_annual', e.target.value)}
                                />
                            </Field>
                        </div>
                    </div>
                </form>
            </Dialog>

            <Dialog
                open={kit !== null}
                onOpenChange={(open) => !open && setKit(null)}
                title="Kopia recovery kit"
                description="Store this password safely offline. It opens every Kopia snapshot in this organization's repository."
                size="lg"
                footer={
                    <>
                        <Button variant="ghost" onClick={() => setKit(null)}>
                            Close
                        </Button>
                        <Button variant="primary" icon={<Download />} onClick={downloadKit}>
                            Download .txt
                        </Button>
                    </>
                }
            >
                {kit && (
                    <div className="grid gap-4">
                        <Field label="Repository password">
                            <div className="flex gap-2">
                                <Input value={kit.password} readOnly mono />
                                <Button variant="ghost" icon={<Copy />} onClick={() => void copy('Password', kit.password)}>
                                    Copy
                                </Button>
                            </div>
                        </Field>
                        <Field label="Offline CLI connect command">
                            <div className="grid gap-2">
                                <pre className="border-border bg-surface-1 overflow-x-auto rounded-md border p-3 font-mono text-xs">
                                    {kit.command}
                                </pre>
                                <div>
                                    <Button size="sm" variant="ghost" icon={<Copy />} onClick={() => void copy('Command', kit.command)}>
                                        Copy command
                                    </Button>
                                </div>
                            </div>
                        </Field>
                    </div>
                )}
            </Dialog>

            <ReauthDialog open={reauthOpen} onClose={() => setReauthOpen(false)} onConfirmed={() => void fetchRecoveryKit()} />

            <ConfirmDestructive
                open={disconnecting}
                onOpenChange={(open) => !open && setDisconnecting(false)}
                title="Disconnect Kopia repository"
                description="Existing snapshots remain untouched in your bucket, and you can reconnect or inspect them offline using the Recovery Kit."
                confirmText={repository?.prefix ?? 'kopia'}
                confirmLabel="Disconnect Kopia"
                onConfirm={disconnect}
            />
        </Section>
    );
}
