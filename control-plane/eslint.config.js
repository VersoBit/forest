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
        ignores: ['vendor', 'node_modules', 'public', 'bootstrap/ssr', 'tailwind.config.js'],
    },
    prettier,
];
