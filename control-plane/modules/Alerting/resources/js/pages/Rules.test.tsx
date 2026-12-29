// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { type AlertTypeOption, type RuleRow } from '../types';
import Rules from './Rules';

const state = vi.hoisted(() => ({
    submissions: [] as unknown[],
    route: vi.fn((name: string, params?: unknown) => `${name}:${JSON.stringify(params ?? null)}`),
}));

class ResizeObserverStub {
    observe() {
        return undefined;
    }

    unobserve() {
        return undefined;
    }

    disconnect() {
        return undefined;
    }
}

vi.mock('@inertiajs/react', async () => {
    const { useRef, useState } = await vi.importActual<typeof import('react')>('react');

    return {
        Link: ({ children, ...props }: { children?: ReactNode; [key: string]: unknown }) => <a {...props}>{children}</a>,
        router: { put: vi.fn(), post: vi.fn(), delete: vi.fn(), patch: vi.fn() },
        useForm: <T extends object>(initial: T) => {
            const [data, setDataState] = useState<T>(initial);
            const transformRef = useRef<(value: T) => unknown>((value) => value);
            const setData = (keyOrData: string | T, value?: unknown) => {
                if (typeof keyOrData === 'string') {
                    setDataState((previous) => ({ ...previous, [keyOrData]: value }));
                } else {
                    setDataState(keyOrData);
                }
            };
            const submit = () => state.submissions.push(transformRef.current(data));

            return {
                data,
                setData,
                errors: {},
                processing: false,
                clearErrors: vi.fn(),
                transform: (transform: (value: T) => unknown) => {
                    transformRef.current = transform;
                },
                post: vi.fn(submit),
                put: vi.fn(submit),
                reset: vi.fn(),
            };
        },
    };
});

vi.mock('@/layouts/settings/layout', () => ({
    default: ({ children, actions }: { children?: ReactNode; actions?: ReactNode }) => (
        <div>
            {actions}
            {children}
        </div>
    ),
}));

const alertTypes: AlertTypeOption[] = [
    { type: 'databases.backup_failed', label: 'Backup failed', group: 'Databases', severity: 'critical', fix: null },
    { type: 'databases.restore_failed', label: 'Restore failed', group: 'Databases', severity: 'critical', fix: null },
    { type: 'pitr.lag', label: 'PITR lag', group: 'Databases', severity: 'warning', fix: null },
    { type: 'pitr.gap', label: 'PITR gap', group: 'Databases', severity: 'warning', fix: null },
    { type: 'servers.down', label: 'Server down', group: 'Servers', severity: 'critical', fix: null },
    { type: 'servers.disk', label: 'Disk almost full', group: 'Servers', severity: 'warning', fix: null },
];

const baseProps = {
    rules: [] as RuleRow[],
    channels: [],
    hasChannel: true,
    defaultChannel: 'Ops',
    packAreas: [{ key: 'area:databases', group: 'Databases', patterns: ['databases.*', 'pitr.*'] }],
    alertTypes,
    severities: [
        { value: 'info' as const, label: 'Info' },
        { value: 'warning' as const, label: 'Warning' },
        { value: 'critical' as const, label: 'Critical' },
    ],
    timezones: ['UTC'],
    can: { manage: true },
};

function packRule(eventTypes: string[]): RuleRow {
    return {
        id: 'rule-databases',
        pack_key: 'area:databases',
        name: 'Databases',
        enabled: true,
        event_types: eventTypes,
        min_severity: 'warning',
        quiet_hours: null,
        rate_limit_per_hour: null,
        channels: [],
    };
}

const ownRule: RuleRow = {
    id: 'rule-own',
    pack_key: null,
    name: 'Own rule',
    enabled: true,
    event_types: [],
    min_severity: 'warning',
    quiet_hours: null,
    rate_limit_per_hour: null,
    channels: [],
};

function openPackRule(eventTypes: string[]) {
    render(<Rules {...baseProps} rules={[packRule(eventTypes)]} />);
    fireEvent.click(screen.getByRole('button', { name: 'Edit default Databases rule' }));
}

function submitRule() {
    const form = document.getElementById('rule-form');

    if (!form) {
        throw new Error('rule form not found');
    }

    fireEvent.submit(form);
}

function lastEventTypes(): string[] {
    return (state.submissions.at(-1) as { event_types: string[] }).event_types;
}

beforeEach(() => {
    state.submissions.length = 0;
    state.route.mockClear();
    vi.stubGlobal('route', state.route);
    vi.stubGlobal('ResizeObserver', ResizeObserverStub);
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('alert rule event group checkboxes', () => {
    it('selects every prefix wildcard in a multi-prefix group and drops individual picks', () => {
        openPackRule(['servers.down', 'databases.backup_failed', 'pitr.lag']);

        const allDatabases = screen.getByRole('checkbox', { name: 'All Databases' });
        expect(allDatabases.getAttribute('aria-checked')).toBe('false');

        fireEvent.click(allDatabases);

        expect(screen.getByRole('checkbox', { name: 'All Databases' }).getAttribute('aria-checked')).toBe('true');
        expect(screen.queryByRole('checkbox', { name: 'Backup failed' })).toBeNull();

        submitRule();

        expect(lastEventTypes()).toEqual(['servers.down', 'databases.*', 'pitr.*']);
    }, 15_000);

    it('unchecks a multi-prefix group without stranding any wildcard', () => {
        openPackRule(['databases.*', 'pitr.*']);

        expect(screen.getByRole('checkbox', { name: 'All Databases' }).getAttribute('aria-checked')).toBe('true');

        fireEvent.click(screen.getByRole('checkbox', { name: 'All Databases' }));

        expect(screen.getByRole('checkbox', { name: 'All Databases' }).getAttribute('aria-checked')).toBe('false');
        submitRule();

        expect(lastEventTypes()).toEqual([]);
    }, 15_000);

    it('shows a partially selected multi-prefix group as indeterminate and toggles its prefixes on', () => {
        openPackRule(['databases.*']);

        const allDatabases = screen.getByRole('checkbox', { name: 'All Databases' });
        expect(allDatabases.getAttribute('aria-checked')).toBe('mixed');
        expect(screen.getByRole('checkbox', { name: 'Backup failed' }).getAttribute('aria-checked')).toBe('true');

        fireEvent.click(allDatabases);

        expect(screen.getByRole('checkbox', { name: 'All Databases' }).getAttribute('aria-checked')).toBe('true');
        submitRule();

        expect(lastEventTypes()).toEqual(['databases.*', 'pitr.*']);
    }, 15_000);

    it('expands an active prefix wildcard when one individual event is unchecked', () => {
        openPackRule(['databases.*']);

        fireEvent.click(screen.getByRole('checkbox', { name: 'Backup failed' }));

        expect(screen.getByRole('checkbox', { name: 'Backup failed' }).getAttribute('aria-checked')).toBe('false');
        expect(screen.getByRole('checkbox', { name: 'Restore failed' }).getAttribute('aria-checked')).toBe('true');
        submitRule();

        expect(lastEventTypes()).toEqual(['databases.restore_failed']);
    }, 15_000);

    it('keeps single-prefix groups working', () => {
        render(<Rules {...baseProps} rules={[ownRule]} />);

        fireEvent.click(screen.getByRole('button', { name: 'Add rule' }));

        const allServers = screen.getByRole('checkbox', { name: 'All Servers' });
        expect(allServers.getAttribute('aria-checked')).toBe('false');

        fireEvent.click(allServers);
        expect(screen.getByRole('checkbox', { name: 'All Servers' }).getAttribute('aria-checked')).toBe('true');
        expect(screen.queryByRole('checkbox', { name: 'Server down' })).toBeNull();
        submitRule();
        expect(lastEventTypes()).toEqual(['servers.*']);

        fireEvent.click(screen.getByRole('checkbox', { name: 'All Servers' }));
        expect(screen.getByRole('checkbox', { name: 'All Servers' }).getAttribute('aria-checked')).toBe('false');
        submitRule();
        expect(lastEventTypes()).toEqual([]);
    }, 15_000);
});
