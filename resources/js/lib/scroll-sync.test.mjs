import assert from 'node:assert/strict';
import { test } from 'node:test';
import { listDetailsBlocks, listHeadings } from './heading-offset.ts';
import { buildAnchors, mapScroll } from './scroll-sync.ts';

await test('interpolates between anchors and clamps at the ends', () => {
    const anchors = buildAnchors([{ from: 100, to: 300 }], 200, 400);

    assert.equal(mapScroll(anchors, 0), 0);
    assert.equal(mapScroll(anchors, 50), 150);
    assert.equal(mapScroll(anchors, 150), 350);
    assert.equal(mapScroll(anchors, 999), 400);
});

await test('drops anchors that go backwards or exceed the scroll range', () => {
    const anchors = buildAnchors(
        [
            { from: 100, to: 100 },
            { from: 80, to: 200 },
            { from: 900, to: 900 },
        ],
        300,
        300,
    );

    assert.deepEqual(anchors, [
        { from: 0, to: 0 },
        { from: 100, to: 100 },
        { from: 300, to: 300 },
    ]);
});

await test('lists headings outside fenced code in order', () => {
    const list = listHeadings('# A\n```\n## no\n```\n### B\n');

    assert.deepEqual(
        list.map((heading) => [heading.level, heading.text]),
        [
            [1, 'A'],
            [3, 'B'],
        ],
    );
});

await test('keeps scrolling within collapsed content at the summary', () => {
    const anchors = buildAnchors(
        [
            { from: 100, to: 200 },
            { from: 300, to: 200 },
            { from: 400, to: 350 },
        ],
        500,
        500,
    );

    assert.equal(mapScroll(anchors, 150), 200);
    assert.equal(mapScroll(anchors, 275), 200);
    assert.equal(mapScroll(anchors, 350), 275);
});

await test('finds nested details ranges without treating code examples as directives', () => {
    const text =
        '::::details Outer\n:::message\ntext\n:::\n:::details[Inner]\n```\n:::details Example\n:::\n```\n:::\n::::\nAfter';
    const blocks = listDetailsBlocks(text);

    assert.equal(blocks.length, 2);
    assert.equal(
        text.slice(blocks[0].start, blocks[0].end),
        text.slice(0, text.indexOf('\nAfter')),
    );
    assert.equal(
        text.slice(blocks[1].start, blocks[1].end),
        ':::details[Inner]\n```\n:::details Example\n:::\n```\n:::',
    );
});

await test('preserves CRLF offsets and extends unclosed details to the end', () => {
    assert.deepEqual(
        listDetailsBlocks('Intro\r\n\r\n:::details Title\r\nBody'),
        [{ start: 9, end: 31 }],
    );
    assert.deepEqual(
        listDetailsBlocks('    :::details Indented code\n    :::'),
        [],
    );
});
