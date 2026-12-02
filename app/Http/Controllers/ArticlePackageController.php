<?php

namespace App\Http\Controllers;

use App\Actions\Backup\ArticlePackageRejected;
use App\Actions\Backup\CreateArticlePackage;
use App\Actions\Backup\ImportArticlePackage;
use App\Actions\LogSecurityEvent;
use App\Models\Article;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ArticlePackageController extends Controller
{
    public function __construct(private LogSecurityEvent $logSecurityEvent) {}

    public function export(Request $request, Article $article, CreateArticlePackage $create): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('view', $article);

        $temporary = tempnam(sys_get_temp_dir(), 'inkrail-package-') ?: throw new RuntimeException('Could not create a temporary file.');

        try {
            $create($article, $temporary);
        } catch (Throwable $exception) {
            @unlink($temporary);
            report($exception);
            $this->logSecurityEvent->failure('articles.package_export_failed', $article);
            Inertia::flash('toast', ['type' => 'error', 'message' => __('The article package could not be created.')]);

            return to_route('articles.show', $article);
        }

        ($this->logSecurityEvent)('articles.package_exported', $article);

        return response()->download($temporary, 'inkrail-article-'.$article->slug.'-'.now()->format('Ymd-His').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    public function import(Request $request, ImportArticlePackage $import): RedirectResponse
    {
        $data = $request->validate([
            'package' => ['required', 'file', 'extensions:zip', 'max:102400'],
        ]);

        try {
            $article = $import($data['package']->getRealPath(), $request->user());
        } catch (ArticlePackageRejected $exception) {
            $this->logSecurityEvent->failure('articles.package_import_rejected', $request->user());

            throw ValidationException::withMessages(['package' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            if (! $exception instanceof RuntimeException) {
                report($exception);
            }
            $this->logSecurityEvent->failure('articles.package_import_rejected', $request->user());

            throw ValidationException::withMessages(['package' => __('The article package could not be imported.')]);
        }

        ($this->logSecurityEvent)('articles.package_imported', $article);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Article imported.')]);

        return to_route('articles.show', $article);
    }
}
