import { normalizeMarkdownHeadingText } from '@catatsumuri/inkstream/advanced';

const headingPattern = /^(#{1,6})\s+(.+?)(?:\s+#+\s*)?$/;

export type SourceHeading = { level: number; text: string; offset: number };

/**
 * Lists ATX headings with their character offsets, skipping fenced code.
 */
export function listHeadings(content: string): SourceHeading[] {
    const headings: SourceHeading[] = [];
    let offset = 0;
    let activeFence: string | null = null;

    for (const sourceLine of content.split(/(?<=\n)/)) {
        const line = sourceLine.replace(/\r?\n$/, '');
        const trimmed = line.trimStart();
        const fence = /^(`{3,}|~{3,})/.exec(trimmed)?.[1];

        if (fence) {
            if (activeFence === null) {
                activeFence = fence;
            } else if (
                fence[0] === activeFence[0] &&
                fence.length >= activeFence.length &&
                trimmed.slice(fence.length).trim() === ''
            ) {
                activeFence = null;
            }
        } else if (activeFence === null) {
            const match = headingPattern.exec(trimmed);

            if (match) {
                headings.push({
                    level: match[1].length,
                    text: match[2],
                    offset,
                });
            }
        }

        offset += sourceLine.length;
    }

    return headings;
}

/**
 * Finds the character offset of the Markdown heading line that matches the
 * rendered heading, skipping fenced code blocks. Returns null when absent.
 */
export function findHeadingOffset(
    content: string,
    headingText: string,
    level: number,
): number | null {
    const target = normalizeMarkdownHeadingText(headingText);

    if (!target) {
        return null;
    }

    const found = listHeadings(content).find(
        (heading) =>
            heading.level === level &&
            normalizeMarkdownHeadingText(heading.text) === target,
    );

    return found?.offset ?? null;
}

export type FencedBlock = { start: number; end: number };

/**
 * Lists Zenn details ranges in source order, keeping nested directives and
 * literal examples inside fenced code separate. Offsets refer to the original
 * source, including CRLF line endings.
 */
export function listDetailsBlocks(content: string): FencedBlock[] {
    const blocks: FencedBlock[] = [];
    const stack: { length: number; block: FencedBlock | null }[] = [];
    let fence: string | null = null;
    let offset = 0;

    for (const line of content.split(/(?<=\n)/)) {
        const text = line.replace(/\r?\n$/, '');
        const code = /^ {0,3}(`{3,}|~{3,})(.*)$/.exec(text);

        if (fence !== null) {
            if (
                code &&
                code[1][0] === fence[0] &&
                code[1].length >= fence.length &&
                code[2].trim() === ''
            ) {
                fence = null;
            }
        } else if (code) {
            fence = code[1];
        } else {
            const opening = /^ {0,3}(:{3,})([a-zA-Z][\w-]*)(?=[\s[{]|$)/.exec(
                text,
            );
            const closing = /^ {0,3}(:{3,})\s*$/.exec(text);

            if (opening) {
                const block =
                    opening[2] === 'details'
                        ? { start: offset, end: content.length }
                        : null;

                if (block) {
                    blocks.push(block);
                }

                stack.push({ length: opening[1].length, block });
            } else if (closing) {
                while (
                    stack.length > 0 &&
                    stack[stack.length - 1].length <= closing[1].length
                ) {
                    const directive = stack.pop()!;

                    if (directive.block) {
                        directive.block.end = offset + text.length;
                    }
                }
            }
        }

        offset += line.length;
    }

    return blocks;
}

/**
 * Lists fenced code blocks whose info string starts with the given language,
 * as character offsets: `start` is the opening fence line, `end` is just past
 * the closing fence line (or the end of content when it is never closed).
 */
export function listFencedBlocks(
    content: string,
    language: string,
): FencedBlock[] {
    const blocks: FencedBlock[] = [];
    let offset = 0;
    let activeFence: string | null = null;
    let current: FencedBlock | null = null;

    for (const sourceLine of content.split(/(?<=\n)/)) {
        const line = sourceLine.replace(/\r?\n$/, '');
        const trimmed = line.trimStart();
        const fence = /^(`{3,}|~{3,})/.exec(trimmed)?.[1];

        if (fence) {
            if (activeFence === null) {
                activeFence = fence;
                const info = trimmed.slice(fence.length).trim().split(/\s+/)[0];

                current =
                    info === language
                        ? { start: offset, end: content.length }
                        : null;
            } else if (
                fence[0] === activeFence[0] &&
                fence.length >= activeFence.length &&
                trimmed.slice(fence.length).trim() === ''
            ) {
                activeFence = null;

                if (current) {
                    current.end = offset + sourceLine.length;
                    blocks.push(current);
                    current = null;
                }
            }
        }

        offset += sourceLine.length;
    }

    if (current) {
        blocks.push(current);
    }

    return blocks;
}
