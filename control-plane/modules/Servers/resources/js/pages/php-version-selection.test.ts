import { describe, expect, it } from 'vitest';
import { togglePhpVersionSelection } from './php-version-selection';

const optIn = ['8.6'];

function toggle(versions: string[], defaultVersion: string | null, version: string, checked: boolean) {
    return togglePhpVersionSelection({ runtime: 'frankenphp', versions, default: defaultVersion }, version, checked, optIn);
}

describe('togglePhpVersionSelection', () => {
    it('prefers the newest eligible fallback instead of silently selecting opt-in 8.6', () => {
        expect(toggle(['8.4', '8.5', '8.6'], '8.5', '8.5', false)).toEqual({
            runtime: 'frankenphp',
            versions: ['8.4', '8.6'],
            default: '8.4',
        });
    });

    it('keeps explicit 8.6 and allows selecting 8.6 alone', () => {
        expect(toggle(['8.5', '8.6'], '8.6', '8.5', false)).toEqual({
            runtime: 'frankenphp',
            versions: ['8.6'],
            default: '8.6',
        });
        expect(toggle([], null, '8.6', true)).toEqual({
            runtime: 'frankenphp',
            versions: ['8.6'],
            default: '8.6',
        });
        expect(toggle(['8.5', '8.6'], '8.6', '8.4', true).default).toBe('8.6');
    });
});
