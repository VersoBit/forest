// @vitest-environment jsdom
import type { SelectProps } from '@/components/forest/select';
import type { ServerHeader } from '@/layouts/server-layout';
import type { ServiceTabProps } from '@/lib/registry';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { type ComponentProps, type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import Create from '../../../../modules/Servers/resources/js/pages/Create';
import Php from '../../../../modules/Servers/resources/js/pages/Tabs/Php';
import type { SiteSettingsData } from '../../../../modules/Sites/resources/js/panel/settings/data';
import { BuildSettings } from '../../../../modules/Sites/resources/js/panel/settings/general';
import { Php86Notice } from './php-86-notice';

vi.mock('@inertiajs/react', async () => {
    const actual = await vi.importActual<typeof import('@inertiajs/react')>('@inertiajs/react');

    return {
        ...actual,
        Head: () => null,
        Link: ({ href, children }: { href: string; children: ReactNode }) => <a href={href}>{children}</a>,
    };
});

vi.mock('@/components/forest/app-shell', () => ({
    AppShell: ({ children }: { children: ReactNode }) => <>{children}</>,
}));

vi.mock('@/layouts/server-layout', () => ({
    default: ({ actions, children }: { actions?: ReactNode; children: ReactNode }) => (
        <>
            {actions}
            {children}
        </>
    ),
}));

vi.mock('@/components/forest/select', async () => {
    const { useFieldControl } = await import('@/components/forest/field');

    return {
        Select: ({ value, onValueChange, options, placeholder = 'Select…', disabled, 'aria-label': ariaLabel, ...props }: SelectProps) => {
            const field = useFieldControl(props);

            return (
                <select
                    {...field}
                    aria-label={ariaLabel}
                    value={value ?? ''}
                    disabled={disabled}
                    onChange={(event) => onValueChange(event.target.value)}
                >
                    {value === undefined && (
                        <option value="" disabled>
                            {placeholder}
                        </option>
                    )}
                    {options.map((option) => (
                        <option key={option.value} value={option.value} disabled={option.disabled}>
                            {typeof option.label === 'string' ? option.label : option.value}
                        </option>
                    ))}
                </select>
            );
        },
    };
});

const site = vi.hoisted(() => ({ data: null as SiteSettingsData | null }));

vi.mock('../../../../modules/Sites/resources/js/panel/settings/data', async () => {
    const actual = await vi.importActual<typeof import('../../../../modules/Sites/resources/js/panel/settings/data')>(
        '../../../../modules/Sites/resources/js/panel/settings/data',
    );

    return {
        ...actual,
        useSiteSettings: () => ({ data: site.data, error: null, reload: vi.fn() }),
    };
});

beforeEach(() => {
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe() {}
            unobserve() {}
            disconnect() {}
        },
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function expectPhp86Notice(visible: boolean) {
    if (!visible) {
        expect(screen.queryByText('PHP 8.6 compatibility')).toBeNull();
        expect(screen.queryByRole('status')).toBeNull();
        return;
    }

    expect(screen.getByText('PHP 8.6 compatibility')).toBeTruthy();
    expect(screen.getByRole('status').textContent).toContain('Octane on PHP 8.6 requires Laravel 13+');
}

describe('Php86Notice', () => {
    it('explains the Laravel and Docker guidance as a non-blocking status', () => {
        render(<Php86Notice />);

        const notice = screen.getByRole('status');
        expect(notice.textContent).toContain('Octane on PHP 8.6 requires Laravel 13+');
        expect(notice.textContent).toContain('Keep Laravel 12 apps on PHP 8.4 or 8.5');
        expect(notice.textContent).toContain('Generated Docker images use prerelease igbinary and Redis extensions');
        expect(screen.queryByRole('alert')).toBeNull();
    });
});

const defaultStack = { php: { runtime: 'frankenphp', versions: ['8.4', '8.5'], default: '8.5' }, node: null };

function createProps(): ComponentProps<typeof Create> {
    return {
        types: [
            {
                value: 'app',
                label: 'Application',
                description: 'PHP and Node.js',
                components: ['php', 'node'],
                defaults: defaultStack,
            },
        ],
        providers: [{ value: 'custom', label: 'Custom server', has_api: false }],
        credentials: [],
        options: {
            php_versions: ['8.4', '8.5', '8.6'],
            php_versions_opt_in: ['8.6'],
            php_runtimes: [{ value: 'frankenphp', label: 'FrankenPHP' }],
            node_versions: [],
        },
        sshKeys: [],
        canManageProviders: false,
        thisMachine: null,
    };
}

describe('Create server PHP 8.6 notice', () => {
    it('keeps the default 8.4/8.5 flow clear and toggles the notice with 8.6', () => {
        render(<Create {...createProps()} />);

        expect(screen.getByRole('checkbox', { name: '8.4' }).getAttribute('aria-checked')).toBe('true');
        expect(screen.getByRole('checkbox', { name: '8.5' }).getAttribute('aria-checked')).toBe('true');
        expectPhp86Notice(false);

        const php86 = screen.getByRole('checkbox', { name: '8.6' });
        fireEvent.click(php86);
        expectPhp86Notice(true);

        fireEvent.click(php86);
        expectPhp86Notice(false);
    });
});

const server: ServerHeader = {
    id: 'server-1',
    name: 'web-1',
    type: 'app',
    type_label: 'App server',
    status: 'active',
    status_message: null,
    provider: 'custom',
    provider_label: 'Custom server',
    region: null,
    ipv4: '203.0.113.10',
    agent: { status: 'online', last_heartbeat_at: null },
};

function renderPhp(options: { server?: ServerHeader; phpOptions?: string[]; canUpdate?: boolean } = {}) {
    return render(
        <Php
            server={options.server ?? server}
            runtime="frankenphp"
            php={[]}
            phpOptions={options.phpOptions ?? ['8.4', '8.5', '8.6']}
            can={{ update: options.canUpdate ?? true }}
        />,
    );
}

describe('Server PHP install PHP 8.6 notice', () => {
    it('leaves 8.4/8.5 selection and deselection clear and toggles with 8.6', () => {
        renderPhp();
        const select = screen.getByLabelText('PHP version to install');

        expectPhp86Notice(false);
        fireEvent.change(select, { target: { value: '8.4' } });
        expectPhp86Notice(false);
        fireEvent.change(select, { target: { value: '8.5' } });
        expectPhp86Notice(false);
        fireEvent.change(select, { target: { value: '8.6' } });
        expectPhp86Notice(true);
        fireEvent.change(select, { target: { value: '8.5' } });
        expectPhp86Notice(false);
    });

    it('hides the notice when install permission, server status or offered versions change', () => {
        const view = renderPhp();
        fireEvent.change(screen.getByLabelText('PHP version to install'), { target: { value: '8.6' } });
        expectPhp86Notice(true);

        view.rerender(<Php server={server} runtime="frankenphp" php={[]} phpOptions={['8.4', '8.5', '8.6']} can={{ update: false }} />);
        expectPhp86Notice(false);

        view.rerender(
            <Php
                server={{ ...server, status: 'provisioning' }}
                runtime="frankenphp"
                php={[]}
                phpOptions={['8.4', '8.5', '8.6']}
                can={{ update: true }}
            />,
        );
        expectPhp86Notice(false);

        view.rerender(<Php server={server} runtime="frankenphp" php={[]} phpOptions={['8.4', '8.5']} can={{ update: true }} />);
        expectPhp86Notice(false);
    });
});

function settingsData(phpVersion: string): SiteSettingsData {
    return {
        site: { id: 'site-1', name: 'Shop', slug: 'shop', status: 'ready' },
        settings: {
            name: 'Shop',
            framework: 'laravel',
            framework_label: 'Laravel',
            is_laravel: true,
            runtime: 'frankenphp',
            build_mode: 'on-server',
            php_version: phpVersion,
            node_version: null,
            source_connection_id: null,
            repository: null,
            branch: null,
            push_to_deploy: false,
            web_directory: null,
            app_port: 8000,
            container_port: null,
            docker_image: null,
            dockerfile: null,
            compose_file: null,
            root_directory: null,
            health_check_path: '/up',
            test_domain_enabled: true,
            test_domain: null,
            unix_user: 'forest',
            isolated: false,
            root_path: '/opt/forest/sites/shop',
            document_root: '/opt/forest/sites/shop/current/public',
            laravel: { scheduler: false, horizon: false, octane: false, maintenance: false, octane_server: null, octane_port: null },
            octane_servers: [],
            shared_paths: [],
            created_at: '2026-01-01T00:00:00Z',
        },
        source: { connection: null, deploy_key: null, error: null },
        targets: [],
        options: {
            frameworks: [
                {
                    value: 'laravel',
                    label: 'Laravel',
                    runtimes: ['frankenphp'],
                    web_directory: 'public',
                    is_php: true,
                    is_laravel: true,
                },
            ],
            runtimes: [
                {
                    value: 'frankenphp',
                    label: 'FrankenPHP',
                    is_php: true,
                    proxies: false,
                    container: false,
                    build_modes: ['on-server'],
                },
            ],
            build_modes: [{ value: 'on-server', label: 'On server' }],
            servers: [],
            connections: [],
            php_versions: ['8.4', '8.5', '8.6'],
            node_versions: [],
            test_domain: null,
            on_server_min_memory_bytes: 2_000_000_000,
        },
        warnings: [],
        can: { update: true, delete: true, run_commands: true },
        config: null,
    };
}

const ctx = { refresh: vi.fn() } as unknown as ServiceTabProps['ctx'];

function renderBuildSettings(phpVersion: string) {
    site.data = settingsData(phpVersion);

    return render(<BuildSettings ctx={ctx} />);
}

describe('Site build PHP 8.6 notice', () => {
    it.each(['8.4', '8.5'])('leaves saved PHP %s without a notice', (version) => {
        renderBuildSettings(version);

        expect((screen.getByLabelText('PHP version') as HTMLSelectElement).value).toBe(version);
        expectPhp86Notice(false);
    });

    it('shows the notice when the draft PHP version changes to 8.6 and hides it when changed away', () => {
        renderBuildSettings('8.4');
        const select = screen.getByLabelText('PHP version');

        expectPhp86Notice(false);
        fireEvent.change(select, { target: { value: '8.6' } });
        expectPhp86Notice(true);
        fireEvent.change(select, { target: { value: '8.5' } });
        expectPhp86Notice(false);
        fireEvent.change(select, { target: { value: '8.4' } });
        expectPhp86Notice(false);
    });

    it('shows the notice for a saved site already on PHP 8.6', () => {
        renderBuildSettings('8.6');

        expectPhp86Notice(true);
    });
});
