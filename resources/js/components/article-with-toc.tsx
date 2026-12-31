import { extractMarkdownHeadings } from '@catatsumuri/inkstream';
import type { SyntaxProfile } from '@catatsumuri/inkstream/react';
import { lang } from '@erag/lang-sync-inertia/react';
import { List } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import ArticleContent, {
    type EditHeadingPayload,
} from '@/components/article-content';
import ArticleToc from '@/components/article-toc';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';

/**
 * The table of contents sits beside the content from this viewport width.
 * Pages with their own left column need more room.
 */
const breakpointClasses = {
    default: { button: 'xl:hidden', aside: 'xl:block' },
    withChapterList: { button: '2xl:hidden', aside: '2xl:block' },
} as const;

export default function ArticleWithToc({
    content,
    syntax = 'all',
    onEditHeading,
    layout = 'default',
    maxHeadingLevel,
}: {
    content: string;
    syntax?: SyntaxProfile;
    onEditHeading?: (payload: EditHeadingPayload) => void;
    layout?: keyof typeof breakpointClasses;
    /** Headings deeper than this level stay out of the outline; 0 hides it. */
    maxHeadingLevel?: number;
}) {
    const classes = breakpointClasses[layout];
    const { __ } = lang();
    const [mobileOpen, setMobileOpen] = useState(false);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const headings = useMemo(
        () =>
            extractMarkdownHeadings(content, undefined, { syntax }).filter(
                (heading) =>
                    maxHeadingLevel === undefined ||
                    heading.level <= maxHeadingLevel,
            ),
        [content, syntax, maxHeadingLevel],
    );
    const article = (
        <ArticleContent
            content={content}
            syntax={syntax}
            onEditHeading={onEditHeading}
        />
    );

    if (headings.length === 0) {
        return article;
    }

    return (
        <div className="flex gap-8">
            <div className="min-w-0 flex-1">
                <Button
                    ref={triggerRef}
                    type="button"
                    variant="outline"
                    size="sm"
                    className={`fixed right-4 bottom-4 z-40 bg-background shadow-lg ${classes.button}`}
                    onClick={() => setMobileOpen(true)}
                >
                    <List aria-hidden="true" />
                    {__('On this page')}
                </Button>
                {article}
            </div>
            <aside className={`hidden w-64 shrink-0 ${classes.aside}`}>
                <div className="sticky top-6 max-h-[calc(100vh-3rem)] space-y-3 overflow-y-auto pr-1">
                    <p className="text-sm font-semibold">
                        {__('On this page')}
                    </p>
                    <ArticleToc headings={headings} />
                </div>
            </aside>
            <Sheet open={mobileOpen} onOpenChange={setMobileOpen}>
                <SheetContent
                    side="right"
                    className="w-72 p-0"
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        triggerRef.current?.focus({ preventScroll: true });
                    }}
                >
                    <SheetHeader className="border-b px-4 py-3">
                        <SheetTitle>{__('On this page')}</SheetTitle>
                    </SheetHeader>
                    <div className="flex-1 overflow-y-auto overscroll-contain p-4">
                        <ArticleToc
                            headings={headings}
                            onNavigate={() => setMobileOpen(false)}
                        />
                    </div>
                </SheetContent>
            </Sheet>
        </div>
    );
}
