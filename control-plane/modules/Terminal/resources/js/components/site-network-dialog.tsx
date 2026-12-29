import { Dialog, Field, Select, SkeletonRows } from '@/components/forest';
import { useJson } from '@/hooks/use-json';
import { useEffect, useState, type ReactNode } from 'react';

interface SiteOptions {
    servers: { id: string; name: string; leader: boolean }[];
    services: string[] | null;
    runtime: string;
}

export interface SiteNetworkContext {
    inContainer: boolean;
    native: boolean;
    server: string | undefined;
    service: string | undefined;
}

export interface SiteNetworkDialogProps {
    siteId: string;
    /** Path under /sites/{id}/ (e.g. net-captures, net-tools). */
    path: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description: (context: Pick<SiteNetworkContext, 'inContainer' | 'native'>) => string;
    children: (context: SiteNetworkContext) => ReactNode;
}

/** Site `⋯` dialog wrapper: picks the server/service of a site and detects whether it runs in a container. */
export function SiteNetworkDialog({ siteId, path, open, onOpenChange, title, description, children }: SiteNetworkDialogProps) {
    const { data, error } = useJson<SiteOptions>(open ? `/sites/${siteId}/${path}` : null);
    const [server, setServer] = useState<string | undefined>(undefined);
    const [service, setService] = useState<string | undefined>(undefined);

    useEffect(() => {
        if (!data) return;
        setServer((current) => current ?? data.servers.find((s) => s.leader)?.id ?? data.servers[0]?.id);
        setService((current) => current ?? data.services?.[0]);
    }, [data]);

    const inContainer = data !== null && ['docker', 'compose'].includes(data.runtime);
    const native = data !== null && !inContainer;

    return (
        <Dialog open={open} onOpenChange={onOpenChange} size="lg" title={title} description={description({ inContainer, native })}>
            {error && <p className="text-danger text-sm">{error}</p>}
            {!data && !error && <SkeletonRows rows={3} />}
            {data && (
                <div className="grid gap-4">
                    {(data.servers.length > 1 || (data.services?.length ?? 0) > 1) && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            {data.servers.length > 1 && (
                                <Field label="Server">
                                    <Select
                                        value={server}
                                        onValueChange={setServer}
                                        options={data.servers.map((s) => ({ value: s.id, label: s.leader ? `${s.name} (leader)` : s.name }))}
                                    />
                                </Field>
                            )}
                            {(data.services?.length ?? 0) > 1 && (
                                <Field label="Service">
                                    <Select
                                        value={service}
                                        onValueChange={setService}
                                        options={(data.services ?? []).map((name) => ({ value: name, label: name }))}
                                    />
                                </Field>
                            )}
                        </div>
                    )}
                    {children({ inContainer, native, server, service })}
                </div>
            )}
        </Dialog>
    );
}
