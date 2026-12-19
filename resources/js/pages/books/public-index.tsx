import { lang } from '@erag/lang-sync-inertia/react';
import { Link } from '@inertiajs/react';
import { show } from '@/actions/App/Http/Controllers/PublicBookController';
import ArticleCover from '@/components/article-cover';
import ArticleLanguageNotice from '@/components/article-language-notice';
import PublicArticleHeader from '@/components/public-article-header';
import SocialHead, { type SocialMetadata } from '@/components/social-head';

type PublicBook = {
    title: string;
    slug: string;
    summary: string | null;
    topics: string[];
    price: number;
    chapters_count: number;
    resolvedLocale?: string;
};

export default function PublicBooksIndex({
    books,
    social,
}: {
    books: {
        data: PublicBook[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    social: SocialMetadata;
}) {
    const { __ } = lang();

    return (
        <>
            <SocialHead social={social} />
            <div className="min-h-screen bg-background text-foreground">
                <PublicArticleHeader />
                <main className="mx-auto max-w-5xl px-6 pt-14 pb-20 sm:pt-20">
                    <div className="mb-10 flex flex-col gap-5 sm:mb-14">
                        <h1 className="font-serif text-5xl leading-[1.1] tracking-tight text-balance sm:text-7xl">
                            {__('Public books')}
                            <span className="text-amber-600 dark:text-amber-400">
                                .
                            </span>
                        </h1>
                        <p className="max-w-md text-sm leading-relaxed text-muted-foreground sm:text-base">
                            {__('Books that bring chapters together.')}
                        </p>
                    </div>
                    {books.data.length === 0 ? (
                        <div className="rounded-2xl border border-dashed px-6 py-20 text-center text-sm text-muted-foreground">
                            {__('No published books yet.')}
                        </div>
                    ) : (
                        <ul className="grid gap-6 sm:grid-cols-2">
                            {books.data.map((book) => (
                                <li key={book.slug} className="min-w-0">
                                    <Link
                                        href={show(book.slug)}
                                        className="group flex h-full flex-col overflow-hidden rounded-2xl border bg-muted/15 transition-colors hover:bg-muted/30 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-ring"
                                    >
                                        <ArticleCover
                                            title={book.title}
                                            className="aspect-[16/10]"
                                        />
                                        <div className="flex flex-1 flex-col gap-3 p-6">
                                            <ArticleLanguageNotice
                                                resolvedLocale={
                                                    book.resolvedLocale
                                                }
                                            />
                                            <h2 className="font-serif text-2xl leading-snug break-words">
                                                {book.title}
                                            </h2>
                                            {book.summary && (
                                                <p className="line-clamp-3 text-sm text-muted-foreground">
                                                    {book.summary}
                                                </p>
                                            )}
                                            <p className="mt-auto flex flex-wrap gap-x-3 text-xs text-muted-foreground">
                                                <span>
                                                    {__(':count chapter(s)', {
                                                        count: String(
                                                            book.chapters_count,
                                                        ),
                                                    })}
                                                </span>
                                                <span>
                                                    {book.price === 0
                                                        ? __('Free')
                                                        : `¥${book.price}`}
                                                </span>
                                            </p>
                                        </div>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                    {(books.prev_page_url || books.next_page_url) && (
                        <nav className="mt-10 flex justify-between text-sm">
                            {books.prev_page_url ? (
                                <Link href={books.prev_page_url}>
                                    {__('Previous')}
                                </Link>
                            ) : (
                                <span />
                            )}
                            {books.next_page_url && (
                                <Link href={books.next_page_url}>
                                    {__('Next')}
                                </Link>
                            )}
                        </nav>
                    )}
                </main>
            </div>
        </>
    );
}
