export type HeadingPosition = { id: string; top: number | null };

/**
 * Picks the last heading whose top edge has reached the threshold; falls back
 * to the first heading. Headings missing from the DOM have a null top.
 */
export function resolveActiveHeadingId(
    positions: HeadingPosition[],
    threshold: number,
): string | null {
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
