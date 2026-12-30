import { type ClassValue, clsx } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

// Teach tailwind-merge the Forest-only theme keys so `text-2xs` is a font size (not a color) and `shadow-panel` a shadow.
const twMerge = extendTailwindMerge({
    extend: {
        theme: {
            text: ['2xs'],
            shadow: ['panel'],
        },
    },
});

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

/** Binary size for people: 1536 → "1.5 KB", -2048 → "-2.0 KB", null → "—". */
export function formatBytes(bytes: number | null | undefined, options?: { decimals?: number }): string {
    if (bytes === null || bytes === undefined) {
        return '—';
    }

    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let value = bytes;
    let unit = 0;

    while (Math.abs(value) >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }

    const decimals = unit === 0 ? 0 : (options?.decimals ?? (Math.abs(value) >= 10 ? 0 : 1));

    return `${value.toFixed(decimals)} ${units[unit]}`;
}

/** Duration in milliseconds: 0.5 → "0.5 ms", 2500 → "2.50 s", 90000 → "1.5 min", null → "—". */
export function formatMs(ms: number | null | undefined): string {
    if (ms === null || ms === undefined || Number.isNaN(ms)) return '—';
    if (ms >= 60_000) return `${(ms / 60_000).toFixed(1)} min`;
    if (ms >= 1000) return `${(ms / 1000).toFixed(ms >= 10_000 ? 0 : 2)} s`;

    return `${ms.toFixed(ms >= 100 ? 0 : 1)} ms`;
}

/** Rate value: 4200 → "4.2k" (compact) or "4200" (plain, e.g. when the chart axis compacts itself). */
export function formatRate(value: number, compact = true): string {
    if (compact && value >= 1000) return `${(value / 1000).toFixed(1)}k`;

    return value >= 100 ? value.toFixed(0) : value >= 1 ? value.toFixed(1) : value.toFixed(2);
}

const COMPACT_COUNT = new Intl.NumberFormat('en', { notation: 'compact', maximumFractionDigits: 1 });
const STANDARD_COUNT = new Intl.NumberFormat('en', { maximumFractionDigits: 1 });

/** Count: "1234" or "1.2K" from `compactAt` up. */
export function formatCount(value: number, compactAt = 10_000): string {
    return (value >= compactAt ? COMPACT_COUNT : STANDARD_COUNT).format(value);
}

/** The Forest slug a name becomes (accent-stripped, dash-separated, length-capped, fallback when empty). */
export function slugify(value: string, { maxLength = 64, fallback = '' }: { maxLength?: number; fallback?: string } = {}): string {
    return (
        value
            .toLowerCase()
            .normalize('NFKD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '')
            .slice(0, maxLength) || fallback
    );
}
