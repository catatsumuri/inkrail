import { lang } from '@erag/lang-sync-inertia/react';
import { router, useHttp } from '@inertiajs/react';
import { ImagePlus, LoaderCircle, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { store } from '@/actions/App/Http/Controllers/ArticleImageController';
import { updateCover } from '@/actions/App/Http/Controllers/BookController';
import ArticleCover from '@/components/article-cover';
import { cn } from '@/lib/utils';

export default function BookCoverUploader({
    bookId,
    title,
    coverUrl,
}: {
    bookId: number;
    title: string;
    coverUrl: string | null;
}) {
    const { __ } = lang();
    const fileInput = useRef<HTMLInputElement>(null);
    const dragDepth = useRef(0);
    const [dragging, setDragging] = useState(false);
    const [busy, setBusy] = useState(false);
    const upload = useHttp<{ image: File | null }, { url: string }>({
        image: null,
    });

    function save(cover: string | null) {
        router.patch(
            updateCover.url(bookId),
            { cover },
            {
                preserveScroll: true,
                onSuccess: () => toast.success(__('Cover updated.')),
                onError: (errors) =>
                    toast.error(
                        errors.cover ?? __('Could not upload the image.'),
                    ),
                onFinish: () => setBusy(false),
            },
        );
    }

    async function uploadImage(file: File) {
        if (busy) return;
        setBusy(true);
        upload.transform(() => ({ image: file }));
        try {
            const { url } = await upload.post(store.url());
            save(url.replace(/^\/images\//, ''));
        } catch {
            setBusy(false);
            toast.error(
                upload.errors.image ?? __('Could not upload the image.'),
            );
        }
    }

    return (
        <div
            className={cn(
                'group relative w-32 shrink-0 rounded-md',
                dragging && 'ring-4 ring-primary/40',
            )}
            onDragEnter={(event) => {
                event.preventDefault();
                if (busy || !event.dataTransfer.types.includes('Files')) return;
                dragDepth.current++;
                setDragging(true);
            }}
            onDragOver={(event) => event.preventDefault()}
            onDragLeave={() => {
                dragDepth.current = Math.max(0, dragDepth.current - 1);
                if (dragDepth.current === 0) setDragging(false);
            }}
            onDrop={(event) => {
                event.preventDefault();
                dragDepth.current = 0;
                setDragging(false);
                const file = event.dataTransfer.files[0];
                if (file) void uploadImage(file);
            }}
        >
            <button
                type="button"
                disabled={busy}
                onClick={() => fileInput.current?.click()}
                aria-label={__('Upload image')}
                className="block w-full cursor-pointer rounded-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            >
                <ArticleCover
                    src={coverUrl}
                    title={title}
                    className="aspect-[5/7] w-full rounded-md border"
                />
                <span
                    className={cn(
                        'absolute inset-0 flex flex-col items-center justify-center gap-1 rounded-md bg-background/80 text-xs font-medium opacity-0 transition-opacity group-focus-within:opacity-100 group-hover:opacity-100',
                        (busy || dragging) && 'opacity-100',
                    )}
                >
                    {busy ? (
                        <LoaderCircle
                            className="size-5 animate-spin"
                            aria-hidden="true"
                        />
                    ) : (
                        <ImagePlus className="size-5" aria-hidden="true" />
                    )}
                    {dragging
                        ? __('Drop a cover image here or choose a file.')
                        : __('Upload image')}
                </span>
            </button>
            {coverUrl && !busy && (
                <button
                    type="button"
                    aria-label={__('Remove cover image')}
                    onClick={() => {
                        setBusy(true);
                        save(null);
                    }}
                    className="absolute top-1 right-1 rounded-md bg-background/90 p-1 opacity-0 shadow-sm transition-opacity group-focus-within:opacity-100 group-hover:opacity-100"
                >
                    <Trash2 className="size-4" aria-hidden="true" />
                </button>
            )}
            <input
                ref={fileInput}
                type="file"
                accept="image/png,image/jpeg,image/gif,image/webp"
                className="hidden"
                tabIndex={-1}
                onChange={(event) => {
                    const file = event.target.files?.[0];
                    if (file) void uploadImage(file);
                    event.target.value = '';
                }}
            />
        </div>
    );
}
