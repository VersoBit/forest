import { cn } from '@/lib/utils';

/** Three evergreen silhouettes (viewBox 0 0 64 64): center tallest, flanked by two shorter trees. */
const TREES = [
    'M32 6L38 21L34 21L40 34L36 34L42 47L35 47L35 56L29 56L29 47L22 47L28 34L24 34L30 21L26 21Z',
    'M10 14L14 24L12 24L16 34L13 34L18 45L12 45L12 55L8 55L8 45L2 45L7 34L4 34L8 24L6 24Z',
    'M54 14L58 24L56 24L60 34L57 34L62 45L56 45L56 55L52 55L52 45L46 45L51 34L48 34L52 24L50 24Z',
];

/**
 * Forest mark: a grove of three evergreen silhouettes in the accent (`currentColor`, `text-primary` by default).
 * The center tree is tallest and the side trees are slightly shorter, so all three stay legible from 16px up.
 */
export function ForestMark({ className, size = 20 }: { className?: string; size?: number }) {
    return (
        <svg viewBox="0 0 64 64" width={size} height={size} fill="currentColor" className={cn('text-primary shrink-0', className)} aria-hidden>
            {TREES.map((d) => (
                <path key={d} d={d} />
            ))}
        </svg>
    );
}

export function ForestLogo({ className }: { className?: string }) {
    return (
        <span className={cn('text-fg inline-flex items-center gap-2 text-sm font-semibold tracking-tight', className)}>
            <ForestMark />
            Forest
        </span>
    );
}
