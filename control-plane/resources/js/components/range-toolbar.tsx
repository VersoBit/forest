import { IconButton } from '@/components/forest/button';
import { Segmented } from '@/components/forest/segmented';
import { Select } from '@/components/forest/select';
import { RotateCw } from 'lucide-react';

/** Time ranges offered by the telemetry and observability toolbars. */
export const RANGES = ['1h', '6h', '24h', '7d'] as const;
export type Range = (typeof RANGES)[number];

/** Observability's own ranges (Insights' overview and the site observability panel). */
export const OBSERVABILITY_RANGES = ['1h', '24h', '7d'] as const;
export type ObservabilityRange = (typeof OBSERVABILITY_RANGES)[number];

export interface RangeToolbarProps<V extends string> {
    ranges: readonly V[];
    range: V;
    onRangeChange: (range: V) => void;
    /** Optional server picker (hidden with fewer than two servers). */
    servers?: { value: string; label: string }[];
    server?: string;
    onServerChange?: (server: string) => void;
    onRefresh: () => void;
    refreshing?: boolean;
}

/** Server select (optional) + time range segmented control + refresh button. */
export function RangeToolbar<V extends string>({
    ranges,
    range,
    onRangeChange,
    servers,
    server,
    onServerChange,
    onRefresh,
    refreshing = false,
}: RangeToolbarProps<V>) {
    return (
        <div className="flex flex-wrap items-center gap-1">
            {servers && servers.length > 1 && server !== undefined && onServerChange && (
                <Select size="sm" aria-label="Server" className="w-40" value={server} onValueChange={onServerChange} options={servers} />
            )}
            <Segmented label="Time range" value={range} onValueChange={onRangeChange} options={ranges.map((value) => ({ value, label: value }))} />
            <IconButton size="sm" label="Refresh" icon={<RotateCw />} onClick={onRefresh} loading={refreshing} />
        </div>
    );
}
