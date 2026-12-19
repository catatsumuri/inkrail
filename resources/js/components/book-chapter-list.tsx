import { lang } from '@erag/lang-sync-inertia/react';
import { Link, router } from '@inertiajs/react';
import { GripVertical, Trash2 } from 'lucide-react';
import { useRef, useState, type DragEvent, type KeyboardEvent } from 'react';
import {
    destroy,
    edit,
    reorder,
} from '@/actions/App/Http/Controllers/BookChapterController';
import { Badge } from '@/components/ui/badge';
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

export type BookChapterItem = {
    id: number;
    slug: string;
    title: string;
    free: boolean;
};

function ChapterRow({
    bookId,
    chapter,
    position,
    dragging,
    draggable,
    onArm,
    onDragStart,
    onDragOver,
    onDragEnd,
    onKeyMove,
}: {
    bookId: number;
    chapter: BookChapterItem;
    position: number;
    dragging: boolean;
    draggable: boolean;
    onArm: (armed: boolean) => void;
    onDragStart: (event: DragEvent<HTMLLIElement>) => void;
    onDragOver: (event: DragEvent<HTMLLIElement>) => void;
    onDragEnd: () => void;
    onKeyMove: (event: KeyboardEvent<HTMLButtonElement>) => void;
}) {
    const { __ } = lang();

    return (
        <li
            draggable={draggable}
            onDragStart={onDragStart}
            onDragOver={onDragOver}
            onDrop={(event) => event.preventDefault()}
            onDragEnd={onDragEnd}
            className={`flex items-center gap-3 bg-background p-3 ${dragging ? 'opacity-40' : ''}`}
        >
            <button
                type="button"
                className="cursor-grab rounded p-1 text-muted-foreground hover:bg-accent focus-visible:outline-2 active:cursor-grabbing"
                aria-label={__('Drag to reorder')}
                title={__(
                    'Drag, or press the up and down arrow keys, to reorder',
                )}
                onPointerDown={() => onArm(true)}
                onPointerUp={() => onArm(false)}
                onKeyDown={onKeyMove}
            >
                <GripVertical className="size-4" aria-hidden="true" />
            </button>
            <span className="w-6 text-sm text-muted-foreground tabular-nums">
                {position}
            </span>
            <Link
                href={edit({ book: bookId, chapter: chapter.id })}
                className="min-w-0 flex-1 hover:underline"
            >
                <p className="truncate font-medium">
                    {chapter.title || chapter.slug}
                </p>
                <p className="truncate text-xs text-muted-foreground">
                    {chapter.slug}
                </p>
            </Link>
            {chapter.free && <Badge variant="outline">{__('Free')}</Badge>}
            <Dialog>
                <DialogTrigger asChild>
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label={__('Delete chapter')}
                    >
                        <Trash2 aria-hidden="true" />
                    </Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogTitle>{__('Delete chapter')}</DialogTitle>
                    <DialogDescription>
                        {__(
                            'Delete this chapter and its text in every language? This cannot be undone.',
                        )}
                    </DialogDescription>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button variant="outline">{__('Cancel')}</Button>
                        </DialogClose>
                        <DialogClose asChild>
                            <Button
                                variant="destructive"
                                onClick={() =>
                                    router.delete(
                                        destroy.url({
                                            book: bookId,
                                            chapter: chapter.id,
                                        }),
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {__('Delete')}
                            </Button>
                        </DialogClose>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </li>
    );
}

export default function BookChapterList({
    bookId,
    chapters,
}: {
    bookId: number;
    chapters: BookChapterItem[];
}) {
    const [items, setItems] = useState(chapters);
    const [armedId, setArmedId] = useState<number | null>(null);
    const [draggingId, setDraggingId] = useState<number | null>(null);
    const lastSaved = useRef<number[]>(chapters.map((chapter) => chapter.id));

    function save(next: BookChapterItem[]) {
        const order = next.map((item) => item.id);
        const previous = lastSaved.current;
        if (order.join() === previous.join()) {
            return;
        }
        lastSaved.current = order;
        router.patch(
            reorder.url(bookId),
            { order },
            {
                preserveScroll: true,
                onError: () => {
                    lastSaved.current = previous;
                    setItems(
                        previous.map((id) =>
                            chapters.find((item) => item.id === id)!,
                        ),
                    );
                },
            },
        );
    }

    function move(id: number, targetId: number) {
        setItems((current) => {
            const from = current.findIndex((item) => item.id === id);
            const to = current.findIndex((item) => item.id === targetId);
            if (from === -1 || to === -1 || from === to) {
                return current;
            }
            const next = [...current];
            next.splice(to, 0, next.splice(from, 1)[0]);

            return next;
        });
    }

    function onKeyMove(id: number, event: KeyboardEvent<HTMLButtonElement>) {
        const offset =
            event.key === 'ArrowUp' ? -1 : event.key === 'ArrowDown' ? 1 : 0;
        if (offset === 0) {
            return;
        }
        event.preventDefault();
        const from = items.findIndex((item) => item.id === id);
        const to = from + offset;
        if (to < 0 || to >= items.length) {
            return;
        }
        const next = [...items];
        next.splice(to, 0, next.splice(from, 1)[0]);
        setItems(next);
        save(next);
    }

    return (
        <ol className="divide-y overflow-hidden rounded-lg border">
            {items.map((chapter, index) => (
                <ChapterRow
                    key={chapter.id}
                    bookId={bookId}
                    chapter={chapter}
                    position={index + 1}
                    dragging={draggingId === chapter.id}
                    draggable={armedId === chapter.id}
                    onArm={(armed) => setArmedId(armed ? chapter.id : null)}
                    onDragStart={(event) => {
                        event.dataTransfer.effectAllowed = 'move';
                        setDraggingId(chapter.id);
                    }}
                    onDragOver={(event) => {
                        if (draggingId === null) {
                            return;
                        }
                        event.preventDefault();
                        move(draggingId, chapter.id);
                    }}
                    onDragEnd={() => {
                        setDraggingId(null);
                        setArmedId(null);
                        save(items);
                    }}
                    onKeyMove={(event) => onKeyMove(chapter.id, event)}
                />
            ))}
        </ol>
    );
}
