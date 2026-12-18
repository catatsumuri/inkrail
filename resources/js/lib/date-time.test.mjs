import assert from 'node:assert/strict';
import test from 'node:test';
import { toDateTimeLocalValue } from './date-time.ts';

void test('Tokyo crosses into the next year at midnight using hour 00', () => {
    assert.equal(
        toDateTimeLocalValue('2029-12-31T15:00:00Z', 'Asia/Tokyo'),
        '2030-01-01T00:00',
    );
});

void test('UTC keeps the date and minute and drops seconds', () => {
    assert.equal(
        toDateTimeLocalValue('2030-01-02T03:04:59.999Z', 'UTC'),
        '2030-01-02T03:04',
    );
});

void test('New York rolls back to the previous date in winter', () => {
    assert.equal(
        toDateTimeLocalValue('2030-01-02T04:30:00Z', 'America/New_York'),
        '2030-01-01T23:30',
    );
});

void test('New York skips the missing hour in spring', () => {
    assert.equal(
        toDateTimeLocalValue('2030-03-10T06:59:00Z', 'America/New_York'),
        '2030-03-10T01:59',
    );
    assert.equal(
        toDateTimeLocalValue('2030-03-10T07:00:00Z', 'America/New_York'),
        '2030-03-10T03:00',
    );
});

void test('both New York fall-back instants display the same local time', () => {
    for (const instant of ['2030-11-03T05:30:00Z', '2030-11-03T06:30:00Z']) {
        assert.equal(
            toDateTimeLocalValue(instant, 'America/New_York'),
            '2030-11-03T01:30',
        );
    }
});
