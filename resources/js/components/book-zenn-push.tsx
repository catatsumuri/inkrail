import { lang } from '@erag/lang-sync-inertia/react';
import { router } from '@inertiajs/react';
import { CloudUpload } from 'lucide-react';
import { useState } from 'react';
import BookZennPushController from '@/actions/App/Http/Controllers/BookZennPushController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';

export default function BookZennPush({
    bookId,
    blocker,
}: {
    bookId: number;
    blocker: string | null;
}) {
    const { __ } = lang();
    const [open, setOpen] = useState(false);
    const [saving, setSaving] = useState(false);
    const [logs, setLogs] = useState<string[]>([]);
    const [canRecreate, setCanRecreate] = useState(false);

    async function saveToGitHub(recreate = false) {
        if (saving) return;
        setSaving(true);
        setLogs([]);
        setCanRecreate(false);
        let complete = false;
        try {
            const token = document.cookie
                .split('; ')
                .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
                ?.slice(11);
            const response = await fetch(
                BookZennPushController.url(
                    bookId,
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
                    setLogs((current) => [
                        ...current,
                        `${new Date(entry.time).toLocaleTimeString()} ${__(entry.message)}`,
                    ]);
                    if (frame.startsWith('event: result')) complete = true;
                }
            }
            if (!complete) throw new Error();
            router.reload({ only: ['book', 'zennBlocker'] });
        } catch {
            setLogs((current) => [
                ...current,
                __('Could not confirm the save result.'),
            ]);
        } finally {
            setSaving(false);
        }
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (saving) return;
                setOpen(next);
                if (!next) {
                    setLogs([]);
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
                            aria-label={__('Save to GitHub')}
                        >
                            <CloudUpload aria-hidden="true" />
                        </Button>
                    </DialogTrigger>
                </TooltipTrigger>
                <TooltipContent>{__('Save to GitHub')}</TooltipContent>
            </Tooltip>
            <DialogContent
                onEscapeKeyDown={(event) => {
                    if (saving) event.preventDefault();
                }}
                onInteractOutside={(event) => {
                    if (saving) event.preventDefault();
                }}
            >
                <DialogTitle>{__('Save this book to GitHub?')}</DialogTitle>
                <DialogDescription>
                    {__(
                        'The Japanese version of the book and its chapters will be saved to the configured GitHub repository as a draft. Chapters removed from the book are removed from the repository too.',
                    )}
                </DialogDescription>
                {blocker && (
                    <p className="text-sm text-destructive" role="alert">
                        {__(blocker)}
                    </p>
                )}
                <pre
                    role="log"
                    aria-live="polite"
                    className="max-h-72 overflow-auto text-xs whitespace-pre-wrap"
                >
                    {logs.join('\n')}
                </pre>
                <DialogFooter>
                    <DialogClose asChild>
                        <Button disabled={saving} variant="secondary">
                            {__('Close')}
                        </Button>
                    </DialogClose>
                    {canRecreate ? (
                        <Button
                            disabled={saving}
                            onClick={() => saveToGitHub(true)}
                        >
                            {__('Create the file again')}
                        </Button>
                    ) : (
                        <Button
                            disabled={
                                saving || logs.length > 0 || blocker !== null
                            }
                            onClick={() => saveToGitHub()}
                        >
                            {__('Save to GitHub')}
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
