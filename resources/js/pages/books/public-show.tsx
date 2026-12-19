import { lang } from '@erag/lang-sync-inertia/react';
import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import {
    chapter as chapterRoute,
    index,
} from '@/actions/App/Http/Controllers/PublicBookController';
import ArticleCover from '@/components/article-cover';
import ArticleLanguageNotice from '@/components/article-language-notice';
import PublicArticleHeader from '@/components/public-article-header';
import SocialHead, { type SocialMetadata } from '@/components/social-head';

export default function PublicBookShow({
    book,
    social,
}: {
    book: {
        title: string;
        slug: string;
        summary: string | null;
        topics: string[];
        price: number;
        resolvedLocale?: string;
        chapters: {
            title: string;
            slug: string;
            free: boolean;
            readable: boolean;
        }[];
    };
    social: SocialMetadata;
}) {
    const { __ } = lang();

    return (
        <>
            <SocialHead social={social} />
            <ArticleLanguageNotice resolvedLocale={book.resolvedLocale} />
            <div className="min-h-screen bg-background text-foreground">
                <PublicArticleHeader />
                <main className="mx-auto max-w-3xl space-y-8 px-6 pt-8 pb-20 sm:pt-12">
                    <Link
                        href={index()}
                        className="inline-flex items-center gap-2 text-sm text-muted-foreground hover:text-foreground"
                    >
                        <ArrowLeft aria-hidden="true" className="size-4" />
                        {__('Public books')}
                    </Link>
                    <header className="space-y-4">
                        <ArticleCover
                            title={book.title}
                            className="aspect-[16/6] rounded-2xl"
                        />
                        <h1 className="text-3xl leading-tight font-semibold tracking-tight break-words sm:text-5xl">
                            {book.title}
                        </h1>
                        {book.summary && (
                            <p className="whitespace-pre-line text-muted-foreground">
                                {book.summary}
                            </p>
                        )}
                        {book.topics.length > 0 && (
                            <div className="flex flex-wrap gap-2">
                                {book.topics.map((topic) => (
                                    <span
                                        key={topic}
                                        className="rounded-full border px-3 py-1 text-xs text-muted-foreground"
                                    >
                                        {topic}
                                    </span>
                                ))}
                            </div>
                        )}
                        <p className="text-sm text-muted-foreground">
                            {book.price === 0 ? __('Free') : `¥${book.price}`}
                        </p>
                    </header>
                    <section aria-label={__('Chapters')}>
                        {book.chapters.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {__('This book has no chapters yet.')}
                            </p>
                        ) : (
                            <ol className="divide-y rounded-2xl border">
                                {book.chapters.map((chapter, position) => (
                                    <li key={chapter.slug}>
                                        {chapter.readable ? (
                                            <Link
                                                href={chapterRoute([
                                                    book.slug,
                                                    chapter.slug,
                                                ])}
                                                className="flex items-baseline gap-4 px-5 py-4 hover:bg-muted/30"
                                            >
                                                <span className="font-mono text-xs text-muted-foreground tabular-nums">
                                                    {position + 1}
                                                </span>
                                                <span className="break-words">
                                                    {chapter.title}
                                                </span>
                                            </Link>
                                        ) : (
                                            <div className="flex items-baseline gap-4 px-5 py-4 text-muted-foreground">
                                                <span className="font-mono text-xs tabular-nums">
                                                    {position + 1}
                                                </span>
                                                <span className="break-words">
                                                    {chapter.title}
                                                </span>
                                                <span className="ml-auto text-xs">
                                                    {__('Paid')}
                                                </span>
                                            </div>
                                        )}
                                    </li>
                                ))}
                            </ol>
                        )}
                    </section>
                </main>
            </div>
        </>
    );
}
