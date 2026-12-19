import { lang } from '@erag/lang-sync-inertia/react';
import { Head, Link, setLayoutProps } from '@inertiajs/react';
import { BookOpen, Plus } from 'lucide-react';
import {
    create,
    index,
    show,
} from '@/actions/App/Http/Controllers/BookController';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type Book = {
    id: number;
    slug: string;
    title: string;
    summary: string | null;
    topics: string[];
    is_published: boolean;
};

export default function BooksIndex({ books }: { books: Book[] }) {
    const { __ } = lang();

    setLayoutProps({
        breadcrumbs: [{ title: __('Books'), href: index() }],
    });

    const createButton = (
        <Button asChild>
            <Link href={create()}>
                <Plus aria-hidden="true" />
                {__('Create book')}
            </Link>
        </Button>
    );

    return (
        <>
            <Head title={__('Books')} />
            <div className="mx-auto flex w-full max-w-5xl flex-col gap-6 px-4 pt-8 pb-16 sm:px-8 sm:pt-12">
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
                            <li key={book.id} className="space-y-1 p-4">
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
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
