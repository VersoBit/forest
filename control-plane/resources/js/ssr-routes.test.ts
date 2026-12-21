import { describe, expect, it } from 'vitest';
import { withSsrRoutes } from './ssr-routes';

type RouteConfig = {
    url: string;
    port: null;
    defaults: Record<string, string>;
    routes: Record<string, { uri: string; methods: string[]; bindings?: Record<string, string> }>;
};

const ziggy = (url: string): RouteConfig => ({
    url,
    port: null,
    defaults: {},
    routes: {
        home: { uri: '/', methods: ['GET', 'HEAD'] },
        login: { uri: 'login', methods: ['GET', 'HEAD'] },
        register: { uri: 'register', methods: ['GET', 'HEAD'] },
        'password.request': { uri: 'forgot-password', methods: ['GET', 'HEAD'] },
        'sites.show': { uri: 'sites/{site}', methods: ['GET', 'HEAD'], bindings: { site: 'id' } },
    },
});

const route = (globalThis as unknown as { route: (name: string, params?: unknown, absolute?: boolean) => string }).route;

describe('withSsrRoutes', () => {
    it('strips SSR metadata before rendering and resolves Ziggy routes from it', async () => {
        const page = {
            component: 'Identity/auth/login',
            props: { canResetPassword: true },
            url: '/login',
            version: '1',
            ssr: { ziggy: ziggy('http://localhost') },
        };

        const result = await withSsrRoutes(page, async (inertiaPage: Record<string, unknown>) => {
            expect(inertiaPage).not.toHaveProperty('ssr');
            expect(inertiaPage).toMatchObject({ component: 'Identity/auth/login', props: { canResetPassword: true } });

            return {
                home: route('home'),
                login: route('login', {}, false),
                register: route('register', { invitation: 'invite-1' }),
                site: route('sites.show', { site: { id: 7 } }),
            };
        });

        expect(result).toEqual({
            home: 'http://localhost',
            login: '/login',
            register: 'http://localhost/register?invitation=invite-1',
            site: 'http://localhost/sites/7',
        });
    });

    it('isolates route configuration across concurrent SSR requests', async () => {
        const request = (url: string, delay: number) =>
            withSsrRoutes({ component: 'Home', props: {}, url: '/', ssr: { ziggy: ziggy(url) } }, async () => {
                await new Promise((resolve) => setTimeout(resolve, delay));

                return { home: route('home'), login: route('login') };
            });

        const [first, second] = await Promise.all([request('http://alpha.test', 20), request('http://beta.test', 5)]);

        expect(first).toEqual({ home: 'http://alpha.test', login: 'http://alpha.test/login' });
        expect(second).toEqual({ home: 'http://beta.test', login: 'http://beta.test/login' });
    });

    it('passes pages without SSR metadata through unchanged', async () => {
        const page = { component: 'Home', props: { a: 1 }, url: '/' };
        const result = await withSsrRoutes(page, (inertiaPage: typeof page) => inertiaPage);

        expect(result).toEqual(page);
    });
});
