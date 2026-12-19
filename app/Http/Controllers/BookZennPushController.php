<?php

namespace App\Http\Controllers;

use App\Actions\LogSecurityEvent;
use App\Actions\Zenn\PushBookToZenn;
use App\Exceptions\ZennPushException;
use App\Exceptions\ZennRemoteFileMissingException;
use App\Models\Book;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BookZennPushController extends Controller
{
    public function __invoke(Book $book, PushBookToZenn $push, LogSecurityEvent $logSecurityEvent, Request $request): RedirectResponse|StreamedResponse
    {
        Gate::authorize('push-book-to-zenn', $book);
        $recreate = $request->boolean('recreate');

        if ($request->header('Accept') === 'text/event-stream') {
            return response()->stream(function () use ($book, $push, $logSecurityEvent, $recreate): void {
                ignore_user_abort(true);
                $emit = function (string $event, array $data): void {
                    echo 'event: '.$event."\n".'data: '.json_encode([...$data, 'time' => now()->toIso8601String()], JSON_THROW_ON_ERROR)."\n\n";
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                };
                try {
                    $result = $push($book, $emit, $recreate);
                    $logSecurityEvent('book.zenn_pushed', $book, ['zenn_slug' => $result['zennSlug'], 'changed' => $result['changed'], 'files' => $result['files'], 'recreated' => $result['recreated']]);
                    $emit('result', ['status' => $result['changed'] ? 'saved' : 'unchanged', 'message' => $result['changed'] ? 'Saved to GitHub.' : 'The GitHub repository is already up to date.']);
                } catch (\Throwable $exception) {
                    report($exception);
                    $logSecurityEvent->failure('book.zenn_push_failed', $book);
                    $emit('result', $exception instanceof ZennRemoteFileMissingException
                        ? ['status' => 'failed', 'code' => 'remote_missing', 'message' => 'A linked file no longer exists on GitHub. It can be created again.']
                        : ['status' => 'failed', 'message' => $this->failureMessage($exception)]);
                }
            }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache, no-store', 'X-Accel-Buffering' => 'no']);
        }

        try {
            $result = $push($book, recreateIfMissing: $recreate);
        } catch (ZennPushException $exception) {
            report($exception);
            $logSecurityEvent->failure('book.zenn_push_failed', $book);
            Inertia::flash('toast', ['type' => 'error', 'message' => __($exception instanceof ZennRemoteFileMissingException
                ? 'A linked file no longer exists on GitHub. It can be created again.'
                : $this->failureMessage($exception))]);

            return back();
        }

        $logSecurityEvent('book.zenn_pushed', $book, ['zenn_slug' => $result['zennSlug'], 'changed' => $result['changed'], 'files' => $result['files'], 'recreated' => $result['recreated']]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __($result['changed'] ? 'Saved to GitHub.' : 'The GitHub repository is already up to date.')]);

        return back();
    }

    /**
     * The reason of a rejection InkRail raised itself is safe to show; failures of GitHub or the network are not.
     */
    private function failureMessage(\Throwable $exception): string
    {
        if ($exception->getPrevious() instanceof LockTimeoutException) {
            return 'The repository is busy or the sync lock was lost. Try again shortly.';
        }

        return $exception instanceof ZennPushException && $exception->getPrevious() === null
            ? $exception->getMessage()
            : 'The book could not be saved to GitHub.';
    }
}
