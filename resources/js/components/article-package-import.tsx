import { Form } from '@inertiajs/react';
import { lang } from '@erag/lang-sync-inertia/react';
import { PackageOpen, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import ArticlePackageController from '@/actions/App/Http/Controllers/ArticlePackageController';
import BookPackageController from '@/actions/App/Http/Controllers/BookPackageController';
import InputError from '@/components/input-error';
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
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

const MAX_BYTES = 100 * 1024 * 1024;

export default function ArticlePackageImport({
    dataLimitMiB,
    kind = 'article',
}: {
    dataLimitMiB: number;
    kind?: 'article' | 'book';
}) {
    const { __ } = lang();
    const book = kind === 'book';
    const controller = book ? BookPackageController : ArticlePackageController;
    const [open, setOpen] = useState(false);
    const [fileError, setFileError] = useState<string | null>(null);
    const [hasFile, setHasFile] = useState(false);
    const [dragging, setDragging] = useState(false);
    const inputRef = useRef<HTMLInputElement>(null);
    const dragDepth = useRef(0);

    function selectFile(file: File | undefined) {
        setHasFile(!!file);
        setFileError(
            !file
                ? null
                : !file.name.toLowerCase().endsWith('.zip')
                  ? 'Choose a ZIP file.'
                  : file.size > MAX_BYTES
                    ? 'The package must be 100 MiB or smaller.'
                    : null,
        );
    }

    function resetDrag() {
        dragDepth.current = 0;
        setDragging(false);
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                setFileError(null);
                setHasFile(false);
                resetDrag();
            }}
        >
            <DialogTrigger asChild>
                <Button type="button" variant="outline">
                    <PackageOpen aria-hidden="true" />
                    {book ? __('Import book') : __('Import article')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>
                    {book
                        ? __('Import a book package')
                        : __('Import an article package')}
                </DialogTitle>
                <DialogDescription>
                    {book
                        ? __(
                              'Adds the book in the package, with its chapters and images, as a new book owned by you. A book that already exists here, or whose slug is already used, is never changed: the import is rejected instead.',
                          )
                        : __(
                              'Adds the article in the package, with its history and images, as a new article owned by you. An article that already exists here, or whose slug is already used, is never changed: the import is rejected instead.',
                          )}
                </DialogDescription>
                <Form
                    {...controller.import.form()}
                    onSuccess={() => setOpen(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="space-y-2">
                                <div
                                    className={`flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed px-5 py-4 text-center transition-colors ${dragging ? 'border-primary bg-primary/10 ring-4 ring-primary/10' : 'border-muted-foreground/35 bg-muted/20 hover:border-primary/60 hover:bg-muted/40'}`}
                                    onDragEnter={(event) => {
                                        event.preventDefault();
                                        if (
                                            processing ||
                                            !event.dataTransfer.types.includes(
                                                'Files',
                                            )
                                        )
                                            return;
                                        dragDepth.current++;
                                        setDragging(true);
                                    }}
                                    onDragOver={(event) =>
                                        event.preventDefault()
                                    }
                                    onDragLeave={() => {
                                        dragDepth.current = Math.max(
                                            0,
                                            dragDepth.current - 1,
                                        );
                                        if (dragDepth.current === 0) {
                                            setDragging(false);
                                        }
                                    }}
                                    onDrop={(event) => {
                                        event.preventDefault();
                                        resetDrag();
                                        const file =
                                            event.dataTransfer.files[0];
                                        if (processing || !file) return;
                                        const transfer = new DataTransfer();
                                        transfer.items.add(file);
                                        if (inputRef.current) {
                                            inputRef.current.files =
                                                transfer.files;
                                        }
                                        selectFile(file);
                                    }}
                                >
                                    <div className="flex size-10 items-center justify-center rounded-full bg-primary/10 text-primary">
                                        <Upload
                                            aria-hidden="true"
                                            className="size-5"
                                        />
                                    </div>
                                    <p className="max-w-lg text-sm font-medium">
                                        {book
                                            ? __(
                                                  'Drop a book package ZIP here or choose a file. Limits: ZIP 100 MiB, book text :limit MiB, each image 5 MiB.',
                                                  { limit: dataLimitMiB },
                                              )
                                            : __(
                                                  'Drop an article package ZIP here or choose a file. Limits: ZIP 100 MiB, article text and edit history :limit MiB, each image 5 MiB.',
                                                  { limit: dataLimitMiB },
                                              )}
                                    </p>
                                    <Input
                                        ref={inputRef}
                                        type="file"
                                        name="package"
                                        accept=".zip"
                                        required
                                        disabled={processing}
                                        aria-label={
                                            book
                                                ? __('Book package file')
                                                : __('Article package file')
                                        }
                                        className="max-w-xs cursor-pointer bg-background text-left"
                                        onChange={(event) =>
                                            selectFile(event.target.files?.[0])
                                        }
                                    />
                                </div>
                                <InputError
                                    message={
                                        fileError
                                            ? __(fileError)
                                            : errors.package
                                    }
                                />
                            </div>
                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button type="button" variant="outline">
                                        {__('Cancel')}
                                    </Button>
                                </DialogClose>
                                <Button
                                    type="submit"
                                    disabled={
                                        processing || !hasFile || !!fileError
                                    }
                                >
                                    {processing && <Spinner />}
                                    {book
                                        ? __('Import book')
                                        : __('Import article')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
