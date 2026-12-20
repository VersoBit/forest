import '../css/app.css';

import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { route as routeFn } from 'ziggy-js';
import { initializeTheme } from './hooks/use-appearance';
import { inertiaHttpOptions } from './lib/http';

declare global {
    const route: typeof routeFn;
}

const appName = import.meta.env.VITE_APP_NAME || 'Forest';

// Module extension points (navigation + ⌘K commands). See resources/js/lib/registry.ts.
import.meta.glob(['./register.ts', '../../modules/*/resources/js/register.ts'], { eager: true });

type PageModule = { default: ResolvedComponent };

const pages = import.meta.glob<PageModule>('./pages/**/*.tsx');
const modulePages = import.meta.glob<PageModule>('../../modules/*/resources/js/pages/**/*.tsx');

// "Sites/Index" resolves to modules/Sites/resources/js/pages/Index.tsx, else resources/js/pages/Sites/Index.tsx.
async function resolvePage(name: string): Promise<ResolvedComponent> {
    const [module, ...rest] = name.split('/');
    const modulePath = `../../modules/${module}/resources/js/pages/${rest.join('/')}.tsx`;

    if (rest.length > 0 && modulePath in modulePages) {
        return (await resolvePageComponent<PageModule>(modulePath, modulePages)).default;
    }

    return (await resolvePageComponent<PageModule>(`./pages/${name}.tsx`, pages)).default;
}

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: resolvePage,
    http: inertiaHttpOptions(),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(<App {...props} />);
    },
    progress: {
        color: 'var(--accent)',
    },
});

// This will set light / dark mode on load...
initializeTheme();
