export type HeadingPosition = { id: string; top: number | null };

/**
 * Picks the last heading whose top edge has reached the threshold; falls back
 * to the first heading. At the bottom of the page the last heading wins, since
 * a short final section can never reach the threshold. Headings missing from the DOM have a null top.
 */
export function resolveActiveHeadingId(
    positions: HeadingPosition[],
    threshold: number,
    atBottom = false,
): string | null {
    if (atBottom) {
        const last = [...positions].reverse().find(({ top }) => top !== null);

        if (last) {
            return last.id;
        }
    }

    let activeId = positions[0]?.id ?? null;

    for (const { id, top } of positions) {
        if (top === null) {
            continue;
        }

        if (top > threshold) {
            break;
        }

        activeId = id;
    }

    return activeId;
}
