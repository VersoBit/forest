// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { type ComponentPropsWithoutRef } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { type DatabaseInstance, type InstanceOptions } from '../types';
import { InstanceCard } from './instance-card';

const state = vi.hoisted(() => ({
    submissions: [] as unknown[],
}));

// jsdom strips newlines from single-line inputs; a textarea preserves the pasted multiline value.
vi.mock('@/components/ui/input', () => ({
    Input: (props: ComponentPropsWithoutRef<'textarea'>) => <textarea {...props} />,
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
        router: { post: vi.fn(), put: vi.fn(), delete: vi.fn(), patch: vi.fn() },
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

            return {
                data,
                setData,
                errors: {},
                processing: false,
                transform: (transform: (value: T) => unknown) => {
                    transformRef.current = transform;
                },
                put: vi.fn(() => state.submissions.push(transformRef.current(data))),
                post: vi.fn(),
                delete: vi.fn(),
                reset: vi.fn(),
            };
        },
    };
});

function instance(overrides: Partial<DatabaseInstance> = {}): DatabaseInstance {
    return {
        id: 'instance-1',
        name: 'shop',
        server_id: 'server-1',
        server_name: 'app-1',
        environment_id: null,
        engine: 'postgresql',
        engine_label: 'PostgreSQL',
        kind: 'sql',
        version: '17',
        image: 'postgres:17',
        image_digest: null,
        hostname: 'db-shop',
        port: 5432,
        host_port: 5432,
        published_addresses: ['127.0.0.1'],
        pending_published_addresses: null,
        allowed_sources: ['203.0.113.9'],
        password_overlap_until: null,
        replaced_by: null,
        public_access: true,
        require_tls: true,
        memory_mb: 512,
        cpus: null,
        settings: {},
        pitr_enabled: false,
        restored_from: null,
        volume_id: null,
        tls_expires_at: null,
        status: 'active',
        status_message: null,
        health: 'healthy',
        health_at: null,
        rotating_password: false,
        upgrade_of: null,
        retire_at: null,
        databases_count: 1,
        users_count: 1,
        created_at: '2026-01-01T00:00:00Z',
        managed: null,
        ...overrides,
    };
}

const options: InstanceOptions = {
    privileges: [],
    versions: ['17'],
    drill_servers: [],
    evictions: [],
    persistences: ['rdb'],
    min_memory_mb: 256,
    upgradable: true,
};

function submitAllowedSources(value: string) {
    render(<InstanceCard instance={instance()} options={options} canManage />);

    fireEvent.click(screen.getByRole('button', { name: 'Limits & settings' }));

    const input = screen.getByLabelText('Allowed sources');
    fireEvent.change(input, { target: { value } });

    const form = input.closest('form');

    if (!form) {
        throw new Error('limits form not found');
    }

    fireEvent.submit(form);
}

function lastAllowedSources(): string[] {
    return (state.submissions.at(-1) as { allowed_sources: string[] }).allowed_sources;
}

beforeEach(() => {
    state.submissions.length = 0;
    vi.stubGlobal('ResizeObserver', ResizeObserverStub);
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('InstanceCard allowed_sources parsing', () => {
    const cases: [string, string, string[]][] = [
        ['spaces', '203.0.113.9  198.51.100.7/24', ['203.0.113.9', '198.51.100.7/24']],
        ['newlines and tabs', '203.0.113.9\n198.51.100.7/24\t10.0.0.5/31', ['203.0.113.9', '198.51.100.7/24', '10.0.0.5/31']],
        ['commas', '203.0.113.9, 198.51.100.7/24,10.0.0.5/31', ['203.0.113.9', '198.51.100.7/24', '10.0.0.5/31']],
        ['mixed separators', '203.0.113.9, \n\t198.51.100.7/24  10.0.0.5/31', ['203.0.113.9', '198.51.100.7/24', '10.0.0.5/31']],
        ['a value containing s', '203.0.113.9 is-source', ['203.0.113.9', 'is-source']],
    ];

    it.each(cases)(
        'splits %s-separated sources',
        (_label, input, expected) => {
            submitAllowedSources(input);

            expect(lastAllowedSources()).toEqual(expected);
        },
        15_000,
    );
});
