import { lang } from '@erag/lang-sync-inertia/react';
import { Head, setLayoutProps } from '@inertiajs/react';
import { create } from '@/actions/App/Http/Controllers/BookChapterController';
import { index, show } from '@/actions/App/Http/Controllers/BookController';
import BookChapterForm from '@/components/book-chapter-form';

export default function BookChaptersCreate({
    book,
}: {
    book: { id: number; title: string };
}) {
    const { __ } = lang();
    const title = __('New chapter');

    setLayoutProps({
        breadcrumbs: [
            { title: __('Books'), href: index() },
            { title: book.title, href: show(book.id) },
            { title, href: create(book.id) },
        ],
    });

    return (
        <>
            <Head title={title} />
            <div className="w-full space-y-6 px-4 py-6 sm:px-8 sm:py-10">
                <h1 className="text-xl font-semibold">{title}</h1>
                <BookChapterForm book={book} />
            </div>
        </>
    );
}
