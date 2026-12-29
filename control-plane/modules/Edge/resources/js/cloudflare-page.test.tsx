// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { type ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import Cloudflare from './pages/Cloudflare';

const page = vi.hoisted(() => ({ errors: {} as Record<string, string> }));
const router = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    router,
    useForm: (data: Record<string, string>) => ({ data, errors: {}, processing: false, setData: vi.fn(), post: vi.fn(), reset: vi.fn() }),
    usePage: () => ({ props: { errors: page.errors } }),
}));
vi.mock('@/layouts/settings/layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));

afterEach(() => {
    cleanup();
    page.errors = {};
    vi.clearAllMocks();
});

const connection = (id: string, name = id) => ({ id, name, verified_at: null, error: null, zones: [] });

const props = {
    connections: [{ id: 'c'.repeat(26), name: 'Cloudflare', verified_at: null, error: null, zones: [] }],
    zones: [],
    servers: [{ id: 's'.repeat(26), name: 'web-1', ipv4: '203.0.113.10', lock: null, tunnel: null }],
    can: { manage: true },
};

describe('Cloudflare settings', () => {
    it('shows why routing a server through a tunnel failed', () => {
        page.errors = { server: 'Cloudflare: Authentication error (the token needs Account → Cloudflare Tunnel → Edit)' };
        render(<Cloudflare {...props} />);

        expect(screen.getByRole('alert').textContent).toContain('the token needs Account → Cloudflare Tunnel → Edit');
    });

    it('shows connection_id validation errors alongside server errors', () => {
        page.errors = { server: 'Cloudflare: tunnel failed', connection_id: 'Pick another Cloudflare connection.' };
        render(<Cloudflare {...props} />);

        expect(screen.getAllByRole('alert').map((node) => node.textContent)).toEqual([
            'Cloudflare: tunnel failed',
            'Pick another Cloudflare connection.',
        ]);
    });

    it('shows no error when tunnel actions succeed', () => {
        render(<Cloudflare {...props} />);

        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('routes through the first connection once one becomes available', () => {
        const { rerender } = render(<Cloudflare {...props} connections={[]} />);

        expect(screen.queryByRole('button', { name: 'Route through a tunnel' })).toBeNull();

        rerender(<Cloudflare {...props} connections={[connection('conn-1')]} />);
        fireEvent.click(screen.getByRole('button', { name: 'Route through a tunnel' }));

        expect(router.post).toHaveBeenCalledWith(
            '/settings/cloudflare/tunnels',
            { server_id: props.servers[0].id, connection_id: 'conn-1' },
            { preserveScroll: true },
        );
    });

    it('falls back to a surviving connection when the selected one is removed', () => {
        const first = connection('conn-1', 'Primary');
        const second = connection('conn-2', 'Secondary');
        const { rerender } = render(<Cloudflare {...props} connections={[first, second]} />);

        fireEvent.change(screen.getByRole('combobox'), { target: { value: 'conn-2' } });
        rerender(<Cloudflare {...props} connections={[first]} />);
        fireEvent.click(screen.getByRole('button', { name: 'Route through a tunnel' }));

        expect(router.post).toHaveBeenCalledWith(
            '/settings/cloudflare/tunnels',
            { server_id: props.servers[0].id, connection_id: 'conn-1' },
            { preserveScroll: true },
        );
    });
});
