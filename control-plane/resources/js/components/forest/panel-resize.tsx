import { cn } from '@/lib/utils';
import { useCallback, useState } from 'react';

/** Remembered width of the panel (px) under `forest:panel-width:<key>`, at least `minWidth`. */
export function storedPanelWidth(key: string | undefined, minWidth: number): number | null {
    if (!key || typeof window === 'undefined') return null;
    try {
        const value = Number(window.localStorage.getItem(`forest:panel-width:${key}`));

        return Number.isFinite(value) && value >= minWidth ? value : null;
    } catch {
        return null;
    }
}

/** Panel width state with localStorage persistence for `resizeKey`. */
export function usePanelWidth(resizeKey: string | undefined, minWidth: number, enabled = true) {
    const [width, setWidth] = useState<number | null>(() => (enabled ? storedPanelWidth(resizeKey, minWidth) : null));
    const persistWidth = useCallback(() => {
        if (!resizeKey) return;
        setWidth((current) => {
            try {
                if (current) window.localStorage.setItem(`forest:panel-width:${resizeKey}`, String(Math.round(current)));
            } catch {
                // Storage unavailable: the width is just not remembered.
            }

            return current;
        });
    }, [resizeKey]);

    return { width, setWidth, persistWidth };
}

export interface ResizeHandleProps {
    onResize: (width: number) => void;
    onDone: () => void;
    minWidth: number;
    /** Space kept from the dragged edge (lg:right-3 → 12, lg:right-2 → 8). */
    edgeMargin: number;
    /** Maximum width kept from the drag edge (leaves space on the left; 120 vs 80). */
    maxMargin: number;
    /** Vertical inset and stacking class (`inset-y-4 z-40` vs `inset-y-3 z-10`). */
    className: string;
}

/** Left-edge drag handle of a panel; reports the new width (px) while dragging and once more on release. */
export function ResizeHandle({ onResize, onDone, minWidth, edgeMargin, maxMargin, className }: ResizeHandleProps) {
    return (
        <div
            role="separator"
            aria-orientation="vertical"
            aria-label="Resize panel"
            className={cn('hover:bg-primary/40 absolute -left-1 hidden w-2 cursor-col-resize rounded-full transition-colors lg:block', className)}
            onPointerDown={(event) => {
                event.preventDefault();
                const target = event.currentTarget;
                target.setPointerCapture(event.pointerId);
                const move = (e: PointerEvent) =>
                    onResize(Math.min(Math.max(window.innerWidth - e.clientX - edgeMargin, minWidth), window.innerWidth - maxMargin));
                const up = () => {
                    target.removeEventListener('pointermove', move);
                    target.removeEventListener('pointerup', up);
                    onDone();
                };
                target.addEventListener('pointermove', move);
                target.addEventListener('pointerup', up);
            }}
        />
    );
}
