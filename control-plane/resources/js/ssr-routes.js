import { AsyncLocalStorage } from 'node:async_hooks';
import { dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const routeStorage = new AsyncLocalStorage();

let ziggyRoute;

function loadZiggyRoute() {
    if (!ziggyRoute) {
        // Runtime vendor resolution keeps SSR builds working in frontend-only checkouts.
        const file = resolve(dirname(fileURLToPath(import.meta.url)), '../../vendor/tightenco/ziggy/dist/index.js');

        ziggyRoute = import(/* @vite-ignore */ pathToFileURL(file).href).then(
            (module) => module.route,
            (error) => {
                ziggyRoute = undefined;
                throw error;
            },
        );
    }

    return ziggyRoute;
}

globalThis.route = (name, params, absolute, config) => {
    const context = routeStorage.getStore();

    if (!context) {
        throw new Error('Ziggy error: route() was called outside an SSR request with route metadata.');
    }

    return context.route(name, params, absolute, config ?? context.ziggy);
};

export async function withSsrRoutes(page, render) {
    const { ssr, ...inertiaPage } = page ?? {};
    const ziggy = ssr && typeof ssr === 'object' ? ssr.ziggy : undefined;

    if (!ziggy) return render(inertiaPage);

    const route = await loadZiggyRoute();

    return routeStorage.run({ route, ziggy }, () => render(inertiaPage));
}
