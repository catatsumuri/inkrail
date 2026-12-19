<?php

namespace App\Http\Controllers;

use App\Actions\Zenn\RenderZennArticle;
use App\Models\Article;
use App\Models\ArticleReferrer;
use App\Support\ArticleBackupStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, RenderZennArticle $render, ArticleBackupStore $backups): Response
    {
        $canImport = Gate::allows('import-from-zenn');

        return Inertia::render('dashboard', [
            'zenn' => $canImport ? [
                'repository' => config('services.github_zenn.repository'),
                'branch' => config('services.github_zenn.branch'),
                'configured' => filled(config('services.github_zenn.repository')) && filled(config('services.github_zenn.token')) && filled(config('services.github_zenn.branch')),
                'articles' => $request->user()->articles()->with('namespace')->where('zenn_repository', config('services.github_zenn.repository'))
                    ->where('zenn_branch', config('services.github_zenn.branch'))->whereNotNull('zenn_path')->latest('id')->paginate(20)->withQueryString()
                    ->through(fn (Article $article): array => [
                        'id' => $article->id, 'title' => $article->title, 'path' => $article->zenn_path,
                        'locallyChanged' => $render->localSha($article) !== ($article->zenn_local_sha ?? $article->zenn_sha),
                    ]),
                'sandboxArticles' => $request->user()->articles()->with('namespace')
                    ->join('article_github_sources', 'article_github_sources.article_id', '=', 'articles.id')
                    ->where('article_github_sources.repository', config('services.github_zenn.repository'))
                    ->where('article_github_sources.branch', config('services.github_zenn.branch'))
                    ->whereHas('namespace', fn (Builder $query): Builder => $query->where('slug', 'sandbox'))
                    ->select('articles.*', 'article_github_sources.path as github_path', 'article_github_sources.local_fingerprint as github_fingerprint')
                    ->latest('articles.id')->paginate(20, pageName: 'sandbox_page')->withQueryString()
                    ->through(function (Article $article): array {
                        $translation = $article->translations->firstWhere('locale', 'ja');

                        return [
                            'id' => $article->id, 'title' => $article->title, 'path' => $article->getAttribute('github_path'),
                            'locallyChanged' => $translation === null || hash('sha256', serialize([$translation->title, $translation->content])) !== $article->getAttribute('github_fingerprint'),
                        ];
                    }),
                'result' => $request->session()->get('zenn_import'),
            ] : null,
            'analytics' => $this->analytics($request),
            'backups' => Gate::allows('manage-article-backups') ? [
                'disk' => $backups->diskName(),
                'items' => $backups->list(),
            ] : null,
        ]);
    }

    private const ANALYTICS_LIMIT = 5;

    /**
     * Most-read and most-referred articles among the viewer's own.
     *
     * @return array{topArticles: list<array{id: int, title: string, page_views: int}>, topReferrers: list<array{host: string, count: int}>}
     */
    private function analytics(Request $request): array
    {
        $articles = $request->user()->articles();

        return [
            'topArticles' => array_values((clone $articles)->where('page_views', '>', 0)
                ->select(['articles.id', 'articles.namespace_id', 'articles.page_views'])
                ->with(['namespace', 'translations' => fn ($query) => $query->select(['id', 'article_id', 'locale', 'title'])])
                ->orderByDesc('page_views')->orderBy('id')->limit(self::ANALYTICS_LIMIT)->get()
                ->map(fn (Article $article): array => [
                    'id' => $article->id, 'title' => $article->title, 'page_views' => $article->page_views,
                ])->all()),
            'topReferrers' => array_values(ArticleReferrer::query()
                ->whereIn('article_id', (clone $articles)->select('articles.id')->toBase())
                ->selectRaw('host, SUM(count) as count')->groupBy('host')
                ->orderByDesc('count')->orderBy('host')->limit(self::ANALYTICS_LIMIT)->get()
                ->map(fn (ArticleReferrer $referrer): array => [
                    'host' => $referrer->host, 'count' => (int) $referrer->getAttribute('count'),
                ])->all()),
        ];
    }
}
