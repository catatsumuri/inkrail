<?php

namespace App\Actions\Zenn;

use App\Exceptions\ZennPushException;
use App\Exceptions\ZennRemoteFileMissingException;
use App\Models\Book;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

/**
 * Commit the Japanese version of a book (config.yaml, the chapters, the cover and their missing images) to the
 * Zenn GitHub repository as a single commit. Only files InkRail wrote before are ever overwritten or deleted.
 */
class PushBookToZenn
{
    public function __construct(
        private RenderZennBook $render,
        private WithZennSyncLock $syncLock,
        private SyncZennImages $syncImages,
        private GitHubCommitter $github,
    ) {}

    /**
     * Only unpublished, free books can be sent for now.
     *
     * @throws ZennPushException
     */
    public static function assertSendable(Book $book): void
    {
        if ($book->is_published || $book->price !== 0) {
            throw new ZennPushException('Only unpublished, free books can be sent to Zenn for now.');
        }
    }

    /**
     * @param  bool  $recreateIfMissing  Create the linked files again when they were removed from the remote branch.
     * @return array{zennSlug: string, changed: bool, recreated: bool, files: int}
     *
     * @throws ZennPushException
     * @throws ZennRemoteFileMissingException
     */
    public function __invoke(Book $book, ?Closure $progress = null, bool $recreateIfMissing = false): array
    {
        $progress?->__invoke('progress', ['message' => 'Acquiring repository lock.']);
        try {
            return ($this->syncLock)(function (Closure $checkLock) use ($book, $progress, $recreateIfMissing): array {
                $progress?->__invoke('progress', ['message' => 'Preparing book.']);

                return $this->push($book->refresh(), $checkLock, $progress, $recreateIfMissing);
            });
        } catch (LockTimeoutException $exception) {
            throw new ZennPushException('The repository is busy or the sync lock was lost. Try again shortly.', previous: $exception);
        }
    }

    /** @return array{zennSlug: string, changed: bool, recreated: bool, files: int} */
    private function push(Book $book, Closure $checkLock, ?Closure $progress, bool $recreateIfMissing): array
    {
        $repository = config('services.github_zenn.repository');
        $token = config('services.github_zenn.token');
        $branch = config('services.github_zenn.branch');

        if (! is_string($repository) || ! is_string($token) || ! is_string($branch) || $repository === '' || $token === '' || $branch === '') {
            throw new ZennPushException('The Zenn repository is not configured.');
        }

        self::assertSendable($book);

        $rendered = ($this->render)($book);
        if ($rendered === null) {
            throw new ZennPushException('The book has no Japanese version to send.');
        }
        $files = $rendered['files'];
        $covers = $rendered['cover'] === null ? [] : [$rendered['cover']['path'] => $rendered['cover']['bytes']];
        if ($rendered['coverSkipped'] !== null) {
            $progress?->__invoke('progress', ['message' => $rendered['coverSkipped']]);
        }
        // Every file InkRail owns in the book directory, text and cover alike.
        $managed = $files + $covers;

        $tracked = $book->githubFiles()->get()->keyBy('path');
        if ($tracked->contains(fn ($file): bool => $file->repository !== $repository || $file->branch !== $branch)) {
            throw new ZennPushException('The configured Zenn repository or branch differs from the linked book.');
        }

        try {
            $client = $this->github->client($token, $checkLock, $progress);

            $progress?->__invoke('progress', ['message' => 'Reading the repository head.']);
            $headSha = $this->github->headCommitSha($client, $repository, $branch);
            $remote = $this->github->directoryShas($client, $repository, $headSha, "books/{$book->slug}");

            $recreated = false;
            foreach ($tracked as $path => $file) {
                if (! array_key_exists($path, $remote)) {
                    if (array_key_exists($path, $managed)) {
                        if (! $recreateIfMissing) {
                            throw new ZennRemoteFileMissingException('A Zenn file was deleted since the last sync.');
                        }
                        $recreated = true;
                    }
                } elseif ($remote[$path] !== $file->remote_sha) {
                    throw new ZennPushException('A Zenn file has changed since the last sync. Sending was stopped to protect the remote book.');
                }
            }
            foreach (array_keys($managed) as $path) {
                if (! $tracked->has($path) && array_key_exists($path, $remote)) {
                    throw new ZennPushException('The Zenn repository already has files for this book that InkRail did not send. Sending was stopped to protect them.');
                }
            }

            $writes = [];
            foreach ($managed as $path => $contents) {
                if (($remote[$path] ?? null) !== $this->github->blobSha($contents)) {
                    $writes[$path] = $contents;
                }
            }
            $deletes = array_values(array_filter($tracked->keys()->all(), fn (string $path): bool => ! array_key_exists($path, $managed) && array_key_exists($path, $remote)));

            $progress?->__invoke('progress', ['message' => 'Checking images.']);
            $images = [];
            foreach ($files as $path => $contents) {
                if (str_ends_with($path, '.md')) {
                    $images += ($this->syncImages)($contents, $client, $repository, $headSha);
                }
            }

            if ($writes === [] && $deletes === [] && $images === []) {
                return ['zennSlug' => $book->slug, 'changed' => false, 'recreated' => false, 'files' => 0];
            }

            $progress?->__invoke('progress', ['message' => 'Committing book and images.']);
            $this->github->commit(
                $client, $repository, $branch, $headSha, $checkLock,
                "docs: sync book {$book->slug} from InkRail",
                array_diff_key($writes, $covers), $images + array_intersect_key($writes, $covers), $deletes,
            );

            $checkLock();
            $progress?->__invoke('progress', ['message' => 'Saving sync state.']);
            $this->rememberSync($book, $repository, $branch, $managed, array_values(array_filter($tracked->keys()->all(), fn (string $path): bool => ! array_key_exists($path, $managed))));
        } catch (ConnectionException|RequestException $exception) {
            throw new ZennPushException('GitHub rejected the request or could not be reached.', previous: $exception);
        }

        return ['zennSlug' => $book->slug, 'changed' => true, 'recreated' => $recreated, 'files' => count($writes) + count($deletes)];
    }

    /**
     * @param  array<string, string>  $files  Path => contents of every file now on the remote branch.
     * @param  list<string>  $removed  Paths that are no longer part of the book.
     */
    private function rememberSync(Book $book, string $repository, string $branch, array $files, array $removed): void
    {
        DB::transaction(function () use ($book, $repository, $branch, $files, $removed): void {
            foreach ($files as $path => $contents) {
                $book->githubFiles()->updateOrCreate(
                    ['repository' => $repository, 'branch' => $branch, 'path' => $path],
                    ['remote_sha' => $this->github->blobSha($contents)],
                );
            }
            $book->githubFiles()->whereIn('path', $removed)->delete();
        });
    }
}
