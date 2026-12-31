import { lang } from '@erag/lang-sync-inertia/react';
import { Head, Link, setLayoutProps } from '@inertiajs/react';
import { BookOpen, Plus } from 'lucide-react';
import {
    create,
    index,
    show,
} from '@/actions/App/Http/Controllers/BookController';
import ArticlePackageImport from '@/components/article-package-import';
import ArticleCover from '@/components/article-cover';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type Book = {
    id: number;
    slug: string;
    title: string;
    summary: string | null;
    topics: string[];
    is_published: boolean;
    cover_url: string | null;
};

export default function BooksIndex({
    books,
    packageDataLimitMiB,
}: {
    books: Book[];
    packageDataLimitMiB: number;
}) {
    const { __ } = lang();

    setLayoutProps({
        breadcrumbs: [{ title: __('Books'), href: index() }],
    });

    const createButton = (
        <div className="flex flex-wrap items-center gap-2">
            <ArticlePackageImport
                kind="book"
                dataLimitMiB={packageDataLimitMiB}
            />
            <Button asChild>
                <Link href={create()}>
                    <Plus aria-hidden="true" />
                    {__('Create book')}
                </Link>
            </Button>
        </div>
    );

    return (
        <>
            <Head title={__('Books')} />
            <div className="mx-auto flex w-full max-w-page flex-col gap-6 px-4 pt-8 pb-16 sm:px-8 sm:pt-12">
                <header className="flex flex-wrap items-center justify-between gap-4">
                    <h1 className="text-3xl font-semibold tracking-tight">
                        {__('Books')}
                    </h1>
                    {createButton}
                </header>
                {books.length === 0 ? (
                    <div className="flex flex-col items-center gap-4 py-16 text-center">
                        <BookOpen className="size-12 text-muted-foreground" />
                        <p className="text-muted-foreground">
                            {__('No books yet.')}
                        </p>
                    </div>
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {books.map((book) => (
                            <li key={book.id} className="flex gap-4 p-4">
                                {book.cover_url ? (
                                    <ArticleCover
                                        src={book.cover_url}
                                        title={book.title}
                                        className="aspect-[5/7] w-16 shrink-0 rounded border"
                                    />
                                ) : (
                                    <div
                                        className="flex aspect-[5/7] w-16 shrink-0 items-center justify-center rounded border border-dashed bg-muted/40 text-muted-foreground"
                                        title={__('No cover image')}
                                    >
                                        <BookOpen
                                            className="size-5"
                                            aria-hidden="true"
                                        />
                                    </div>
                                )}
                                <div className="min-w-0 space-y-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Link
                                            href={show(book.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {book.title}
                                        </Link>
                                        <Badge
                                            variant={
                                                book.is_published
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                        >
                                            {__(
                                                book.is_published
                                                    ? 'Published'
                                                    : 'Draft',
                                            )}
                                        </Badge>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {book.slug}
                                    </p>
                                    {book.summary && (
                                        <p className="text-sm text-muted-foreground">
                                            {book.summary}
                                        </p>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
