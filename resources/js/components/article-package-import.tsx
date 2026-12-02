import { Form } from '@inertiajs/react';
import { lang } from '@erag/lang-sync-inertia/react';
import { PackageOpen } from 'lucide-react';
import { useState } from 'react';
import ArticlePackageController from '@/actions/App/Http/Controllers/ArticlePackageController';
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

export default function ArticlePackageImport() {
    const { __ } = lang();
    const [open, setOpen] = useState(false);
    const [fileError, setFileError] = useState<string | null>(null);
    const [hasFile, setHasFile] = useState(false);

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                setFileError(null);
                setHasFile(false);
            }}
        >
            <DialogTrigger asChild>
                <Button type="button" variant="outline">
                    <PackageOpen aria-hidden="true" />
                    {__('Import article')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>{__('Import an article package')}</DialogTitle>
                <DialogDescription>
                    {__(
                        'Adds the article in the package, with its history and images, as a new article owned by you. An article that already exists here, or whose slug is already used, is never changed: the import is rejected instead.',
                    )}
                </DialogDescription>
                <Form
                    {...ArticlePackageController.import.form()}
                    onSuccess={() => setOpen(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="space-y-2">
                                <Input
                                    type="file"
                                    name="package"
                                    accept=".zip"
                                    required
                                    aria-label={__('Article package file')}
                                    onChange={(event) => {
                                        const file = event.target.files?.[0];
                                        setHasFile(!!file);
                                        setFileError(
                                            !file
                                                ? null
                                                : !file.name
                                                        .toLowerCase()
                                                        .endsWith('.zip')
                                                  ? 'Choose a ZIP file.'
                                                  : file.size > MAX_BYTES
                                                    ? 'The package must be 100 MiB or smaller.'
                                                    : null,
                                        );
                                    }}
                                />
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
                                    {__('Import article')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
