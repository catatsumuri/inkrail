import { usePage } from '@inertiajs/react';
import PublicArticleHeader from '@/components/public-article-header';

export default function PublicLayout({
    children,
}: {
    children: React.ReactNode;
}) {
    const { editableArticleId } = usePage<{
        editableArticleId?: number | null;
    }>().props;

    return (
        <div className="min-h-screen bg-background text-foreground">
            <PublicArticleHeader
                editableArticleId={editableArticleId ?? null}
            />
            {children}
        </div>
    );
}
