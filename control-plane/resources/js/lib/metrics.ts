import { type MetricPoint } from '@/components/forest/metric-chart';

/** A Prometheus/telemetry query result series. */
export interface MetricSeriesDto {
    labels: Record<string, string>;
    points: [number, number | null][];
}

/** How the series of one chart key fold into one value per timestamp (several servers, workloads or limits). */
export type MetricReduce = 'sum' | 'max';

/**
 * Merges query results into chart points by timestamp: each entry of `sources` becomes one key, its series folded
 * with `reduce[key]` (default sum). A timestamp where a source has no value leaves that key unset.
 */
export function combine(sources: Record<string, MetricSeriesDto[] | undefined>, reduce: Partial<Record<string, MetricReduce>> = {}): MetricPoint[] {
    const byTime = new Map<number, MetricPoint>();

    Object.entries(sources).forEach(([key, series]) => {
        const fold = reduce[key] ?? 'sum';

        (series ?? []).forEach((item) => {
            item.points.forEach(([t, value]) => {
                const point = byTime.get(t) ?? { t };
                byTime.set(t, point);
                if (value === null) return;
                const current = point[key];
                point[key] = typeof current !== 'number' ? value : fold === 'max' ? Math.max(current, value) : current + value;
            });
        });
    });

    return [...byTime.values()].sort((a, b) => Number(a.t) - Number(b.t));
}

/**
 * Chart points: one key per value of `label` (each key's series summed), ordered by time. A missing label is `value`.
 * Unbounded and alphabetically sorted (Databases' `splitBy` limits and folds the rest into `other`).
 */
export function pointsBy(series: MetricSeriesDto[] | undefined, label?: string): { points: MetricPoint[]; keys: string[] } {
    const byTime = new Map<number, MetricPoint>();
    const keys = new Set<string>();

    (series ?? []).forEach((item) => {
        const key = (label ? item.labels[label] : undefined) ?? 'value';
        keys.add(key);
        item.points.forEach(([t, value]) => {
            const point = byTime.get(t) ?? { t };
            byTime.set(t, point);
            if (value === null) return;
            const current = point[key];
            point[key] = typeof current === 'number' ? current + value : value;
        });
    });

    return { points: [...byTime.values()].sort((a, b) => Number(a.t) - Number(b.t)), keys: [...keys].sort() };
}

/** Several single-series charts (p50, p95, ...) as one chart's points, keyed by the chart name. */
export function mergeCharts(charts: Record<string, MetricSeriesDto[] | undefined>): MetricPoint[] {
    return combine(charts);
}

/** Per-direction series (receive/transmit, read/write) as chart points keyed by label, with capitalized labels. */
export function mergeSeries(series: MetricSeriesDto[] | undefined, label: string): { data: MetricPoint[]; keys: { key: string; label: string }[] } {
    const { points, keys } = pointsBy(series, label);

    return { data: points, keys: keys.map((key) => ({ key, label: key.charAt(0).toUpperCase() + key.slice(1) })) };
}

export function hasValues(series: MetricSeriesDto[] | undefined): boolean {
    return (series ?? []).some((item) => item.points.some(([, value]) => value !== null));
}

/** The last value of a key (null when it has none). */
export function latest(points: MetricPoint[], key = 'value'): number | null {
    for (let index = points.length - 1; index >= 0; index--) {
        const value = points[index][key];
        if (typeof value === 'number') return value;
    }

    return null;
}
