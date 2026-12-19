<?php

namespace App\Actions\Zenn;

use App\Exceptions\ZennPushException;
use App\Exceptions\ZennRemoteFileMissingException;
use App\Models\Article;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;

/**
 * Commit the Japanese version of an article, together with its missing images, to the Zenn GitHub repository as a single commit through the GitHub Git Data API.
 */
class PushArticleToZenn
{
    public function __construct(
        private RenderZennArticle $render,
        private ResolveZennSlug $resolveSlug,
        private WithZennSyncLock $syncLock,
        private SyncZennImages $syncImages,
        private GitHubCommitter $github,
    ) {}

    /**
     * @param  bool  $recreateIfMissing  Create the linked file again when it was removed from the remote branch.
     * @return array{zennSlug: string, changed: bool, recreated: bool}
     *
     * @throws ZennPushException
     * @throws ZennRemoteFileMissingException
     */
    public function __invoke(Article $article, ?Closure $progress = null, bool $recreateIfMissing = false): array
    {
        if ($article->fresh()?->isSandbox()) {
            throw new ZennPushException('Sandbox documents cannot be sent to Zenn.');
        }

        $progress?->__invoke('progress', ['message' => 'Acquiring repository lock.']);
        try {
            return ($this->syncLock)(function (Closure $checkLock) use ($article, $progress, $recreateIfMissing): array {
                $progress?->__invoke('progress', ['message' => 'Preparing article.']);

                return $this->push($article->refresh(), $checkLock, $progress, $recreateIfMissing);
            });
        } catch (LockTimeoutException $exception) {
            throw new ZennPushException('The repository is busy or the sync lock was lost. Try again shortly.', previous: $exception);
        }
    }

    /** @return array{zennSlug: string, changed: bool, recreated: bool} */
    private function push(Article $article, Closure $checkLock, ?Closure $progress, bool $recreateIfMissing): array
    {
        $repository = config('services.github_zenn.repository');
        $token = config('services.github_zenn.token');
        $branch = config('services.github_zenn.branch');

        if (! is_string($repository) || ! is_string($token) || ! is_string($branch) || $repository === '' || $token === '' || $branch === '') {
            throw new ZennPushException('The Zenn repository is not configured.');
        }

        if ($article->zenn_path !== null && ($article->zenn_repository !== $repository || $article->zenn_branch !== $branch)) {
            throw new ZennPushException('The configured Zenn repository or branch differs from the linked article.');
        }

        $markdown = ($this->render)($article);

        if ($markdown === null) {
            throw new ZennPushException('The article has no Japanese version to send.');
        }

        try {
            $client = $this->github->client($token, $checkLock, $progress);

            $progress?->__invoke('progress', ['message' => 'Reading the repository head.']);
            $headSha = $this->github->headCommitSha($client, $repository, $branch);

            if ($article->zenn_path !== null) {
                $path = $article->zenn_path;
                $sha = $this->github->remoteSha($client, $repository, $headSha, $path);
                $recreated = $sha === null;

                if ($sha === null) {
                    if (! $recreateIfMissing) {
                        throw new ZennRemoteFileMissingException('The Zenn file was deleted since the last sync.');
                    }
                    $progress?->__invoke('progress', ['message' => 'Recreating the missing Zenn file.']);
                } elseif ($article->zenn_sha === null || $sha !== $article->zenn_sha) {
                    throw new ZennPushException('The Zenn file has changed since the last sync. Sending was stopped to protect the remote article.');
                }
            } else {
                $path = $this->newPath($client, $article, $repository, $branch, $headSha);
                $sha = null;
                $recreated = false;
            }

            $progress?->__invoke('progress', ['message' => 'Checking images.']);
            $images = ($this->syncImages)(
                $article->translations->firstWhere('locale', RenderZennArticle::LOCALE)->content ?? '',
                $client, $repository, $headSha, $article->eyecatch_url,
            );
            $articleChanged = $sha !== $this->github->blobSha($markdown);
            $zennSlug = basename($path, '.md');

            if (! $articleChanged && $images === []) {
                return ['zennSlug' => $zennSlug, 'changed' => false, 'recreated' => false];
            }

            $progress?->__invoke('progress', ['message' => 'Committing article and images.']);
            $this->github->commit(
                $client, $repository, $branch, $headSha, $checkLock,
                "docs: sync {$article->slug} from InkRail",
                $articleChanged ? [$path => $markdown] : [],
                $images,
            );

            $checkLock();
            if ($articleChanged) {
                $progress?->__invoke('progress', ['message' => 'Saving sync state.']);
                $this->rememberSync($article, $repository, $branch, $path, $this->github->blobSha($markdown));
            }
        } catch (ConnectionException|RequestException $exception) {
            throw new ZennPushException('GitHub rejected the request or could not be reached.', previous: $exception);
        }

        return ['zennSlug' => $zennSlug, 'changed' => true, 'recreated' => $recreated];
    }

    private function newPath(PendingRequest $client, Article $article, string $repository, string $branch, string $ref): string
    {
        $attemptedFilenames = [];
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $slug = ($this->resolveSlug)($article->slug, $attemptedFilenames);
            $attemptedFilenames[] = "{$slug}.md";
            $path = "articles/{$slug}.md";

            if (Article::query()->where('zenn_repository', $repository)->where('zenn_branch', $branch)->where('zenn_path', $path)->exists()) {
                continue;
            }

            if ($this->github->remoteSha($client, $repository, $ref, $path) === null) {
                return $path;
            }
        }

        throw new ZennPushException('A new Zenn filename could not be allocated.');
    }

    private function rememberSync(Article $article, string $repository, string $branch, string $path, string $sha): void
    {
        $article->zenn_repository = $repository;
        $article->zenn_branch = $branch;
        $article->zenn_path = $path;
        $article->zenn_sha = $sha;
        $article->zenn_local_sha = $sha;
        $article->save();
    }
}
