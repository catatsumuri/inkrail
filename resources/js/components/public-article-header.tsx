import LocaleSwitcher from '@/components/locale-switcher';
import { lang } from '@erag/lang-sync-inertia/react';
import { Link, usePage } from '@inertiajs/react';
import { BookOpen, FileText } from 'lucide-react';
import { edit, index } from '@/actions/App/Http/Controllers/ArticleController';
import { index as publicArticles } from '@/actions/App/Http/Controllers/PublicArticleController';
import { index as publicBooks } from '@/actions/App/Http/Controllers/PublicBookController';
import { Button } from '@/components/ui/button';
import AppLogoIcon from '@/components/app-logo-icon';
import DemoNotice from '@/components/demo-notice';
import { home } from '@/routes';

export default function PublicArticleHeader({
    editableArticleId = null,
}: {
    editableArticleId?: number | null;
}) {
    const { __ } = lang();
    const { auth, publicIndexEnabled } = usePage().props;
    const currentUrl = usePage().url;

    return (
        <header className="border-b">
            <div className="mx-auto flex max-w-page flex-wrap items-center justify-between gap-3 px-6 py-4">
                <Link
                    href={home()}
                    className="inline-flex items-center gap-2.5 font-semibold tracking-tight"
                >
                    <AppLogoIcon className="size-7" />
                    InkRail
                </Link>
                <nav
                    aria-label={__('Main navigation')}
                    className="flex flex-wrap gap-1"
                >
                    {publicIndexEnabled && (
                        <Button asChild variant="ghost" size="sm">
                            <Link href={publicArticles()}>
                                <FileText aria-hidden="true" />
                                {__('Articles')}
                            </Link>
                        </Button>
                    )}
                    <Button asChild variant="ghost" size="sm">
                        <Link href={publicBooks()}>
                            <BookOpen aria-hidden="true" />
                            {__('Books')}
                        </Link>
                    </Button>
                </nav>
                <LocaleSwitcher />
                {auth.user && (
                    <nav
                        aria-label={__('Article management')}
                        className="flex flex-wrap gap-2"
                    >
                        <Button asChild variant="ghost" size="sm">
                            <Link href={index()}>
                                {__('Back to my articles')}
                            </Link>
                        </Button>
                        {editableArticleId !== null && (
                            <Button asChild variant="outline" size="sm">
                                <Link
                                    href={edit(editableArticleId, {
                                        query: { return_to: currentUrl },
                                    })}
                                >
                                    {__('Edit article')}
                                </Link>
                            </Button>
                        )}
                    </nav>
                )}
            </div>
            <div className="mx-auto max-w-page px-6 pb-4">
                <DemoNotice />
            </div>
        </header>
    );
}
