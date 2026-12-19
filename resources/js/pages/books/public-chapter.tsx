import { lang } from '@erag/lang-sync-inertia/react';
import { Link } from '@inertiajs/react';
import { ArrowLeft, ArrowRight } from 'lucide-react';
import {
    chapter as chapterRoute,
    show,
} from '@/actions/App/Http/Controllers/PublicBookController';
import ArticleCover from '@/components/article-cover';
import ArticleLanguageNotice from '@/components/article-language-notice';
import ArticleWithToc from '@/components/article-with-toc';
import SocialHead, { type SocialMetadata } from '@/components/social-head';

type ChapterLink = { title: string; slug: string } | null;

export default function PublicBookChapter({
    book,
    chapter,
    forcedLocale,
    social,
}: {
    book: {
        title: string;
        slug: string;
        cover_url: string | null;
        tocDepth: number;
        chapters: { title: string; slug: string; readable: boolean }[];
    };
    chapter: {
        title: string;
        content: string;
        slug: string;
        resolvedLocale?: string;
        previous: ChapterLink;
        next: ChapterLink;
    };
    forcedLocale: string | null;
    social: SocialMetadata;
}) {
    const { __ } = lang();
    const query = forcedLocale ? { query: { lang: forcedLocale } } : undefined;

    return (
        <>
            <SocialHead social={social} />
            <ArticleLanguageNotice resolvedLocale={chapter.resolvedLocale} />

            <main className="mx-auto max-w-[90rem] gap-10 px-6 pt-8 pb-20 sm:pt-12 lg:grid lg:grid-cols-[15rem_minmax(0,1fr)]">
                <aside className="mb-8 hidden lg:mb-0 lg:block">
                    <nav
                        aria-label={__('Chapters')}
                        className="sticky top-6 max-h-[calc(100vh-3rem)] space-y-3 overflow-y-auto pr-1"
                    >
                        <Link
                            href={show(book.slug, query)}
                            aria-label={book.title}
                            tabIndex={-1}
                            className="block"
                        >
                            <ArticleCover
                                src={book.cover_url}
                                title={book.title}
                                className="aspect-[5/7] w-28 rounded-md border"
                            />
                        </Link>
                        <Link
                            href={show(book.slug, query)}
                            className="block text-sm font-semibold break-words hover:underline"
                        >
                            {book.title}
                        </Link>
                        <ol className="space-y-1 border-l text-sm">
                            {book.chapters.map((item) =>
                                item.slug === chapter.slug ? (
                                    <li
                                        key={item.slug}
                                        aria-current="page"
                                        className="-ml-px border-l-2 border-foreground py-1 pl-3 font-medium break-words"
                                    >
                                        {item.title}
                                    </li>
                                ) : (
                                    <li key={item.slug}>
                                        {item.readable ? (
                                            <Link
                                                href={chapterRoute(
                                                    [book.slug, item.slug],
                                                    query,
                                                )}
                                                className="block py-1 pl-3 break-words text-muted-foreground hover:text-foreground"
                                            >
                                                {item.title}
                                            </Link>
                                        ) : (
                                            <span className="block py-1 pl-3 break-words text-muted-foreground/60">
                                                {item.title}
                                            </span>
                                        )}
                                    </li>
                                ),
                            )}
                        </ol>
                    </nav>
                </aside>
                <div className="min-w-0 space-y-8">
                    <Link
                        href={show(book.slug, query)}
                        className="inline-flex items-center gap-2 text-sm text-muted-foreground hover:text-foreground lg:hidden"
                    >
                        <ArrowLeft aria-hidden="true" className="size-4" />
                        {book.title}
                    </Link>
                    <article className="space-y-8">
                        <h1 className="mx-auto max-w-3xl text-3xl leading-tight font-semibold tracking-tight break-words sm:text-4xl">
                            {chapter.title}
                        </h1>
                        <div className="mx-auto max-w-3xl">
                            <ArticleWithToc
                                content={chapter.content}
                                syntax="zenn"
                                layout="withAppSidebar"
                                maxHeadingLevel={book.tocDepth}
                            />
                        </div>
                    </article>
                    <nav
                        aria-label={__('Chapter navigation')}
                        className="mx-auto flex max-w-3xl justify-between gap-4 border-t pt-6 text-sm"
                    >
                        {chapter.previous ? (
                            <Link
                                href={chapterRoute(
                                    [book.slug, chapter.previous.slug],
                                    query,
                                )}
                                className="inline-flex items-center gap-2 hover:underline"
                            >
                                <ArrowLeft
                                    aria-hidden="true"
                                    className="size-4"
                                />
                                {chapter.previous.title}
                            </Link>
                        ) : (
                            <span />
                        )}
                        {chapter.next && (
                            <Link
                                href={chapterRoute(
                                    [book.slug, chapter.next.slug],
                                    query,
                                )}
                                className="inline-flex items-center gap-2 text-right hover:underline"
                            >
                                {chapter.next.title}
                                <ArrowRight
                                    aria-hidden="true"
                                    className="size-4"
                                />
                            </Link>
                        )}
                    </nav>
                </div>
            </main>
        </>
    );
}
