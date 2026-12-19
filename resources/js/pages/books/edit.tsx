import { lang } from '@erag/lang-sync-inertia/react';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/react';
import { useState } from 'react';
import {
    edit,
    index,
    show,
    update,
} from '@/actions/App/Http/Controllers/BookController';
import ArticleEyecatchInput from '@/components/article-eyecatch-input';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Book = {
    id: number;
    slug: string;
    cover: string | null;
    title: string;
    summary: string | null;
    topics: string[];
    is_published: boolean;
    toc_depth: number;
    price: number;
};

const tocDepthLabels = [
    'Hidden',
    'Up to h1 headings',
    'Up to h2 headings',
    'Up to h3 headings',
];

export default function BooksEdit({
    book,
    slugLocked,
}: {
    book: Book;
    slugLocked: boolean;
}) {
    const { __ } = lang();
    const [published, setPublished] = useState(book.is_published);
    const [uploadingCover, setUploadingCover] = useState(false);
    const title = __('Edit settings');

    setLayoutProps({
        breadcrumbs: [
            { title: __('Books'), href: index() },
            { title: book.title, href: show(book.id) },
            { title, href: edit(book.id) },
        ],
    });

    return (
        <>
            <Head title={`${title} - ${book.title}`} />
            <div className="w-full max-w-3xl space-y-6 px-4 py-6 sm:px-8 sm:py-10">
                <h1 className="text-xl font-semibold">{title}</h1>
                <Form
                    {...update.form(book.id)}
                    transform={({ topics_input, ...data }) => ({
                        ...data,
                        is_published: published,
                        topics: String(topics_input ?? '')
                            .split(',')
                            .map((topic) => topic.trim())
                            .filter(Boolean),
                    })}
                    className="space-y-6"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="title">{__('Title')}</Label>
                                <Input
                                    id="title"
                                    name="title"
                                    defaultValue={book.title}
                                    aria-invalid={Boolean(errors.title)}
                                />
                                <InputError message={errors.title} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="slug">{__('Slug')}</Label>
                                <Input
                                    id="slug"
                                    name="slug"
                                    defaultValue={book.slug}
                                    readOnly={slugLocked}
                                    aria-invalid={Boolean(errors.slug)}
                                />
                                <p className="text-xs text-muted-foreground">
                                    {__(
                                        slugLocked
                                            ? 'The slug of a book that was sent to GitHub cannot be changed.'
                                            : 'Changing the slug changes the URL of the book. Links to the old URL stop working.',
                                    )}
                                </p>
                                <InputError message={errors.slug} />
                            </div>
                            <ArticleEyecatchInput
                                name="cover"
                                defaultValue={book.cover}
                                error={errors.cover}
                                onUploadingChange={setUploadingCover}
                            />
                            <div className="grid gap-2">
                                <Label htmlFor="summary">{__('Summary')}</Label>
                                <textarea
                                    id="summary"
                                    name="summary"
                                    rows={4}
                                    defaultValue={book.summary ?? ''}
                                    className="min-h-24 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                />
                                <InputError message={errors.summary} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="topics">{__('Topics')}</Label>
                                <Input
                                    id="topics"
                                    name="topics_input"
                                    defaultValue={book.topics.join(', ')}
                                    placeholder="zenn, github"
                                />
                                <p className="text-xs text-muted-foreground">
                                    {__('Comma separated, up to 5.')}
                                </p>
                                <InputError
                                    message={
                                        errors.topics ??
                                        Object.entries(errors).find(([key]) =>
                                            key.startsWith('topics.'),
                                        )?.[1]
                                    }
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="toc_depth">
                                    {__('Table of contents depth')}
                                </Label>
                                <select
                                    id="toc_depth"
                                    name="toc_depth"
                                    defaultValue={book.toc_depth}
                                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                >
                                    {tocDepthLabels.map((label, depth) => (
                                        <option key={depth} value={depth}>
                                            {__(label)}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.toc_depth} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="price">{__('Price')}</Label>
                                <Input
                                    id="price"
                                    name="price"
                                    type="number"
                                    min={0}
                                    max={5000}
                                    step={100}
                                    defaultValue={book.price}
                                    aria-invalid={Boolean(errors.price)}
                                />
                                <p className="text-xs text-muted-foreground">
                                    {__(
                                        '0 for free, or 200 to 5000 in steps of 100.',
                                    )}
                                </p>
                                <InputError message={errors.price} />
                            </div>
                            <div className="flex items-center gap-2">
                                <Checkbox
                                    id="published"
                                    checked={published}
                                    onCheckedChange={(checked) =>
                                        setPublished(checked === true)
                                    }
                                />
                                <Label htmlFor="published">
                                    {__('Published')}
                                </Label>
                            </div>
                            <div className="flex items-center gap-2">
                                <Button
                                    type="submit"
                                    disabled={processing || uploadingCover}
                                >
                                    {__('Save')}
                                </Button>
                                <Button asChild variant="ghost">
                                    <Link href={show(book.id)}>
                                        {__('Cancel')}
                                    </Link>
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}
