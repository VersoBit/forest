import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

const MONACO_MARKER = '/node_modules/monaco-editor/esm/';
// Pre-minification source-byte budget per Monaco chunk (roughly 350 kB after minification).
const MONACO_BUDGET = 850_000;

function isMonacoModule(id) {
    const normalized = id.replaceAll('\\', '/');
    const offset = normalized.indexOf(MONACO_MARKER);

    return offset !== -1 && normalized.slice(offset + MONACO_MARKER.length).endsWith('.js');
}

function clientGroups() {
    const monacoGroups = new Map();
    let planned = false;

    const planMonaco = (sampleId, ctx) => {
        const normalized = sampleId.replaceAll('\\', '/');
        const offset = normalized.indexOf(MONACO_MARKER);
        if (offset === -1) return;
        const base = normalized.slice(0, offset + MONACO_MARKER.length);
        const entry = [`${base}vs/index.js`, `${base}vs/editor/editor.main.js`].find((id) => ctx.getModuleInfo(id));
        if (!entry) return;

        const visited = new Set();
        const modules = [];
        const visit = (id) => {
            if (visited.has(id)) return;
            visited.add(id);
            const info = ctx.getModuleInfo(id);
            if (!info) return;
            const deps = info.importedIds.filter(isMonacoModule);
            const size = info.code?.length ?? 0;
            deps.forEach(visit);
            modules.push([id, size]);
        };
        visit(entry);

        let index = 1;
        let bytes = 0;
        for (const [id, size] of modules) {
            if (bytes > 0 && bytes + size > MONACO_BUDGET) {
                index += 1;
                bytes = 0;
            }
            monacoGroups.set(id, `vendor-monaco-${index}`);
            bytes += size;
        }
    };

    return [
        {
            name: 'vendor-react',
            test: /node_modules[\\/](?:react|react-dom)[\\/]/,
            priority: 100,
        },
        {
            // Dependency-first walk of the static Monaco graph keeps chunk edges acyclic; dynamically imported languages stay lazy.
            name: (id, ctx) => {
                if (!planned) {
                    planned = true;
                    planMonaco(id, ctx);
                }

                return monacoGroups.get(id) ?? null;
            },
            debugName: 'monaco',
            test: isMonacoModule,
            includeDependenciesRecursively: false,
            priority: 90,
        },
        {
            name: 'vendor-http',
            test: /node_modules[\\/](?:@inertiajs|axios|laravel-precognition|laravel-echo|pusher-js)[\\/]/,
            priority: 80,
        },
        {
            name: 'vendor-charts',
            test: /node_modules[\\/]recharts[\\/]/,
            priority: 70,
        },
        {
            name: 'vendor-icons',
            test: /node_modules[\\/](?:simple-icons|lucide-react)[\\/]/,
            priority: 65,
        },
        {
            name: 'vendor-ui',
            test: /node_modules[\\/](?:@radix-ui|@floating-ui|cmdk|anser|@tanstack|tailwind-merge|clsx|class-variance-authority|react-remove-scroll|aria-hidden)[\\/]/,
            priority: 60,
        },
    ];
}

export default defineConfig(({ isSsrBuild }) => ({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            ssr: 'resources/js/ssr.jsx',
            refresh: true,
        }),
        react(),
        tailwindcss(),
    ],
    ssr: {
        // @xterm/xterm exposes ESM only via `module`; externalized in SSR, Node resolves its CJS `main` and named imports fail.
        noExternal: ['@xterm/xterm', '@xterm/addon-fit'],
    },
    build: isSsrBuild
        ? undefined
        : {
              rolldownOptions: {
                  output: {
                      codeSplitting: {
                          groups: clientGroups(),
                      },
                  },
              },
          },
}));
