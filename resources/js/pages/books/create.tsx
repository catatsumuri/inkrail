import { lang } from '@erag/lang-sync-inertia/react';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/react';
import { useState } from 'react';
import {
    create,
    index,
    store,
} from '@/actions/App/Http/Controllers/BookController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export default function BooksCreate() {
    const { __ } = lang();
    const [published, setPublished] = useState(false);
    const title = __('Create book');

    setLayoutProps({
        breadcrumbs: [
            { title: __('Books'), href: index() },
            { title, href: create() },
        ],
    });

    return (
        <>
            <Head title={title} />
            <div className="w-full max-w-3xl space-y-6 px-4 py-6 sm:px-8 sm:py-10">
                <h1 className="text-xl font-semibold">{title}</h1>
                <Form
                    {...store.form()}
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
                                    aria-invalid={Boolean(errors.title)}
                                />
                                <InputError message={errors.title} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="slug">{__('Slug')}</Label>
                                <Input
                                    id="slug"
                                    name="slug"
                                    aria-invalid={Boolean(errors.slug)}
                                />
                                <p className="text-xs text-muted-foreground">
                                    {__(
                                        '12 to 50 characters: a-z, 0-9, hyphen and underscore. Leave blank to generate one.',
                                    )}
                                </p>
                                <InputError message={errors.slug} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="summary">
                                    {__('Summary')}
                                </Label>
                                <textarea
                                    id="summary"
                                    name="summary"
                                    rows={4}
                                    className="min-h-24 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                />
                                <InputError message={errors.summary} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="topics">{__('Topics')}</Label>
                                <Input
                                    id="topics"
                                    name="topics_input"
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
                                <Button type="submit" disabled={processing}>
                                    {__('Create book')}
                                </Button>
                                <Button asChild variant="ghost">
                                    <Link href={index()}>{__('Cancel')}</Link>
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}
