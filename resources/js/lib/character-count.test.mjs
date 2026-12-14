import assert from 'node:assert/strict';
import test from 'node:test';
import { countCharacters } from './character-count.ts';

void test('counts Japanese text, emoji and line breaks as one character each', () => {
    assert.equal(countCharacters(''), 0);
    assert.equal(countCharacters('日本語\nab📝'), 7);
});
