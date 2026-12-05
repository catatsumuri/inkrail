import ArticleTitleHeader from '@/components/article-title-header';
import ArticlePublicationTime from '@/components/article-publication-time';
import { useEffect, useState } from 'react';
import ArticleLanguageNotice from '@/components/article-language-notice';
import { lang } from '@erag/lang-sync-inertia/react';
import {
    Form,
    Head,
    Link,
    router,
    setLayoutProps,
    usePage,
} from '@inertiajs/react';
import {
    ArrowLeft,
    CloudUpload,
    ExternalLink,
    Link2,
    PackageOpen,
    Pencil,
    Trash2,
} from 'lucide-react';
import { toast } from 'sonner';
import type { EditHeadingPayload } from '@/components/article-content';
import ArticleWithToc from '@/components/article-with-toc';
import TranslationStatus from '@/components/translation-status';
import { show as publicShow } from '@/actions/App/Http/Controllers/PublicArticleController';
import {
    destroy,
    edit,
    index,
    show,
} from '@/actions/App/Http/Controllers/ArticleController';
import ArticlePackageController from '@/actions/App/Http/Controllers/ArticlePackageController';
import ZennPushController from '@/actions/App/Http/Controllers/ZennPushController';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { findHeadingOffset } from '@/lib/heading-offset';
import type { Article } from '@/types/article';
import { useClipboard } from '@/hooks/use-clipboard';

export default function Show({
    article,
    canPushToZenn,
    stats,
    githubSourceDeletion,
}: {
    article: Article;
    canPushToZenn: boolean;
    stats: {
        page_views: number;
        referrers: { host: string; count: number }[];
    };
    githubSourceDeletion: {
        repository: string;
        branch: string;
        path: string;
        confirmation: string;
    } | null;
}) {
    const { __ } = lang();
    const { locale } = usePage().props;
    const [saveDialogOpen, setSaveDialogOpen] = useState(false);
    const [deleteGithubSource, setDeleteGithubSource] = useState(false);
    const [saving, setSaving] = useState(false);
    const [saveLogs, setSaveLogs] = useState<string[]>([]);
    const [canRecreate, setCanRecreate] = useState(false);
    async function saveToGitHub(recreate = false) {
        if (saving) return;
        setSaving(true);
        setSaveLogs([]);
        setCanRecreate(false);
        let complete = false;
        try {
            const token = document.cookie
                .split('; ')
                .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
                ?.slice(11);
            const response = await fetch(
                ZennPushController.url(
                    article.id,
                    recreate ? { query: { recreate: 1 } } : undefined,
                ),
                {
                    method: 'POST',
                    headers: {
                        Accept: 'text/event-stream',
                        'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
                    },
                },
            );
            if (
                !response.ok ||
                !response.body ||
                !response.headers
                    .get('content-type')
                    ?.includes('text/event-stream')
            )
                throw new Error();
            const reader = response.body
                .pipeThrough(new TextDecoderStream())
                .getReader();
            let buffer = '';
            for (;;) {
                const { value, done } = await reader.read();
                if (done) break;
                buffer += value;
                let boundary;
                while ((boundary = buffer.indexOf('\n\n')) >= 0) {
                    const frame = buffer.slice(0, boundary);
                    buffer = buffer.slice(boundary + 2);
                    const data = frame
                        .split('\n')
                        .find((line) => line.startsWith('data: '));
                    if (!data) continue;
                    const entry = JSON.parse(data.slice(6)) as {
                        message: string;
                        time: string;
                        code?: string;
                    };
                    if (entry.code === 'remote_missing') setCanRecreate(true);
                    setSaveLogs((logs) => [
                        ...logs,
                        `${new Date(entry.time).toLocaleTimeString()} ${__(entry.message)}`,
                    ]);
                    if (frame.startsWith('event: result')) complete = true;
                }
            }
            if (!complete) throw new Error();
        } catch {
            setSaveLogs((logs) => [
                ...logs,
                __('Could not confirm the save result.'),
            ]);
        } finally {
            setSaving(false);
        }
    }
    const [, copy] = useClipboard();

    async function copyPublicUrl() {
        const url = new URL(
            publicShow.url(article.slug),
            window.location.origin,
        );
        if (await copy(url.href)) {
            toast.success(__('Public URL copied.'));
        } else {
            toast.error(
                __(
                    'Could not copy the URL. Open the public page and copy its address.',
                ),
            );
        }
    }
    useEffect(() => {
        const hash = window.location.hash.slice(1);
        if (hash === '') {
            return;
        }
        const id = decodeURIComponent(hash);
        const timers = [0, 100, 300, 600, 1000].map((delay) =>
            window.setTimeout(() => {
                const target = document.getElementById(id);
                if (target && target.getBoundingClientRect().top > 100) {
                    target.scrollIntoView();
                }
            }, delay),
        );

        return () => timers.forEach(window.clearTimeout);
    }, []);
    function editHeading({ level, text, id }: EditHeadingPayload) {
        const jump = findHeadingOffset(article.content, text, level);

        router.visit(
            edit(article.id, {
                query: {
                    ...(article.resolvedLocale
                        ? { locale: article.resolvedLocale }
                        : {}),
                    ...(jump === null ? {} : { jump }),
                    ...(id === ''
                        ? {}
                        : {
                              return_heading: id,
                              return_to: window.location.pathname,
                          }),
                },
            }),
        );
    }
    setLayoutProps({
        breadcrumbs: [
            {
                title: __(article.is_sandbox ? 'Sandbox' : 'My articles'),
                href: article.is_sandbox
                    ? index({ query: { namespace: 'sandbox' } })
                    : index(),
            },
            { title: article.title, href: show(article.id) },
        ],
    });
    return (
        <>
            <Head title={article.title} />
            <div className="mx-auto w-full max-w-4xl px-4 pt-6 pb-16 sm:px-8 sm:pt-10">
                <div className="mb-10 flex items-center justify-between gap-3">
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <Button asChild variant="ghost" size="icon">
                                <Link
                                    href={
                                        article.is_sandbox
                                            ? index({
                                                  query: {
                                                      namespace: 'sandbox',
                                                  },
                                              })
                                            : index()
                                    }
                                    aria-label={__(
                                        article.is_sandbox
                                            ? 'Back to sandbox'
                                            : 'Back to my articles',
                                    )}
                                >
                                    <ArrowLeft aria-hidden="true" />
                                </Link>
                            </Button>
                        </TooltipTrigger>
                        <TooltipContent>
                            {__(
                                article.is_sandbox
                                    ? 'Back to sandbox'
                                    : 'Back to my articles',
                            )}
                        </TooltipContent>
                    </Tooltip>
                    <div className="flex items-center gap-1 text-muted-foreground">
                        {article.publication_status === 'published' && (
                            <>
                                <Tooltip>
                                    <TooltipTrigger asChild>
                                        <Button
                                            asChild
                                            variant="ghost"
                                            size="sm"
                                        >
                                            <Link
                                                href={publicShow(article.slug)}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                aria-label={__(
                                                    'View public page',
                                                )}
                                            >
                                                <ExternalLink aria-hidden="true" />
                                                {__('View public page')}
                                            </Link>
                                        </Button>
                                    </TooltipTrigger>
                                    <TooltipContent>
                                        {__('View public page')}
                                    </TooltipContent>
                                </Tooltip>
                                <Tooltip>
                                    <TooltipTrigger asChild>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={__('Copy public URL')}
                                            onClick={() => void copyPublicUrl()}
                                        >
                                            <Link2 aria-hidden="true" />
                                        </Button>
                                    </TooltipTrigger>
                                    <TooltipContent>
                                        {__('Copy public URL')}
                                    </TooltipContent>
                                </Tooltip>
                                <span
                                    aria-hidden="true"
                                    className="mx-2 h-4 border-l"
                                />
                            </>
                        )}
                        {canPushToZenn && (
                            <Dialog
                                open={saveDialogOpen}
                                onOpenChange={(open) => {
                                    if (saving) return;
                                    setSaveDialogOpen(open);
                                    if (!open) {
                                        setSaveLogs([]);
                                        setCanRecreate(false);
                                    }
                                }}
                            >
                                <Tooltip>
                                    <TooltipTrigger asChild>
                                        <DialogTrigger asChild>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label={__(
                                                    'Save to GitHub',
                                                )}
                                            >
                                                <CloudUpload aria-hidden="true" />
                                            </Button>
                                        </DialogTrigger>
                                    </TooltipTrigger>
                                    <TooltipContent>
                                        {__('Save to GitHub')}
                                    </TooltipContent>
                                </Tooltip>
                                <DialogContent
                                    onEscapeKeyDown={(event) => {
                                        if (saving) event.preventDefault();
                                    }}
                                    onInteractOutside={(event) => {
                                        if (saving) event.preventDefault();
                                    }}
                                >
                                    <DialogTitle>
                                        {__('Save this article to GitHub?')}
                                    </DialogTitle>
                                    <DialogDescription>
                                        {__(
                                            article.is_published
                                                ? 'The Japanese version will be saved to the configured GitHub repository with published status. If the repository is connected to Zenn, this may publish or update the article on Zenn.'
                                                : 'The Japanese version will be saved to the configured GitHub repository with draft status. If the repository is connected to Zenn, this status will also be reflected on Zenn.',
                                        )}
                                    </DialogDescription>
                                    <p className="text-sm text-muted-foreground">
                                        {__(
                                            'Publication dates are sent to Zenn in Japan time. Zenn may restrict changes to an existing publication date.',
                                        )}
                                    </p>
                                    {article.published_at && (
                                        <p>
                                            {new Intl.DateTimeFormat(locale, {
                                                timeZone: 'Asia/Tokyo',
                                                dateStyle: 'medium',
                                                timeStyle: 'short',
                                            }).format(
                                                new Date(article.published_at),
                                            )}{' '}
                                            JST
                                        </p>
                                    )}
                                    <pre
                                        role="log"
                                        aria-live="polite"
                                        className="max-h-72 overflow-auto text-xs whitespace-pre-wrap"
                                    >
                                        {saveLogs.join('\n')}
                                    </pre>
                                    <DialogFooter>
                                        <DialogClose asChild>
                                            <Button
                                                disabled={saving}
                                                variant="secondary"
                                            >
                                                {__('Close')}
                                            </Button>
                                        </DialogClose>
                                        {canRecreate ? (
                                            <Button
                                                disabled={saving}
                                                onClick={() =>
                                                    saveToGitHub(true)
                                                }
                                            >
                                                {__('Create the file again')}
                                            </Button>
                                        ) : (
                                            <Button
                                                disabled={
                                                    saving ||
                                                    saveLogs.length > 0
                                                }
                                                onClick={() => saveToGitHub()}
                                            >
                                                {__('Save to GitHub')}
                                            </Button>
                                        )}
                                    </DialogFooter>
                                </DialogContent>
                            </Dialog>
                        )}
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <Button asChild variant="ghost" size="icon">
                                    <a
                                        href={ArticlePackageController.export.url(
                                            article.id,
                                        )}
                                        aria-label={__(
                                            'Export article package',
                                        )}
                                    >
                                        <PackageOpen aria-hidden="true" />
                                    </a>
                                </Button>
                            </TooltipTrigger>
                            <TooltipContent>
                                {__('Export article package')}
                            </TooltipContent>
                        </Tooltip>
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <Button asChild variant="ghost" size="icon">
                                    <Link
                                        href={edit(article.id)}
                                        aria-label={__('Edit article')}
                                    >
                                        <Pencil aria-hidden="true" />
                                    </Link>
                                </Button>
                            </TooltipTrigger>
                            <TooltipContent>
                                {__('Edit article')}
                            </TooltipContent>
                        </Tooltip>
                        <Dialog
                            onOpenChange={() => setDeleteGithubSource(false)}
                        >
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <DialogTrigger asChild>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="hover:bg-destructive/10 hover:text-destructive"
                                            aria-label={__('Delete article')}
                                        >
                                            <Trash2 aria-hidden="true" />
                                        </Button>
                                    </DialogTrigger>
                                </TooltipTrigger>
                                <TooltipContent>
                                    {__('Delete article')}
                                </TooltipContent>
                            </Tooltip>
                            <DialogContent>
                                <DialogTitle>
                                    {__('Delete this article?')}
                                </DialogTitle>
                                <DialogDescription>
                                    {__(
                                        'This article will be permanently deleted. This cannot be undone.',
                                    )}
                                </DialogDescription>
                                <Form {...destroy.form(article.id)}>
                                    {({ processing, errors }) => (
                                        <>
                                            {githubSourceDeletion && (
                                                <div className="my-4 space-y-3">
                                                    <label className="flex items-start gap-2">
                                                        <Checkbox
                                                            name="delete_github_source"
                                                            value="1"
                                                            checked={
                                                                deleteGithubSource
                                                            }
                                                            onCheckedChange={(
                                                                checked,
                                                            ) =>
                                                                setDeleteGithubSource(
                                                                    checked ===
                                                                        true,
                                                                )
                                                            }
                                                            disabled={
                                                                processing
                                                            }
                                                        />
                                                        <span>
                                                            {__(
                                                                'Also delete the source file from GitHub',
                                                            )}
                                                        </span>
                                                    </label>
                                                    <p className="text-sm break-all">
                                                        {
                                                            githubSourceDeletion.repository
                                                        }{' '}
                                                        /{' '}
                                                        {
                                                            githubSourceDeletion.branch
                                                        }
                                                        <br />
                                                        {
                                                            githubSourceDeletion.path
                                                        }
                                                    </p>
                                                    <p className="text-sm text-muted-foreground">
                                                        {__(
                                                            'Only this Markdown file will be deleted. Shared images and other articles will be kept. If the file is already absent, only the local document will be deleted. GitHub commit history will remain.',
                                                        )}
                                                    </p>
                                                    <input
                                                        type="hidden"
                                                        name="source_confirmation"
                                                        value={
                                                            githubSourceDeletion.confirmation
                                                        }
                                                    />
                                                </div>
                                            )}
                                            {(errors.delete_github_source ||
                                                errors.source_confirmation) && (
                                                <p
                                                    role="alert"
                                                    className="my-4 text-sm text-destructive"
                                                >
                                                    {errors.delete_github_source ||
                                                        errors.source_confirmation}
                                                </p>
                                            )}
                                            <DialogFooter className="gap-2">
                                                <DialogClose asChild>
                                                    <Button
                                                        type="button"
                                                        variant="secondary"
                                                    >
                                                        {__('Cancel')}
                                                    </Button>
                                                </DialogClose>
                                                <Button
                                                    type="submit"
                                                    variant="destructive"
                                                    disabled={processing}
                                                >
                                                    {__(
                                                        deleteGithubSource
                                                            ? 'Delete document and GitHub source'
                                                            : 'Delete article',
                                                    )}
                                                </Button>
                                            </DialogFooter>
                                        </>
                                    )}
                                </Form>
                            </DialogContent>
                        </Dialog>
                    </div>
                </div>
                <article className="min-w-0">
                    <header className="space-y-5 border-b pb-8">
                        <div className="flex min-w-0 items-center gap-3">
                            <Badge
                                variant="secondary"
                                className="shrink-0 gap-1.5 font-normal"
                            >
                                <span
                                    aria-hidden="true"
                                    className={`size-1.5 rounded-full ${article.is_published ? 'bg-emerald-600 dark:bg-emerald-400' : 'bg-muted-foreground/60'}`}
                                />
                                {__(
                                    article.is_published
                                        ? article.publication_status ===
                                          'scheduled'
                                            ? 'Scheduled'
                                            : 'Published'
                                        : 'Draft',
                                )}
                            </Badge>
                            <span
                                className="truncate text-xs text-muted-foreground"
                                title={article.slug}
                            >
                                {article.slug}
                            </span>
                        </div>
                        <ArticleTitleHeader
                            title={article.title}
                            src={article.eyecatch_url}
                        />
                        {article.topics && article.topics.length > 0 && (
                            <div className="flex flex-wrap gap-2">
                                {article.topics.map((topic) => (
                                    <Link
                                        key={topic}
                                        href={index({
                                            query: {
                                                topic,
                                                ...(article.is_sandbox
                                                    ? { namespace: 'sandbox' }
                                                    : {}),
                                            },
                                        })}
                                        className="rounded-full border px-3 py-1 text-xs break-all text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                    >
                                        {topic}
                                    </Link>
                                ))}
                            </div>
                        )}
                        {article.published_at && (
                            <div className="flex flex-wrap items-baseline gap-x-2 text-sm text-muted-foreground">
                                <span>
                                    {__(
                                        article.publication_status ===
                                            'scheduled'
                                            ? 'Scheduled publication:'
                                            : 'Published at:',
                                    )}
                                </span>
                                <ArticlePublicationTime
                                    date={article.published_at}
                                    scheduled={
                                        article.publication_status ===
                                        'scheduled'
                                    }
                                />
                            </div>
                        )}
                        {!article.is_sandbox && (
                            <ArticleLanguageNotice
                                resolvedLocale={article.resolvedLocale}
                            />
                        )}
                        {!article.is_sandbox && (
                            <TranslationStatus
                                articleId={article.id}
                                states={article.translationStatus}
                            />
                        )}
                        {!article.is_published && !article.is_sandbox && (
                            <p className="text-sm text-muted-foreground">
                                {__(
                                    'This draft is only visible to you. Publish it to share its URL.',
                                )}
                            </p>
                        )}
                        {article.publication_status === 'published' && (
                            <section
                                aria-label={__('Views')}
                                className="space-y-2 text-sm"
                            >
                                <p>
                                    <span className="font-medium tabular-nums">
                                        {stats.page_views.toLocaleString()}
                                    </span>{' '}
                                    <span className="text-muted-foreground">
                                        {__('views')}
                                    </span>
                                </p>
                                {stats.referrers.length > 0 ? (
                                    <ul className="space-y-1 text-muted-foreground">
                                        {stats.referrers.map((referrer) => (
                                            <li
                                                key={referrer.host}
                                                className="flex justify-between gap-4"
                                            >
                                                <span className="truncate">
                                                    {referrer.host}
                                                </span>
                                                <span className="tabular-nums">
                                                    {referrer.count.toLocaleString()}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                ) : (
                                    <p className="text-muted-foreground">
                                        {__('No referrer data yet.')}
                                    </p>
                                )}
                            </section>
                        )}
                    </header>
                    <div className="pt-8">
                        <ArticleWithToc
                            layout="withAppSidebar"
                            content={article.content}
                            onEditHeading={editHeading}
                            syntax={
                                article.slug === 'showcase-zenn'
                                    ? 'zenn'
                                    : 'all'
                            }
                        />
                    </div>
                </article>
            </div>
        </>
    );
}
