// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { act, type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { type ServerRecovery as Recovery, type RecoveryPlan } from '../types';
import ServerRecovery from './ServerRecovery';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const mocks = vi.hoisted(() => ({
    router: {
        post: vi.fn(),
        reload: vi.fn(),
    },
    toast: {
        success: vi.fn(),
        error: vi.fn(),
    },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href, className }: { children?: ReactNode; href?: string; className?: string }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
    router: mocks.router,
}));

vi.mock('@/components/forest', () => ({
    AppShell: ({ children }: { children?: ReactNode }) => <div>{children}</div>,
    Button: ({
        children,
        onClick,
        disabled,
        type,
    }: {
        children?: ReactNode;
        onClick?: () => void;
        disabled?: boolean;
        type?: 'button' | 'submit';
    }) => (
        <button type={type} onClick={onClick} disabled={disabled}>
            {children}
        </button>
    ),
    Callout: ({ title, children }: { title?: ReactNode; children?: ReactNode }) => (
        <div>
            {title}
            {children}
        </div>
    ),
    ConfirmDestructive: ({
        open,
        onConfirm,
        confirmText,
        confirmLabel,
    }: {
        open: boolean;
        onConfirm: (confirm: string) => void;
        confirmText: string;
        confirmLabel?: string;
    }) => (open ? <button onClick={() => onConfirm(confirmText)}>{confirmLabel ?? 'Confirm'}</button> : null),
    PageHeader: ({ title, description }: { title?: ReactNode; description?: ReactNode }) => (
        <header>
            <h1>{title}</h1>
            {description && <p>{description}</p>}
        </header>
    ),
    Section: ({ title, description, aside, children }: { title?: ReactNode; description?: ReactNode; aside?: ReactNode; children?: ReactNode }) => (
        <section>
            <h2>{title}</h2>
            {description && <p>{description}</p>}
            {aside}
            {children}
        </section>
    ),
    Select: ({
        value,
        onValueChange,
        options,
        placeholder,
        'aria-label': ariaLabel,
    }: {
        value?: string;
        onValueChange: (value: string) => void;
        options: { value: string; label: ReactNode }[];
        placeholder?: string;
        'aria-label'?: string;
    }) => (
        <select aria-label={ariaLabel} value={value ?? ''} onChange={(event) => onValueChange(event.target.value)}>
            <option value="">{placeholder}</option>
            {options.map((option) => (
                <option key={option.value} value={option.value}>
                    {typeof option.label === 'string' ? option.label : option.value}
                </option>
            ))}
        </select>
    ),
    StatusBadge: ({ status, label }: { status: string; label?: string }) => <span>{label ?? status}</span>,
    Tag: ({ children }: { children?: ReactNode }) => <span>{children}</span>,
    toast: mocks.toast,
}));

const server = { id: 'lost', name: 'lost-1', ipv4: '203.0.113.1', status: 'active' };

const candidates = [
    { id: 'A', name: 'Server A', status: 'active', status_label: 'Active', ipv4: '198.51.100.1', docker: true },
    { id: 'B', name: 'Server B', status: 'active', status_label: 'Active', ipv4: '198.51.100.2', docker: true },
    { id: 'C', name: 'Server C', status: 'active', status_label: 'Active', ipv4: '198.51.100.3', docker: true },
];

function planFor(id: string, name: string): RecoveryPlan {
    return {
        lost: { id: 'lost', name: 'lost-1', ipv4: '203.0.113.1', ipv6: null, status: 'active' },
        target: { id, name, ipv4: '198.51.100.1', ipv6: null, status: 'active' },
        problems: [],
        blocking: [],
        sites: [],
        databases: [],
        volumes: [],
        domains: [],
    };
}

function recoveryFor(status: Recovery['status'], id = 'rec-1'): Recovery {
    return {
        id,
        lost_server: { id: 'lost', name: 'lost-1' },
        target_server: { id: 'A', name: 'Server A' },
        status,
        current_step: status === 'running' ? 'replacement' : null,
        steps: [
            {
                key: 'replacement',
                title: 'Replacement server',
                status,
                message: null,
                items: [{ id: 'A', label: 'Server A', state: status, message: null }],
            },
        ],
        plan: planFor('A', 'Server A'),
        created_at: '2026-10-10T12:00:00Z',
        finished_at: status === 'running' ? null : '2026-10-10T12:05:00Z',
    };
}

function reply(body: unknown, status = 200): Promise<Response> {
    return Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
}

beforeEach(() => {
    mocks.router.post.mockReset();
    mocks.router.reload.mockReset();
    mocks.toast.success.mockReset();
    mocks.toast.error.mockReset();
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('server recovery plan and polling regressions (BC-156)', () => {
    it('clears a stale plan on target change and on plan errors', async () => {
        let resolveC: ((response: Response) => void) | undefined;
        const fetchMock = vi.fn((url: string, init?: RequestInit) => {
            if (url !== '/servers/lost/recovery/plan') throw new Error(`unexpected fetch ${url}`);
            const body = JSON.parse(String(init?.body)) as { target_server_id: string };

            if (body.target_server_id === 'A') return reply({ data: planFor('A', 'Server A') });
            if (body.target_server_id === 'B') return Promise.reject(new Error('Could not plan'));
            if (body.target_server_id === 'C') {
                return new Promise<Response>((resolve) => {
                    resolveC = resolve;
                });
            }

            throw new Error(`unexpected target ${body.target_server_id}`);
        });
        vi.stubGlobal('fetch', fetchMock);

        render(<ServerRecovery server={server} candidates={candidates} recovery={null} />);
        const select = screen.getByRole('combobox', { name: 'Replacement server' });

        fireEvent.change(select, { target: { value: 'A' } });
        expect(await screen.findByRole('button', { name: 'Recover onto Server A' })).toBeTruthy();

        // Switching targets removes the old plan at once, while the new one is still loading.
        fireEvent.change(select, { target: { value: 'C' } });
        expect(screen.queryByRole('button', { name: /Recover onto/ })).toBeNull();

        await act(async () => {
            resolveC?.(
                new Response(JSON.stringify({ data: planFor('C', 'Server C') }), { status: 200, headers: { 'Content-Type': 'application/json' } }),
            );
        });
        expect(await screen.findByRole('button', { name: 'Recover onto Server C' })).toBeTruthy();

        // A failed plan clears the previous one too: no stale target can be started.
        fireEvent.change(select, { target: { value: 'B' } });
        await waitFor(() => expect(mocks.toast.error).toHaveBeenCalledWith('Could not plan the recovery', 'Could not plan'));
        expect(screen.queryByRole('button', { name: /Recover onto/ })).toBeNull();
        expect(mocks.router.post).not.toHaveBeenCalled();
    });

    it('reloads the recovery page and stops polling when the status settles', async () => {
        vi.useFakeTimers();
        const running = recoveryFor('running', 'rec-poll');
        const succeeded = recoveryFor('succeeded', 'rec-poll');
        let live = running;
        let recoveryFetches = 0;
        const fetchMock = vi.fn((url: string) => {
            if (url !== '/recoveries/rec-poll') throw new Error(`unexpected fetch ${url}`);
            recoveryFetches += 1;

            return reply({ data: live });
        });
        vi.stubGlobal('fetch', fetchMock);

        const { rerender } = render(<ServerRecovery server={server} candidates={candidates} recovery={running} />);
        await act(async () => {
            await Promise.resolve();
            await Promise.resolve();
            await Promise.resolve();
        });
        expect(recoveryFetches).toBe(1);
        expect(mocks.router.reload).not.toHaveBeenCalled();

        live = succeeded;
        await act(async () => {
            vi.advanceTimersByTime(5000);
        });
        await act(async () => {
            await Promise.resolve();
            await Promise.resolve();
            await Promise.resolve();
        });
        expect(mocks.router.reload).toHaveBeenCalledWith({ only: ['recovery'] });

        // The Inertia reload brings the settled recovery prop: polling is switched off.
        rerender(<ServerRecovery server={server} candidates={candidates} recovery={succeeded} />);
        const settledFetches = recoveryFetches;
        await act(async () => {
            vi.advanceTimersByTime(15_000);
        });
        await act(async () => {
            await Promise.resolve();
            await Promise.resolve();
        });
        expect(recoveryFetches).toBe(settledFetches);
    });

    it('ignores an out-of-order plan response when the target changes quickly', async () => {
        let resolveA: ((response: Response) => void) | undefined;
        let signalA: AbortSignal | undefined;
        const fetchMock = vi.fn((url: string, init?: RequestInit) => {
            if (url !== '/servers/lost/recovery/plan') throw new Error(`unexpected fetch ${url}`);
            const body = JSON.parse(String(init?.body)) as { target_server_id: string };

            if (body.target_server_id === 'A') {
                signalA = init?.signal ?? undefined;
                return new Promise<Response>((resolve) => {
                    resolveA = resolve;
                });
            }
            if (body.target_server_id === 'B') return reply({ data: planFor('B', 'Server B') });

            throw new Error(`unexpected target ${body.target_server_id}`);
        });
        vi.stubGlobal('fetch', fetchMock);

        render(<ServerRecovery server={server} candidates={candidates} recovery={null} />);
        const select = screen.getByRole('combobox', { name: 'Replacement server' });

        fireEvent.change(select, { target: { value: 'A' } });
        expect(signalA?.aborted).toBe(false);

        fireEvent.change(select, { target: { value: 'B' } });
        expect(signalA?.aborted).toBe(true);
        expect(await screen.findByRole('button', { name: 'Recover onto Server B' })).toBeTruthy();

        await act(async () => {
            resolveA?.(
                new Response(JSON.stringify({ data: planFor('A', 'Server A') }), { status: 200, headers: { 'Content-Type': 'application/json' } }),
            );
        });
        expect(screen.getByRole('button', { name: 'Recover onto Server B' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Recover onto Server A' })).toBeNull();
    });

    it('renders pre-populated skipped and manual items on pending steps immediately', () => {
        const recovery: Recovery = {
            ...recoveryFor('running', 'rec-pending-items'),
            current_step: 'databases',
            steps: [
                {
                    key: 'databases',
                    title: 'Databases',
                    status: 'running',
                    message: null,
                    items: [],
                },
                {
                    key: 'volumes',
                    title: 'Volumes',
                    status: 'pending',
                    message: null,
                    items: [
                        { id: 'vol-1', label: 'uploads', state: 'skipped', message: 'No backup: it starts empty.' },
                        { id: 'vol-2', label: 'media', state: 'manual', message: 'Your turn to restore with your own key.' },
                    ],
                },
            ],
        };

        render(<ServerRecovery server={server} candidates={candidates} recovery={recovery} />);

        expect(screen.getByText('No backup: it starts empty.')).toBeTruthy();
        expect(screen.getByText('Your turn to restore with your own key.')).toBeTruthy();
    });
});
