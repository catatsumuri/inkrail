import { Head, Link, router, setLayoutProps, useHttp } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { lang } from '@erag/lang-sync-inertia/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { index, store, destroy } from '@/routes/api-tokens';

type Token = {
    id: number;
    name: string;
    abilities: string[];
    created_at: string;
    expires_at: string | null;
    last_used_at: string | null;
};

function IssueToken({ onClose }: { onClose: () => void }) {
    const { __ } = lang();
    const form = useHttp<
        { name: string; permission: string; days: number },
        { token: string }
    >({ name: '', permission: 'read', days: 90 });
    const [message, setMessage] = useState('');
    const [confirmationRequired, setConfirmationRequired] = useState(false);
    const [copied, setCopied] = useState(false);

    useEffect(() => () => form.cancel(), [form.cancel]);

    function submit(event: FormEvent) {
        event.preventDefault();
        setMessage('');
        void form
            .post(store.url(), {
                onHttpException: (response) => {
                    setConfirmationRequired(response.status === 423);
                    setMessage(
                        response.status === 423
                            ? 'Confirm your identity again before managing API tokens.'
                            : 'The request could not be completed. Check the token list before trying again.',
                    );
                    return false;
                },
                onNetworkError: () => {
                    setMessage(
                        'The request could not be completed. Check the token list before trying again.',
                    );
                    return false;
                },
            })
            .catch(() => {});
    }

    async function copyToken() {
        if (!form.response) {
            return;
        }
        try {
            await navigator.clipboard.writeText(form.response.token);
            setCopied(true);
        } catch {
            setMessage(
                'Could not copy the token. Select and copy it manually.',
            );
        }
    }

    return (
        <>
            <DialogTitle>{__('Create API token')}</DialogTitle>
            <DialogDescription>
                {__(
                    'Copy the token now. It will not be shown again after closing this dialog.',
                )}
            </DialogDescription>
            {form.response ? (
                <div className="space-y-4">
                    <Label htmlFor="new-api-token">{__('API token')}</Label>
                    <Input
                        id="new-api-token"
                        value={form.response.token}
                        readOnly
                        autoComplete="off"
                        spellCheck={false}
                    />
                    <Button onClick={() => void copyToken()}>
                        {copied ? __('Copied') : __('Copy token')}
                    </Button>
                    {message && (
                        <p role="status" className="text-sm">
                            {__(message)}
                        </p>
                    )}
                    <DialogFooter>
                        <Button onClick={onClose}>{__('Close')}</Button>
                    </DialogFooter>
                </div>
            ) : (
                <form onSubmit={submit} className="space-y-4">
                    <div className="grid gap-2">
                        <Label htmlFor="token-name">{__('Token name')}</Label>
                        <Input
                            id="token-name"
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            required
                            maxLength={100}
                            autoComplete="off"
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="token-permission">
                            {__('Permissions')}
                        </Label>
                        <Select
                            value={form.data.permission}
                            onValueChange={(value) =>
                                form.setData('permission', value)
                            }
                        >
                            <SelectTrigger id="token-permission">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="read">
                                    {__('Read only')}
                                </SelectItem>
                                <SelectItem value="write">
                                    {__('Read and write')}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.permission} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="token-expiration">
                            {__('Expires after')}
                        </Label>
                        <Select
                            value={String(form.data.days)}
                            onValueChange={(value) =>
                                form.setData('days', Number(value))
                            }
                        >
                            <SelectTrigger id="token-expiration">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {[30, 90, 365].map((days) => (
                                    <SelectItem key={days} value={String(days)}>
                                        {__(':days days', { days })}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.days} />
                    </div>
                    {message && (
                        <p role="alert" className="text-sm text-destructive">
                            {__(message)}
                        </p>
                    )}
                    {confirmationRequired && (
                        <Link href={index()}>{__('Confirm identity')}</Link>
                    )}
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button variant="secondary">{__('Cancel')}</Button>
                        </DialogClose>
                        <Button
                            disabled={form.processing || confirmationRequired}
                        >
                            {__('Create API token')}
                        </Button>
                    </DialogFooter>
                </form>
            )}
        </>
    );
}

function RevokeToken({ token }: { token: Token }) {
    const { __ } = lang();
    const [open, setOpen] = useState(false);
    const [message, setMessage] = useState('');
    const [confirmationRequired, setConfirmationRequired] = useState(false);
    const request = useHttp({});
    function revoke() {
        setMessage('');
        void request
            .delete(destroy.url(token.id), {
                onSuccess: () => {
                    setOpen(false);
                    router.reload({ only: ['tokens'] });
                },
                onHttpException: (response) => {
                    setConfirmationRequired(response.status === 423);
                    setMessage(
                        response.status === 423
                            ? 'Confirm your identity again before managing API tokens.'
                            : 'Could not revoke the token. Please try again.',
                    );
                    return false;
                },
                onNetworkError: () => {
                    setMessage('Could not revoke the token. Please try again.');
                    return false;
                },
            })
            .catch(() => {});
    }
    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="destructive" size="sm">
                    {__('Revoke token')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>{__('Revoke this API token?')}</DialogTitle>
                <DialogDescription>
                    {__(
                        'The token will immediately stop working. This cannot be undone.',
                    )}
                </DialogDescription>
                <p className="text-sm break-all">{token.name}</p>
                {message && (
                    <p role="alert" className="text-sm text-destructive">
                        {__(message)}
                    </p>
                )}
                {confirmationRequired && (
                    <Link href={index()}>{__('Confirm identity')}</Link>
                )}
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="secondary">{__('Cancel')}</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        disabled={request.processing || confirmationRequired}
                        onClick={revoke}
                    >
                        {__('Revoke token')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function ApiTokens({ tokens }: { tokens: Token[] }) {
    const { __ } = lang();
    const [issuing, setIssuing] = useState(false);
    setLayoutProps({
        breadcrumbs: [{ title: __('API tokens'), href: index() }],
    });
    useEffect(() => {
        const clearToken = () => setIssuing(false);
        const unsubscribe = router.on('start', clearToken);
        window.addEventListener('pagehide', clearToken);
        window.addEventListener('pageshow', clearToken);
        return () => {
            unsubscribe();
            window.removeEventListener('pagehide', clearToken);
            window.removeEventListener('pageshow', clearToken);
        };
    }, []);
    const date = (value: string) =>
        new Intl.DateTimeFormat(undefined, {
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(new Date(value));
    function closeIssue() {
        setIssuing(false);
        router.reload({ only: ['tokens'] });
    }
    return (
        <>
            <Head title={__('API tokens')} />
            <h1 className="sr-only">{__('API tokens')}</h1>
            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={__('API tokens')}
                    description={__(
                        'Create and revoke personal access tokens for your account.',
                    )}
                />
                <p className="rounded-lg border bg-muted/40 p-4 text-sm">
                    {__(
                        'The article API is coming soon. These tokens cannot access any features yet.',
                    )}
                </p>
                <Dialog
                    open={issuing}
                    onOpenChange={(open) => {
                        if (open) {
                            setIssuing(true);
                        } else {
                            closeIssue();
                        }
                    }}
                >
                    <DialogTrigger asChild>
                        <Button>{__('Create API token')}</Button>
                    </DialogTrigger>
                    <DialogContent>
                        {issuing && <IssueToken onClose={closeIssue} />}
                    </DialogContent>
                </Dialog>
                {tokens.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {__('You have no API tokens.')}
                    </p>
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {tokens.map((token) => (
                            <li key={token.id} className="space-y-3 p-4">
                                <p className="font-medium break-all">
                                    {token.name}
                                </p>
                                <dl className="grid grid-cols-2 gap-2 text-sm">
                                    <dt>{__('Permissions')}</dt>
                                    <dd>
                                        {token.abilities.includes(
                                            'articles:write',
                                        )
                                            ? __('Read and write')
                                            : __('Read only')}
                                    </dd>
                                    <dt>{__('Created')}</dt>
                                    <dd>{date(token.created_at)}</dd>
                                    <dt>{__('Expires')}</dt>
                                    <dd>
                                        {token.expires_at
                                            ? date(token.expires_at)
                                            : __('No expiration')}
                                        {token.expires_at &&
                                            new Date(
                                                token.expires_at,
                                            ).getTime() <= Date.now() && (
                                                <span className="ml-2 text-destructive">
                                                    {__('Expired')}
                                                </span>
                                            )}
                                    </dd>
                                    <dt>{__('Last used')}</dt>
                                    <dd>
                                        {token.last_used_at
                                            ? date(token.last_used_at)
                                            : __('Never used')}
                                    </dd>
                                </dl>
                                <RevokeToken token={token} />
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
