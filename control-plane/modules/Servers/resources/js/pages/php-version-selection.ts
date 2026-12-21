import type { StackConfig } from '../types';

type PhpStack = NonNullable<StackConfig['php']>;

/**
 * Toggle a PHP version in the server Create form, preserving an explicit default that is still selected.
 * When the default is removed, prefer the newest non-opt-in version; an opt-in version is a fallback only when
 * nothing else remains (so selecting 8.6 alone or making it the explicit default stays valid).
 */
export function togglePhpVersionSelection(php: PhpStack, version: string, checked: boolean, optIn: string[] = []): PhpStack {
    const versions = checked ? [...new Set([...php.versions, version])].sort() : php.versions.filter((v) => v !== version);
    const eligible = versions.filter((v) => !optIn.includes(v));
    const fallback = versions.length === 0 ? null : eligible.length > 0 ? eligible[eligible.length - 1] : versions[versions.length - 1];

    return {
        ...php,
        versions,
        default: php.default && versions.includes(php.default) ? php.default : fallback,
    };
}
