import eslintReact from '@eslint-react/eslint-plugin';
import js from '@eslint/js';
import prettier from 'eslint-config-prettier';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import typescript from 'typescript-eslint';

/** @type {import('eslint').Linter.Config[]} */
export default [
    js.configs.recommended,
    ...typescript.configs.recommended,
    {
        languageOptions: {
            globals: {
                ...globals.browser,
            },
            parserOptions: {
                ecmaFeatures: {
                    jsx: true,
                },
            },
        },
        plugins: {
            '@eslint-react': eslintReact,
            'react-hooks': reactHooks,
        },
        rules: {
            '@eslint-react/dom-no-dangerously-set-innerhtml-with-children': 'error',
            '@eslint-react/dom-no-find-dom-node': 'error',
            '@eslint-react/dom-no-render-return-value': 'error',
            '@eslint-react/dom-no-unsafe-target-blank': 'error',
            '@eslint-react/dom-no-unknown-property': 'error',
            '@eslint-react/jsx-no-children-prop': 'error',
            '@eslint-react/jsx-no-children-prop-with-children': 'error',
            '@eslint-react/jsx-no-comment-textnodes': 'error',
            '@eslint-react/no-component-will-mount': 'error',
            '@eslint-react/no-component-will-receive-props': 'error',
            '@eslint-react/no-component-will-update': 'error',
            '@eslint-react/no-context-provider': 'error',
            '@eslint-react/no-direct-mutation-state': 'error',
            '@eslint-react/no-duplicate-key': 'error',
            '@eslint-react/no-missing-component-display-name': 'error',
            '@eslint-react/no-missing-key': 'error',
            'react-hooks/exhaustive-deps': 'warn',
            'react-hooks/rules-of-hooks': 'error',
        },
    },
    {
        files: ['modules/**/*.{ts,tsx}'],
        ignores: ['modules/**/*.test.{ts,tsx}', 'modules/**/*.spec.{ts,tsx}'],
        rules: {
            'no-restricted-syntax': [
                'error',
                {
                    selector: 'Literal[value=/meta\\[name=["\']?csrf-token["\']?\\]/i]',
                    message: 'Use CSRF helpers from @/lib/http instead of reading meta[name="csrf-token"] directly.',
                },
                {
                    selector: 'TemplateElement[value.raw=/meta\\[name=["\']?csrf-token["\']?\\]/i]',
                    message: 'Use CSRF helpers from @/lib/http instead of reading meta[name="csrf-token"] directly.',
                },
                {
                    selector: 'Literal[value=/X-CSRF-TOKEN/i]',
                    message: 'Use CSRF helpers from @/lib/http instead of setting X-CSRF-TOKEN manually.',
                },
                {
                    selector: 'TemplateElement[value.raw=/X-CSRF-TOKEN/i]',
                    message: 'Use CSRF helpers from @/lib/http instead of setting X-CSRF-TOKEN manually.',
                },
                {
                    selector: 'FunctionDeclaration[id.name="formatBytes"]',
                    message: 'Import formatBytes from @/lib/utils instead of redeclaring it (use formatIecBytes for intentional IEC formatting).',
                },
                {
                    selector: 'VariableDeclarator[id.name="formatBytes"]',
                    message: 'Import formatBytes from @/lib/utils instead of redeclaring it (use formatIecBytes for intentional IEC formatting).',
                },
                {
                    selector: 'FunctionDeclaration[id.name=/^(requestJson|apiFetch|csrfHeaders)$/]',
                    message: 'Import HTTP/CSRF helpers from @/lib/http instead of redeclaring requestJson, apiFetch, or csrfHeaders.',
                },
                {
                    selector: 'VariableDeclarator[id.name=/^(requestJson|apiFetch|csrfHeaders)$/]',
                    message: 'Import HTTP/CSRF helpers from @/lib/http instead of redeclaring requestJson, apiFetch, or csrfHeaders.',
                },
            ],
        },
    },
    {
        ignores: ['vendor', 'node_modules', 'public', 'bootstrap/ssr', 'tailwind.config.js'],
    },
    prettier,
];
