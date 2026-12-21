import { describe, expect, it } from 'vitest';
import { contrast } from './brand-color';

// Vitest mocks CSS imports. Read the source in the test runner without adding Node types to the browser project.
const fsSpecifier: string = 'node:fs';
const { readFileSync } = (await import(/* @vite-ignore */ fsSpecifier)) as {
    readFileSync: (path: URL, encoding: 'utf8') => string;
};
const source = (relative: string) => readFileSync(new URL(relative, import.meta.url), 'utf8');

const appCss = source('../../css/app.css');
const mailHeader = source('../../views/vendor/mail/html/header.blade.php');
const mailCss = source('../../views/vendor/mail/html/themes/forest.css');

const AA_TEXT = 4.5;

function cssBlock(source: string, selector: RegExp): string {
    const match = source.match(new RegExp(`${selector.source}\\s*\\{([\\s\\S]*?)\\n\\}`, 'm'));

    if (!match) throw new Error(`Missing CSS block: ${selector}`);

    return match[1];
}

function tokens(block: string): Record<string, string> {
    return Object.fromEntries([...block.matchAll(/(--[\w-]+):\s*([^;]+);/g)].map(([, name, value]) => [name, value.trim()]));
}

const DARK = tokens(cssBlock(appCss, /:root,\s*\.dark/));
const LIGHT = tokens(cssBlock(appCss, /\.light/));
const THEME = tokens(cssBlock(appCss, /@theme/));
const THEMES = { dark: DARK, light: LIGHT } as const;

const REQUIRED = {
    dark: {
        '--bg': '#090f0b',
        '--bg-canvas': '#0b130e',
        '--grid': '#1b2920',
        '--surface-1': '#0f1812',
        '--surface-2': '#152219',
        '--surface-3': '#1c2d22',
        '--border': '#213628',
        '--border-strong': '#2e4a38',
        '--text': '#eef5f0',
        '--text-muted': '#9eb2a4',
        '--text-faint': '#84998b',
        '--text-on-accent': '#090f0b',
        '--accent': '#4ade80',
        '--accent-hover': '#6ee79c',
        '--accent-soft': '#102e1b',
        '--accent-on-soft': '#6ee79c',
        '--selection': 'rgba(74, 222, 128, 0.28)',
        '--success': '#34d399',
        '--success-soft': 'rgba(52, 211, 153, 0.14)',
        '--chart-1': '#4ade80',
    },
    light: {
        '--bg': '#f4f9f5',
        '--bg-canvas': '#eef5f0',
        '--grid': '#d2e3d7',
        '--surface-1': '#ffffff',
        '--surface-2': '#eaf3ec',
        '--surface-3': '#e1ede4',
        '--border': '#d2e3d7',
        '--border-strong': '#b7cfb9',
        '--text': '#112217',
        '--text-muted': '#526658',
        '--text-faint': '#586d5f',
        '--text-on-accent': '#ffffff',
        '--accent': '#166534',
        '--accent-hover': '#14532d',
        '--accent-soft': '#dcfce7',
        '--accent-on-soft': '#14532d',
        '--selection': 'rgba(22, 101, 52, 0.2)',
        '--success': '#15803d',
        '--success-soft': 'rgba(21, 128, 61, 0.12)',
        '--chart-1': '#166534',
    },
} as const;

function rgb(hex: string): [number, number, number] {
    const h = hex.replace('#', '');

    return [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16)) as [number, number, number];
}

function composite(rgba: string, under: string): string {
    const channels = rgba
        .match(/^rgba\(([^)]+)\)$/)?.[1]
        .split(',')
        .map(Number);

    if (!channels || channels.length !== 4) throw new Error(`Expected rgba(): ${rgba}`);

    const [r, g, b, alpha] = channels;
    const base = rgb(under);
    const blend = [r, g, b].map((channel, index) => Math.round(channel * alpha + base[index] * (1 - alpha)));
    const hex = blend.map((channel) => channel.toString(16).padStart(2, '0')).join('');

    return `#${hex}`;
}

describe('Deep Forest design tokens', () => {
    it.each(['dark', 'light'] as const)('keeps every required %s token exact', (theme) => {
        for (const [name, value] of Object.entries(REQUIRED[theme])) expect(THEMES[theme][name]).toBe(value);
    });

    it('maps small success text to --success-text without changing the --success fill', () => {
        expect(THEME['--color-success']).toBe('var(--success)');
        expect(THEME['--text-color-success']).toBe('var(--success-text)');
        expect(DARK['--success-text']).toBe('#34d399');
        expect(LIGHT['--success-text']).toBe('#166534');
        expect(DARK['--success']).toBe('#34d399');
        expect(LIGHT['--success']).toBe('#15803d');
    });

    it.each(['dark', 'light'] as const)('keeps small text and brand tokens at WCAG AA in %s', (theme) => {
        const values = THEMES[theme];
        const surfaces = ['--surface-1', '--surface-2', '--surface-3'] as const;

        for (const surface of surfaces) {
            const softSuccess = composite(values['--success-soft'], values[surface]);

            for (const token of ['--text', '--text-muted', '--text-faint', '--accent', '--success-text'] as const) {
                expect(contrast(values[token], values[surface])).toBeGreaterThanOrEqual(AA_TEXT);
            }
            expect(contrast(values['--success-text'], softSuccess)).toBeGreaterThanOrEqual(AA_TEXT);
        }

        expect(contrast(values['--text-on-accent'], values['--accent'])).toBeGreaterThanOrEqual(AA_TEXT);
        expect(contrast(values['--text-on-accent'], values['--success'])).toBeGreaterThanOrEqual(AA_TEXT);
        expect(contrast(values['--accent-on-soft'], values['--accent-soft'])).toBeGreaterThanOrEqual(AA_TEXT);
        expect(contrast(values['--text-on-danger'], values['--danger-fill'])).toBeGreaterThanOrEqual(AA_TEXT);
        expect(values['--chart-1']).toBe(values['--accent']);
    });
});

describe('canvas dotted grid', () => {
    it('wires the React Flow background to Forest tokens and keeps it visible in both themes', () => {
        const canvas = cssBlock(appCss, /\.forest-canvas/);
        const background = cssBlock(appCss, /\.forest-canvas \.react-flow__background/);

        expect(canvas).toContain('--xy-background-color: var(--bg-canvas)');
        expect(canvas).toContain('--xy-background-pattern-color: var(--grid)');
        expect(background).toContain('background-color: var(--bg-canvas)');
        expect(appCss).not.toMatch(/\.react-flow__background[^}]*display:\s*none/);

        for (const theme of ['dark', 'light'] as const) {
            const values = THEMES[theme];

            expect(values['--grid']).not.toBe(values['--bg-canvas']);
            expect(contrast(values['--grid'], values['--bg-canvas'])).toBeGreaterThan(1.1);
        }
    });
});

describe('mail theme and header', () => {
    it('uses the Forest primary green for links and aligns the linked wordmark with the decorative icon', () => {
        expect(mailCss).toMatch(/^a\s*\{\s*color:\s*#166534;/m);
        expect(mailCss).toMatch(/\.header a\s*\{[\s\S]*?color:\s*#166534;/);
        expect(mailCss).toMatch(/\.header a\s*\{[\s\S]*?vertical-align:\s*middle;/);
        expect(mailHeader).toContain("asset('mail-logo.png')");
        expect(mailHeader).toContain('alt=""');
        expect(mailHeader).toContain('{!! $slot !!}');
        expect(mailHeader).toContain('color: #166534');
        expect(mailHeader).toContain('vertical-align: middle');
        expect(mailHeader).toMatch(/width="28" height="28"/);
    });
});
