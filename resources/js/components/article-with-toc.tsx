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
 * The sidebar hangs in the margin beside the content, so it only shows once
 * the viewport leaves room for it. Pages inside the app sidebar need more.
 * `shift` moves the content left by half the sidebar (w-52 + ml-8) so the
 * content and sidebar together stay centered.
 */
const breakpointClasses = {
    default: {
        button: 'min-[1280px]:hidden',
        aside: 'min-[1280px]:block',
        shift: 'min-[1280px]:right-[7.5rem]',
    },
    withAppSidebar: {
        button: 'min-[1600px]:hidden',
        aside: 'min-[1600px]:block',
        shift: 'min-[1600px]:right-[7.5rem]',
    },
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
        <div className={`relative ${classes.shift}`}>
            <div className="min-w-0">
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
            <aside
                className={`absolute top-0 left-full ml-8 hidden h-full w-52 ${classes.aside}`}
            >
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
