import assert from 'node:assert/strict';
import { test } from 'node:test';
import { resolveActiveHeadingId } from './active-heading.ts';

await test('falls back to the first heading before any reaches the threshold', () => {
    const positions = [
        { id: 'a', top: 300 },
        { id: 'b', top: 900 },
    ];

    assert.equal(resolveActiveHeadingId(positions, 120), 'a');
});

await test('picks the last heading that has reached the threshold', () => {
    const positions = [
        { id: 'a', top: -800 },
        { id: 'b', top: 100 },
        { id: 'c', top: 500 },
    ];

    assert.equal(resolveActiveHeadingId(positions, 120), 'b');
});

await test('skips headings missing from the DOM and handles an empty list', () => {
    const positions = [
        { id: 'a', top: -10 },
        { id: 'b', top: null },
        { id: 'c', top: 50 },
    ];

    assert.equal(resolveActiveHeadingId(positions, 120), 'c');
    assert.equal(resolveActiveHeadingId([], 120), null);
});

await test('selects the last heading when scrolled to the bottom', () => {
    const positions = [
        { id: 'a', top: -500 },
        { id: 'b', top: 200 },
        { id: 'c', top: 460 },
    ];

    assert.equal(resolveActiveHeadingId(positions, 120), 'a');
    assert.equal(resolveActiveHeadingId(positions, 120, true), 'c');
    assert.equal(resolveActiveHeadingId([], 120, true), null);
});
