<?php

namespace App\Http\Controllers\Api;

use App\Actions\LogSecurityEvent;
use App\Actions\SaveArticle;
use App\Actions\ValidateArticle;
use App\Http\Controllers\Controller;
use App\Http\Resources\ArticleResource;
use App\Models\Article;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ArticleController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $input = $request->validate([
            'is_published' => ['sometimes', 'boolean'], 'locale' => ['sometimes', Rule::in(config('articles.locales'))],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return ArticleResource::collection($this->articles($request)
            ->when(isset($input['is_published']), fn (Builder $query) => $query->where('is_published', $input['is_published']))
            ->when(isset($input['locale']), fn (Builder $query) => $query->whereHas('translations', fn (Builder $translation) => $translation->where('locale', $input['locale'])))
            ->latest('id')->paginate($input['per_page'] ?? 20)->withQueryString());
    }

    public function show(Request $request, string $slug): ArticleResource
    {
        $article = $this->articles($request)->where('slug', $slug)->firstOrFail();
        Gate::authorize('view', $article);

        return new ArticleResource($article);
    }

    public function store(Request $request, SaveArticle $save, LogSecurityEvent $audit): ArticleResource|JsonResponse
    {
        $attributes = $this->attributes($request);
        try {
            $article = $save->create($request->user(), $attributes);
        } catch (UniqueConstraintViolationException $exception) {
            if (Article::where('slug', $attributes['slug'])->exists()) {
                return $this->conflict('slug_conflict');
            }
            throw $exception;
        }
        $audit('articles.created', $article, causer: $request->user());

        return new ArticleResource($article);
    }

    public function update(Request $request, string $slug, SaveArticle $save, LogSecurityEvent $audit): ArticleResource|JsonResponse
    {
        $request->validate(['edit_version' => ['required', 'integer', 'min:0']]);

        return DB::transaction(function () use ($request, $slug, $save, $audit): ArticleResource|JsonResponse {
            $article = $this->articles($request)->where('slug', $slug)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $article);
            if ($article->edit_version !== $request->integer('edit_version')) {
                return $this->conflict('edit_conflict');
            }
            $before = $article->publicationStatus();
            $article = $save->update($article, $this->attributes($request, $article));
            DB::afterCommit(function () use ($audit, $article, $request, $before): void {
                $audit('articles.updated', $article, causer: $request->user());
                if ($before !== $article->publicationStatus()) {
                    $audit($article->is_published ? 'articles.published' : 'articles.unpublished', $article, causer: $request->user());
                }
            });

            return new ArticleResource($article);
        });
    }

    public function destroy(Request $request, string $slug, LogSecurityEvent $audit): Response
    {
        $request->validate(['edit_version' => ['required', 'integer', 'min:0'], 'delete_github_source' => ['missing']]);

        return DB::transaction(function () use ($request, $slug, $audit): Response {
            $article = $this->articles($request)->where('slug', $slug)->lockForUpdate()->firstOrFail();
            Gate::authorize('delete', $article);
            if ($article->edit_version !== $request->integer('edit_version')) {
                return $this->conflict('edit_conflict');
            }
            if ($article->zenn_path !== null || DB::table('article_github_sources')->where('article_id', $article->id)->exists()) {
                return $this->conflict('github_linked');
            }
            abort_unless($article->delete(), 500);
            DB::afterCommit(fn () => $audit('articles.deleted', $article, causer: $request->user()));

            return response()->noContent();
        });
    }

    /** @return Builder<Article> */
    private function articles(Request $request): Builder
    {
        return Article::where('user_id', $request->user()->id)
            ->whereDoesntHave('namespace', fn (Builder $query) => $query->where('slug', 'sandbox'));
    }

    /** @return array<string, mixed> */
    private function attributes(Request $request, ?Article $article = null): array
    {
        $input = $request->validate([
            'slug' => $article === null ? ['required', 'string', 'max:255', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'] : ['missing'],
            'translations' => [$article === null ? 'required' : 'sometimes', 'array:ja,en', 'min:1'],
            'translations.*' => ['required', 'array:title,content'],
            'translations.*.title' => ['required', 'string', 'max:255'],
            'translations.*.content' => ['present', 'nullable', 'string', 'max:1000000'],
            'is_published' => ['sometimes', 'boolean'], 'topics' => ['sometimes', 'array'], 'eyecatch' => ['sometimes', 'nullable', 'string'],
            'published_at' => ['missing'], 'namespace' => ['missing'], 'namespace_id' => ['missing'],
            'user_id' => ['missing'], 'sync_id' => ['missing'], 'zenn_repository' => ['missing'],
            'zenn_branch' => ['missing'], 'zenn_path' => ['missing'], 'zenn_sha' => ['missing'],
            'zenn_local_sha' => ['missing'], 'zenn_frontmatter' => ['missing'],
        ]);
        $payload = $input;
        if ($article !== null) {
            $payload['edit_version'] = $request->integer('edit_version');
            if (! isset($payload['translations'])) {
                $payload['translations'] = $article->translations->mapWithKeys(fn ($translation) => [$translation->locale => $translation->only(['title', 'content'])])->all();
            }
        }
        unset($payload['slug']);
        $normalized = new Request($payload);
        $normalized->setUserResolver(fn () => $request->user());
        $attributes = app(ValidateArticle::class)($normalized, $article);
        if ($article === null) {
            $attributes['slug'] = $input['slug'];
        }
        if (array_key_exists('is_published', $input)) {
            $attributes['published_at'] = ! $input['is_published'] ? null : (
                $article?->is_published && $article->published_at !== null && ! $article->published_at->isFuture() ? $article->published_at : now()
            );
        }

        return $attributes;
    }

    private function conflict(string $code): JsonResponse
    {
        return response()->json(['message' => 'The operation conflicts with the current article state.', 'code' => $code], 409);
    }
}
