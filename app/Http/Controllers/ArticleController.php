<?php

namespace App\Http\Controllers;

use App\Actions\DeleteSandboxDocumentWithSource;
use App\Actions\SaveArticle;
use App\Actions\ValidateArticle;
use App\Models\Article;
use App\Models\ArticleNamespace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ArticleController extends Controller
{
    public function index(Request $request): Response
    {
        $topic = $request->validate(['topic' => ['nullable', 'string', 'max:255']])['topic'] ?? null;
        $articles = $request->user()->articles()->getQuery();
        $namespace = $request->validate(['namespace' => ['nullable', 'in:sandbox']])['namespace'] ?? null;
        $articles->when(
            $namespace === 'sandbox',
            fn (Builder $query): Builder => $query->whereHas('namespace', fn (Builder $query): Builder => $query->where('slug', 'sandbox')),
            fn (Builder $query): Builder => $query->whereDoesntHave('namespace', fn (Builder $query): Builder => $query->where('slug', 'sandbox')),
        );
        $topics = (clone $articles)->without('translations')->select('zenn_frontmatter')->get()
            ->flatMap(fn (Article $article): array => $article->topics)->unique()->sort()->values()->all();

        return Inertia::render('articles/index', [
            'selectedNamespace' => $namespace,
            'sandboxImport' => $request->session()->get('sandbox_import'),
            'topics' => $topics,
            'packageDataLimitMiB' => round(config()->integer('articles.package_max_data_bytes') / 1_048_576, 2),
            'selectedTopic' => $topic,
            'articles' => $articles
                ->when($topic !== null, fn (Builder $query): Builder => $query->whereJsonContains('zenn_frontmatter->topics', $topic))
                ->with(['allTranslations', 'latestReview', 'namespace'])
                ->select(['id', 'namespace_id', 'slug', 'is_published', 'published_at', 'zenn_frontmatter'])->latest('id')->paginate(20)->withQueryString()->through(fn (Article $article): array => [...$article->only(['id', 'title', 'slug', 'topics', 'is_published', 'published_at', 'eyecatch_url']), 'is_sandbox' => $article->isSandbox(), 'publication_status' => $article->publicationStatus(), ...$article->languageMetadata(), 'translationStatus' => $article->translationStatus()]),
        ]);
    }

    public function create(Request $request): Response
    {
        $namespace = $request->validate(['namespace' => ['nullable', 'in:sandbox']])['namespace'] ?? null;

        return Inertia::render('articles/create', ['namespace' => $namespace]);
    }

    public function store(Request $request): RedirectResponse
    {
        $attributes = app(ValidateArticle::class)($request);
        if ($request->input('namespace') === 'sandbox') {
            $attributes['namespace_id'] = ArticleNamespace::where('slug', 'sandbox')->firstOrFail()->id;
        }
        $article = app(SaveArticle::class)->create($request->user(), $attributes);

        return to_route($request->boolean('continue_editing') ? 'articles.edit' : 'articles.show', $article);
    }

    public function show(Article $article, DeleteSandboxDocumentWithSource $deleteSource): Response
    {
        Gate::authorize('view', $article);

        $source = $article->isSandbox() && Gate::allows('delete', $article) && Gate::allows('import-from-zenn')
            ? DB::table('article_github_sources')->where('article_id', $article->id)->first() : null;

        return Inertia::render('articles/show', [
            'article' => [...$article->only(['id', 'title', 'content', 'slug', 'is_published', 'published_at', 'edit_version', 'topics', 'eyecatch', 'eyecatch_url']), 'is_sandbox' => $article->isSandbox(), 'publication_status' => $article->publicationStatus(), ...$article->languageMetadata(), 'translationStatus' => $article->translationStatus(), 'translations' => $article->translations->mapWithKeys(fn ($translation) => [$translation->locale => $translation->only(['title', 'content'])])->all()],
            'canPushToZenn' => Gate::allows('push-to-zenn', $article),
            'stats' => [
                'page_views' => $article->page_views,
                'referrers' => $article->referrers()->orderByDesc('count')->orderBy('host')->limit(10)->get(['host', 'count'])->all(),
            ],
            'githubSourceDeletion' => $source === null ? null : [
                'repository' => $source->repository, 'branch' => $source->branch, 'path' => $source->path,
                'confirmation' => $deleteSource->confirmation($article, $source),
            ],
        ]);
    }

    public function edit(Article $article): Response
    {
        Gate::authorize('update', $article);

        return Inertia::render('articles/edit', ['article' => [...$article->only(['id', 'title', 'content', 'slug', 'is_published', 'published_at', 'edit_version', 'topics', 'eyecatch', 'eyecatch_url']), 'is_sandbox' => $article->isSandbox(), 'publication_status' => $article->publicationStatus(), ...$article->languageMetadata(), 'translationStatus' => $article->translationStatus(), 'translations' => $article->translations->mapWithKeys(fn ($translation) => [$translation->locale => $translation->only(['title', 'content'])])->all()]]);
    }

    public function update(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('update', $article);
        $attributes = app(ValidateArticle::class)($request, $article);
        DB::transaction(function () use ($article, $attributes, $request): void {
            $locked = Article::whereKey($article->id)->lockForUpdate()->firstOrFail();
            if ($request->integer('edit_version') !== $locked->edit_version) {
                throw ValidationException::withMessages(['edit_version' => __('This article has changed. Reload before continuing.')]);
            }
            app(SaveArticle::class)->update($locked, $attributes);
        });

        if (! $request->boolean('continue_editing')) {
            $returnTo = $this->safeReturnPath($request->string('return_to')->toString());

            if ($returnTo !== null) {
                $heading = ltrim($request->string('return_heading')->toString(), '#');

                return redirect()->to($returnTo.($heading !== '' ? '#'.rawurlencode($heading) : ''));
            }
        }

        return to_route($request->boolean('continue_editing') ? 'articles.edit' : 'articles.show', $article);
    }

    public function destroy(Request $request, Article $article, DeleteSandboxDocumentWithSource $deleteSource): RedirectResponse
    {
        Gate::authorize('delete', $article);
        $request->validate([
            'delete_github_source' => ['sometimes', 'boolean'],
            'source_confirmation' => [Rule::requiredIf($request->boolean('delete_github_source')), 'nullable', 'string', 'size:64'],
        ]);
        $isSandbox = $article->isSandbox();
        if ($request->boolean('delete_github_source')) {
            $deleteSource($request->user(), $article, $request->string('source_confirmation')->toString());
        } else {
            $article->delete();
        }

        return to_route('articles.index', $isSandbox ? ['namespace' => 'sandbox'] : []);
    }

    private function safeReturnPath(string $path): ?string
    {
        if (
            $path === ''
            || ! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
            || parse_url($path, PHP_URL_SCHEME) !== null
            || parse_url($path, PHP_URL_HOST) !== null
        ) {
            return null;
        }

        return $path;
    }
}
