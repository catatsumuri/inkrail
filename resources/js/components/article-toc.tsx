import type { MarkdownHeading } from '@catatsumuri/inkstream';
import { lang } from '@erag/lang-sync-inertia/react';
import { useEffect, useState, type MouseEvent } from 'react';
import { resolveActiveHeadingId } from '@/lib/active-heading';
import { cn } from '@/lib/utils';

const ACTIVE_HEADING_OFFSET = 120;

export default function ArticleToc({
    headings,
    onNavigate,
}: {
    headings: MarkdownHeading[];
    onNavigate?: () => void;
}) {
    const { __ } = lang();
    const minLevel = Math.min(...headings.map((heading) => heading.level));
    const [activeId, setActiveId] = useState<string | null>(
        headings[0]?.id ?? null,
    );

    useEffect(() => {
        const update = () => {
            const next = resolveActiveHeadingId(
                headings.map(({ id }) => ({
                    id,
                    top:
                        document.getElementById(id)?.getBoundingClientRect()
                            .top ?? null,
                })),
                ACTIVE_HEADING_OFFSET,
            );

            setActiveId(next);
        };

        update();
        window.addEventListener('scroll', update, { passive: true });
        window.addEventListener('resize', update);
        window.addEventListener('hashchange', update);

        return () => {
            window.removeEventListener('scroll', update);
            window.removeEventListener('resize', update);
            window.removeEventListener('hashchange', update);
        };
    }, [headings]);

    function navigate(event: MouseEvent<HTMLAnchorElement>, id: string) {
        const target = document.getElementById(id);

        if (!target) {
            return;
        }

        event.preventDefault();
        target.scrollIntoView({ block: 'start' });
        window.history.pushState(null, '', `#${encodeURIComponent(id)}`);
        setActiveId(id);
        onNavigate?.();
    }

    return (
        <nav
            aria-label={__('On this page')}
            data-test="article-toc"
            className="text-sm"
        >
            <ul className="space-y-1 border-l">
                {headings.map((heading) => (
                    <li
                        key={heading.id}
                        style={{
                            paddingLeft: `${(heading.level - minLevel) * 12 + 8}px`,
                        }}
                    >
                        <a
                            href={`#${encodeURIComponent(heading.id)}`}
                            onClick={(event) => navigate(event, heading.id)}
                            data-test={`toc-link-${heading.id}`}
                            aria-current={
                                activeId === heading.id ? 'location' : undefined
                            }
                            className={cn(
                                'block rounded-md px-2 py-1 leading-snug break-words transition-colors',
                                activeId === heading.id
                                    ? 'bg-accent font-medium text-foreground'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {heading.text}
                        </a>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
