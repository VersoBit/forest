import { Button, Callout, Checkbox, DataTable, Dialog, Field, Input, RelativeTime, Switch, toast } from '@/components/forest';
import { HttpError, errorMessage, requestJson } from '@/lib/http';
import { formatBytes } from '@/lib/utils';
import { ChevronRight, File, Folder, FolderOpen, Link2 } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { type SnapshotBrowseEntry, type SnapshotBrowseResult, type VolumeBackup } from '../types';

interface Props {
    backup: VolumeBackup | null;
    volumeName: string;
    canManage: boolean;
    onClose: () => void;
    onRestored: () => void;
}

/** Browse a Kopia volume snapshot straight from S3 and selectively restore files or folders into the volume. */
export function SnapshotBrowserDialog({ backup, volumeName, canManage, onClose, onRestored }: Props) {
    const [path, setPath] = useState('');
    const [result, setResult] = useState<SnapshotBrowseResult | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [selected, setSelected] = useState<string[]>([]);
    const [targetSubpath, setTargetSubpath] = useState('');
    const [overwrite, setOverwrite] = useState(false);
    const [restoring, setRestoring] = useState(false);
    const alive = useRef(true);

    useEffect(() => {
        alive.current = true;
        return () => {
            alive.current = false;
        };
    }, []);

    useEffect(() => {
        if (backup) {
            setPath('');
            setResult(null);
            setError(null);
            setSelected([]);
            setTargetSubpath('');
            setOverwrite(false);
        }
    }, [backup]);

    const load = useCallback(async () => {
        if (!backup) return;
        setLoading(true);
        setError(null);
        try {
            const params = new URLSearchParams(path ? { path } : {});
            const response = await requestJson<{ data: SnapshotBrowseResult }>(`/volumes/backups/${backup.id}/browse?${params}`);
            if (alive.current) setResult(response.data);
        } catch (e) {
            if (alive.current) setError(e instanceof HttpError ? (Object.values(e.errors)[0] ?? e.message) : errorMessage(e));
        } finally {
            if (alive.current) setLoading(false);
        }
    }, [backup, path]);

    useEffect(() => {
        if (backup) void load();
    }, [backup, load]);

    const toggle = (entryPath: string, checked: boolean) => {
        setSelected((current) => {
            if (checked) return current.includes(entryPath) ? current : [...current, entryPath];
            return current.filter((item) => item !== entryPath);
        });
    };

    const restore = async () => {
        if (!backup || selected.length === 0) return;
        setRestoring(true);
        setError(null);
        try {
            await requestJson(`/volumes/backups/${backup.id}/restore-paths`, 'POST', {
                paths: selected,
                target_subpath: targetSubpath.trim() || null,
                overwrite,
            });
            toast.success('Restore started', `Restoring ${selected.length} item${selected.length === 1 ? '' : 's'} into ${volumeName}.`);
            onRestored();
            onClose();
        } catch (e) {
            setError(e instanceof HttpError ? (Object.values(e.errors)[0] ?? e.message) : errorMessage(e));
        } finally {
            setRestoring(false);
        }
    };

    const segments = path === '' ? [] : path.split('/');
    const entries = result?.entries ?? [];

    return (
        <Dialog
            open={backup !== null}
            onOpenChange={(open) => !open && onClose()}
            title={`Browse snapshot · ${volumeName}`}
            description={
                backup
                    ? `Taken ${new Date(backup.created_at).toLocaleString()}${backup.kopia_snapshot_id ? ` · ${backup.kopia_snapshot_id.slice(0, 12)}` : ''}. Select files or folders to restore directly into ${volumeName}.`
                    : undefined
            }
            size="lg"
            footer={
                <>
                    <Button variant="ghost" onClick={onClose}>
                        Close
                    </Button>
                    {canManage && (
                        <Button variant="primary" loading={restoring} disabled={selected.length === 0} onClick={() => void restore()}>
                            Restore selected ({selected.length})
                        </Button>
                    )}
                </>
            }
        >
            <div className="grid gap-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <nav aria-label="Snapshot path" className="flex min-w-0 flex-wrap items-center gap-0.5 font-mono text-xs">
                        <button type="button" className="text-fg-muted hover:text-fg rounded px-1" onClick={() => setPath('')}>
                            /
                        </button>
                        {segments.map((segment, index) => (
                            <span key={index} className="flex items-center gap-0.5">
                                {index > 0 && <ChevronRight className="text-fg-faint size-3" aria-hidden />}
                                <button
                                    type="button"
                                    className="text-fg-muted hover:text-fg rounded px-1"
                                    onClick={() => setPath(segments.slice(0, index + 1).join('/'))}
                                >
                                    {segment}
                                </button>
                            </span>
                        ))}
                    </nav>
                    {selected.length > 0 && (
                        <Button size="sm" variant="ghost" onClick={() => setSelected([])}>
                            Clear selection
                        </Button>
                    )}
                </div>

                {error && <Callout tone="danger">{error}</Callout>}

                <div className="max-h-72 overflow-y-auto">
                    <DataTable<SnapshotBrowseEntry>
                        label="Snapshot entries"
                        rows={entries}
                        loading={loading && !result}
                        rowKey={(row) => row.path}
                        onRowClick={(row) => row.type === 'dir' && setPath(row.path)}
                        empty={{ icon: <FolderOpen />, title: 'Empty directory', size: 'sm' }}
                        columns={[
                            ...(canManage
                                ? [
                                      {
                                          id: 'select',
                                          header: <span className="sr-only">Select</span>,
                                          width: '36px',
                                          cell: (row: SnapshotBrowseEntry) => (
                                              <span onClick={(event) => event.stopPropagation()}>
                                                  <Checkbox
                                                      checked={selected.includes(row.path)}
                                                      aria-label={`Select ${row.path}`}
                                                      onCheckedChange={(checked) => toggle(row.path, checked === true)}
                                                  />
                                              </span>
                                          ),
                                      },
                                  ]
                                : []),
                            {
                                id: 'name',
                                header: 'Name',
                                cell: (row) => (
                                    <span className="flex min-w-0 items-center gap-2">
                                        {row.type === 'dir' ? (
                                            <Folder className="text-fg-faint size-3.5 shrink-0" aria-hidden />
                                        ) : row.type === 'symlink' ? (
                                            <Link2 className="text-fg-faint size-3.5 shrink-0" aria-label="Symbolic link" />
                                        ) : (
                                            <File className="text-fg-faint size-3.5 shrink-0" aria-hidden />
                                        )}
                                        <span className="truncate font-mono text-xs">{row.name}</span>
                                    </span>
                                ),
                            },
                            {
                                id: 'size',
                                header: 'Size',
                                align: 'right',
                                cell: (row) => (
                                    <span className="text-fg-muted tabular text-xs">{row.type === 'file' ? formatBytes(row.size) : ''}</span>
                                ),
                            },
                            {
                                id: 'mtime',
                                header: 'Modified',
                                hideOnMobile: true,
                                cell: (row) => <RelativeTime value={row.mtime} fallback="—" />,
                            },
                        ]}
                    />
                </div>

                {result?.truncated && <p className="text-fg-faint text-xs">Showing the first {result.entries.length} entries.</p>}

                {canManage && (
                    <div className="border-border bg-surface-1 grid gap-3 rounded-md border p-3 sm:grid-cols-2">
                        <Field label="Target subfolder (optional)" hint="Leave blank to restore to the original path inside the volume.">
                            <Input mono placeholder="restored/" value={targetSubpath} onChange={(event) => setTargetSubpath(event.target.value)} />
                        </Field>
                        <Field inline label="Overwrite existing files" hint="Off by default to prevent accidentally replacing newer files.">
                            <Switch checked={overwrite} onCheckedChange={setOverwrite} />
                        </Field>
                    </div>
                )}
            </div>
        </Dialog>
    );
}
