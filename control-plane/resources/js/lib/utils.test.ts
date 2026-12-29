import { describe, expect, it } from 'vitest';
import { formatBytes, formatCount, formatMs, formatRate, slugify } from './utils';

describe('utils', () => {
    it('formats bytes including negative deltas and explicit decimals', () => {
        expect(formatBytes(null)).toBe('—');
        expect(formatBytes(undefined)).toBe('—');
        expect(formatBytes(0)).toBe('0 B');
        expect(formatBytes(1536)).toBe('1.5 KB');
        expect(formatBytes(-2048)).toBe('-2.0 KB');
        expect(formatBytes(10 * 1024)).toBe('10 KB');
        expect(formatBytes(10.5 * 1024, { decimals: 1 })).toBe('10.5 KB');
        expect(formatBytes(10 * 1024, { decimals: 1 })).toBe('10.0 KB');
    });

    it('formats ms, rates, counts, and slugs', () => {
        expect(formatMs(null)).toBe('—');
        expect(formatMs(Number.NaN)).toBe('—');
        expect(formatMs(0.5)).toBe('0.5 ms');
        expect(formatMs(2500)).toBe('2.50 s');
        expect(formatMs(90_000)).toBe('1.5 min');

        expect(formatRate(4200)).toBe('4.2k');
        expect(formatRate(4200, false)).toBe('4200');
        expect(formatRate(0.5)).toBe('0.50');

        expect(formatCount(42)).toBe('42');
        expect(formatCount(12_300)).toBe('12.3K');

        expect(slugify('Café & Bar!')).toBe('cafe-bar');
    });
});
