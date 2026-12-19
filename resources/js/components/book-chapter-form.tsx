import { lang } from '@erag/lang-sync-inertia/react';
import { Form, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    store,
    update,
} from '@/actions/App/Http/Controllers/BookChapterController';
import { show } from '@/actions/App/Http/Controllers/BookController';
import InputError from '@/components/input-error';
import LanguageToggle from '@/components/language-toggle';
import MarkdownEditor from '@/components/markdown-editor';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type BookChapterFormChapter = {
    id: number;
    slug: string;
    free: boolean;
    translations: Record<string, { title: string; content: string }>;
};

export default function BookChapterForm({
    book,
    chapter,
}: {
    book: { id: number };
    chapter?: BookChapterFormChapter;
}) {
    const { __ } = lang();
    const { locale, articleLocales } = usePage().props;
    const [editingLocale, setEditingLocale] = useState(
        articleLocales.includes(locale) ? locale : articleLocales[0],
    );
    const [free, setFree] = useState(chapter?.free ?? false);

    return (
        <Form
            {...(chapter
                ? update.form({ book: book.id, chapter: chapter.id })
                : store.form(book.id))}
            transform={(data) => ({ ...data, free })}
            options={{ preserveScroll: true }}
            className="space-y-6"
        >
            {({ errors, processing, recentlySuccessful }) => (
                <>
                    <LanguageToggle
                        locales={articleLocales}
                        value={editingLocale}
                        onValueChange={setEditingLocale}
                        label={__('Chapter language')}
                    />
                    <InputError message={errors.translations} />
                    {articleLocales.map((language) => (
                        <div
                            key={language}
                            hidden={editingLocale !== language}
                            className="space-y-6"
                        >
                            <div className="grid max-w-3xl gap-2">
                                <Label htmlFor={`title-${language}`}>
                                    {__('Title')}
                                </Label>
                                <Input
                                    id={`title-${language}`}
                                    name={`translations[${language}][title]`}
                                    defaultValue={
                                        chapter?.translations[language]
                                            ?.title ?? ''
                                    }
                                    maxLength={255}
                                />
                                <InputError
                                    message={
                                        errors[`translations.${language}.title`]
                                    }
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor={`content-${language}`}>
                                    {__('Content')}
                                </Label>
                                <MarkdownEditor
                                    id={`content-${language}`}
                                    name={`translations[${language}][content]`}
                                    defaultValue={
                                        chapter?.translations[language]
                                            ?.content ?? ''
                                    }
                                    invalid={Boolean(
                                        errors[
                                            `translations.${language}.content`
                                        ],
                                    )}
                                    syntax="zenn"
                                />
                                <InputError
                                    message={
                                        errors[
                                            `translations.${language}.content`
                                        ]
                                    }
                                />
                            </div>
                        </div>
                    ))}
                    <div className="grid max-w-3xl gap-2">
                        <Label htmlFor="slug">{__('Slug')}</Label>
                        <Input
                            id="slug"
                            name="slug"
                            defaultValue={chapter?.slug}
                            maxLength={50}
                            aria-invalid={Boolean(errors.slug)}
                        />
                        <p className="text-xs text-muted-foreground">
                            {__(
                                'a-z, 0-9, hyphen and underscore, up to 50 characters. Leave blank to generate one.',
                            )}
                        </p>
                        <InputError message={errors.slug} />
                    </div>
                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="free"
                            checked={free}
                            onCheckedChange={(checked) =>
                                setFree(checked === true)
                            }
                        />
                        <Label htmlFor="free">{__('Free chapter')}</Label>
                    </div>
                    <div className="flex items-center gap-2">
                        <Button type="submit" disabled={processing}>
                            {__('Save')}
                        </Button>
                        <Button asChild variant="ghost">
                            <Link href={show(book.id)}>
                                {__('Back to book')}
                            </Link>
                        </Button>
                        {recentlySuccessful && (
                            <span className="text-sm text-muted-foreground">
                                {__('Saved')}
                            </span>
                        )}
                    </div>
                </>
            )}
        </Form>
    );
}
