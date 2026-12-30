import { Button, StatusBadge, toast } from '@/components/forest';
import { errorMessage, requestJson } from '@/lib/http';
import { RotateCw } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { type ItemState, type RecoveryStep } from '../types';

export const ITEM_STATUS: Record<ItemState, string> = {
    pending: 'pending',
    running: 'running',
    succeeded: 'succeeded',
    skipped: 'skipped',
    manual: 'needs-attention',
    failed: 'failed',
};

export const ITEM_LABEL: Partial<Record<ItemState, string>> = { manual: 'Your turn' };

export interface RecoveryCandidate {
    name: string;
    ipv4: string | null;
    status: string;
    status_label: string;
}

export const candidateLabel = (candidate: RecoveryCandidate) =>
    `${candidate.name}${candidate.ipv4 ? ` (${candidate.ipv4})` : ''}${candidate.status !== 'active' ? ` · ${candidate.status_label}` : ''}`;

/**
 * POST a dry-run plan whenever the target (or another plan input) changes. A new target clears the previous plan
 * immediately, aborts its request and ignores any response that arrives out of order; a failed request leaves no plan.
 */
export function useDryRunPlan<T>({ url, payload, errorTitle }: { url: string | null; payload: Record<string, unknown> | null; errorTitle: string }): {
    plan: T | null;
    planning: boolean;
} {
    const payloadKey = payload === null ? null : JSON.stringify(payload);
    const requestKey = url !== null && payloadKey !== null ? `${url}\n${payloadKey}` : null;
    const [result, setResult] = useState<{ key: string; plan: T } | null>(null);
    const [pendingKey, setPendingKey] = useState<string | null>(null);
    const sequence = useRef(0);

    useEffect(() => {
        const current = ++sequence.current;

        if (url === null || payloadKey === null) {
            setPendingKey(null);
            return;
        }

        const key = `${url}\n${payloadKey}`;
        const controller = new AbortController();
        setPendingKey(key);
        setResult(null);

        requestJson<{ data: T }>(url, 'POST', JSON.parse(payloadKey), { signal: controller.signal })
            .then((response) => {
                if (controller.signal.aborted || current !== sequence.current) return;
                setResult({ key, plan: response.data });
            })
            .catch((e) => {
                if (controller.signal.aborted || current !== sequence.current) return;
                setResult(null);
                toast.error(errorTitle, errorMessage(e));
            })
            .finally(() => {
                if (controller.signal.aborted || current !== sequence.current) return;
                setPendingKey((pending) => (pending === key ? null : pending));
            });

        return () => controller.abort();
    }, [url, payloadKey, errorTitle]);

    const plan = result !== null && result.key === requestKey ? result.plan : null;
    const planning = requestKey !== null && pendingKey === requestKey;

    return { plan, planning };
}

/** Shared step/item progress list: retry a failed step, show each item's state and message. */
export function RecoverySteps({
    steps,
    onRetry,
    showPendingItems = false,
}: {
    steps: RecoveryStep[];
    onRetry: (step: string) => void;
    showPendingItems?: boolean;
}) {
    return (
        <ol className="grid gap-3">
            {steps.map((step) => (
                <li key={step.key} className="grid gap-1.5">
                    <div className="flex items-center gap-2 text-sm">
                        <StatusBadge status={step.status} />
                        <span className="text-fg font-medium">{step.title}</span>
                        {step.status === 'failed' && (
                            <Button size="sm" className="ml-auto" icon={<RotateCw />} onClick={() => onRetry(step.key)}>
                                Retry
                            </Button>
                        )}
                    </div>
                    {step.items.length > 0 && (showPendingItems || step.status !== 'pending') && (
                        <ul className="border-border ml-2 grid gap-1 border-l pl-4 text-sm">
                            {step.items.map((item) => (
                                <li key={item.id} className="flex flex-wrap items-baseline gap-2">
                                    <StatusBadge status={ITEM_STATUS[item.state]} label={ITEM_LABEL[item.state]} />
                                    <span className="text-fg">{item.label}</span>
                                    {item.message && <span className="text-fg-muted">{item.message}</span>}
                                </li>
                            ))}
                        </ul>
                    )}
                </li>
            ))}
        </ol>
    );
}
