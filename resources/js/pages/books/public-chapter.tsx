import { lang } from '@erag/lang-sync-inertia/react';
import { Link } from '@inertiajs/react';
import { ArrowLeft, ArrowRight } from 'lucide-react';
import {
    chapter as chapterRoute,
    show,
} from '@/actions/App/Http/Controllers/PublicBookController';
import ArticleLanguageNotice from '@/components/article-language-notice';
import ArticleWithToc from '@/components/article-with-toc';
import PublicArticleHeader from '@/components/public-article-header';
import SocialHead, { type SocialMetadata } from '@/components/social-head';

type ChapterLink = { title: string; slug: string } | null;

export default function PublicBookChapter({
    book,
    chapter,
    social,
}: {
    book: { title: string; slug: string };
    chapter: {
        title: string;
        content: string;
        slug: string;
        resolvedLocale?: string;
        previous: ChapterLink;
        next: ChapterLink;
    };
    social: SocialMetadata;
}) {
    const { __ } = lang();

    return (
        <>
            <SocialHead social={social} />
            <ArticleLanguageNotice resolvedLocale={chapter.resolvedLocale} />
            <div className="min-h-screen bg-background text-foreground">
                <PublicArticleHeader />
                <main className="mx-auto max-w-5xl space-y-8 px-6 pt-8 pb-20 sm:pt-12">
                    <Link
                        href={show(book.slug)}
                        className="inline-flex items-center gap-2 text-sm text-muted-foreground hover:text-foreground"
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
                            />
                        </div>
                    </article>
                    <nav
                        aria-label={__('Chapter navigation')}
                        className="mx-auto flex max-w-3xl justify-between gap-4 border-t pt-6 text-sm"
                    >
                        {chapter.previous ? (
                            <Link
                                href={chapterRoute([
                                    book.slug,
                                    chapter.previous.slug,
                                ])}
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
                                href={chapterRoute([
                                    book.slug,
                                    chapter.next.slug,
                                ])}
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
                </main>
            </div>
        </>
    );
}
