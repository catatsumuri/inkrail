import { lang } from '@erag/lang-sync-inertia/react';
import { Head, setLayoutProps } from '@inertiajs/react';
import { edit } from '@/actions/App/Http/Controllers/BookChapterController';
import { index, show } from '@/actions/App/Http/Controllers/BookController';
import BookChapterForm, {
    type BookChapterFormChapter,
} from '@/components/book-chapter-form';

export default function BookChaptersEdit({
    book,
    chapter,
}: {
    book: { id: number; title: string };
    chapter: BookChapterFormChapter;
}) {
    const { __ } = lang();
    const title = __('Edit chapter');

    setLayoutProps({
        breadcrumbs: [
            { title: __('Books'), href: index() },
            { title: book.title, href: show(book.id) },
            {
                title,
                href: edit({ book: book.id, chapter: chapter.id }),
            },
        ],
    });

    return (
        <>
            <Head title={`${title} - ${book.title}`} />
            <div className="w-full space-y-6 px-4 py-6 sm:px-8 sm:py-10">
                <h1 className="text-xl font-semibold">{title}</h1>
                <BookChapterForm book={book} chapter={chapter} />
            </div>
        </>
    );
}
