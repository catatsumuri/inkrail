/** Zenn refuses an article whose Markdown body is longer than this. */
export const ZENN_BODY_LIMIT = 80_000;

/** Counts code points, so that an emoji is one character rather than two. */
export function countCharacters(text: string): number {
    return Array.from(text).length;
}
