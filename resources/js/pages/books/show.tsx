import { lang } from '@erag/lang-sync-inertia/react';
import { Head, Link, setLayoutProps } from '@inertiajs/react';
import { ArrowLeft, PackageOpen, Plus, Settings } from 'lucide-react';
import { create as createChapter } from '@/actions/App/Http/Controllers/BookChapterController';
import {
    edit,
    index,
    show,
} from '@/actions/App/Http/Controllers/BookController';
import BookCoverUploader from '@/components/book-cover-uploader';
import BookPackageController from '@/actions/App/Http/Controllers/BookPackageController';
import BookZennPush from '@/components/book-zenn-push';
import BookChapterList, {
    type BookChapterItem,
} from '@/components/book-chapter-list';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type Book = {
    id: number;
    slug: string;
    title: string;
    summary: string | null;
    cover_url: string | null;
    topics: string[];
    toc_depth: number;
    price: number;
    is_published: boolean;
};

const tocDepthLabels = [
    'Hidden',
    'Up to h1 headings',
    'Up to h2 headings',
    'Up to h3 headings',
];

export default function BooksShow({
    book,
    chapters,
    canPushToZenn,
    zennBlocker,
}: {
    book: Book;
    chapters: BookChapterItem[];
    canPushToZenn: boolean;
    zennBlocker: string | null;
}) {
    const { __ } = lang();

    setLayoutProps({
        breadcrumbs: [
            { title: __('Books'), href: index() },
            { title: book.title, href: show(book.id) },
        ],
    });

    return (
        <>
            <Head title={book.title} />
            <div className="mx-auto flex w-full max-w-page flex-col gap-8 px-4 pt-8 pb-16 sm:px-8 sm:pt-12">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Button asChild variant="ghost" size="sm">
                        <Link href={index()}>
                            <ArrowLeft aria-hidden="true" />
                            {__('Back to books')}
                        </Link>
                    </Button>
                    <div className="flex items-center gap-2">
                        {canPushToZenn && (
                            <BookZennPush
                                bookId={book.id}
                                blocker={zennBlocker}
                            />
                        )}
                        <Button asChild variant="outline" size="sm">
                            <a href={BookPackageController.export.url(book.id)}>
                                <PackageOpen aria-hidden="true" />
                                {__('Export book package')}
                            </a>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link href={edit(book.id)}>
                                <Settings aria-hidden="true" />
                                {__('Edit settings')}
                            </Link>
                        </Button>
                    </div>
                </div>

                <header className="flex flex-col gap-6 sm:flex-row">
                    <BookCoverUploader
                        bookId={book.id}
                        title={book.title}
                        coverUrl={book.cover_url}
                    />
                    <div className="space-y-3">
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-3xl font-semibold tracking-tight">
                                {book.title}
                            </h1>
                            <Badge
                                variant={
                                    book.is_published ? 'default' : 'outline'
                                }
                            >
                                {__(book.is_published ? 'Published' : 'Draft')}
                            </Badge>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            {book.slug}
                        </p>
                        <p className="text-muted-foreground">
                            {book.summary || __('No summary.')}
                        </p>
                        {book.topics.length > 0 && (
                            <div className="flex flex-wrap gap-1">
                                {book.topics.map((topic) => (
                                    <Badge key={topic} variant="secondary">
                                        {topic}
                                    </Badge>
                                ))}
                            </div>
                        )}
                    </div>
                </header>

                <section className="space-y-3">
                    <div className="flex items-center justify-between gap-4">
                        <h2 className="text-xl font-semibold">
                            {__('Chapters')}
                        </h2>
                        <Button asChild size="sm">
                            <Link href={createChapter(book.id)}>
                                <Plus aria-hidden="true" />
                                {__('Add chapter')}
                            </Link>
                        </Button>
                    </div>
                    {chapters.length === 0 ? (
                        <p className="rounded-lg border border-dashed py-10 text-center text-muted-foreground">
                            {__('No chapters yet.')}
                        </p>
                    ) : (
                        <BookChapterList
                            key={chapters.map((chapter) => chapter.id).join()}
                            bookId={book.id}
                            chapters={chapters}
                        />
                    )}
                </section>

                <section className="space-y-3">
                    <h2 className="text-xl font-semibold">
                        {__('Book settings')}
                    </h2>
                    <dl className="grid gap-px overflow-hidden rounded-lg border bg-border sm:grid-cols-2">
                        <div className="bg-background p-4">
                            <dt className="text-sm text-muted-foreground">
                                {__('Table of contents depth')}
                            </dt>
                            <dd className="font-medium">
                                {__(tocDepthLabels[book.toc_depth] ?? 'Hidden')}
                            </dd>
                        </div>
                        <div className="bg-background p-4">
                            <dt className="text-sm text-muted-foreground">
                                {__('Price')}
                            </dt>
                            <dd className="font-medium">
                                {book.price === 0
                                    ? __('Free')
                                    : `¥${book.price.toLocaleString()}`}
                            </dd>
                        </div>
                    </dl>
                </section>
            </div>
        </>
    );
}
