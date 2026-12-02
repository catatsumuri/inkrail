<?php

namespace App\Support;

use App\Models\Article;
use App\Models\ArticleReferrer;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Counts reads of published articles and the hosts readers arrive from.
 * Bots, prefetches, the owner and repeat reads within the window are skipped.
 */
class ArticleViewTracker
{
    public const COOKIE_PREFIX = 'article_viewed_';

    public const WINDOW_MINUTES = 60;

    /** Distinct referrer hosts kept per article; further new hosts are ignored. */
    public const MAX_REFERRER_HOSTS = 200;

    private const BOT_SIGNATURES = [
        'bot', 'crawler', 'spider', 'slurp', 'facebookexternalhit', 'twitterbot',
        'slackbot', 'discordbot', 'linkedinbot', 'embedly', 'curl', 'wget',
    ];

    /**
     * Analytics must never break reading: a failure is reported and the view
     * is dropped (no cookie is set, so the next visit is counted instead).
     */
    public function track(Request $request, Article $article): void
    {
        try {
            if (! $this->shouldCount($request, $article)) {
                return;
            }

            DB::transaction(function () use ($request, $article): void {
                Article::query()->whereKey($article->id)->toBase()->increment('page_views');
                $this->recordReferrer($request, $article);
            });

            Cookie::queue(self::COOKIE_PREFIX.$article->id, '1', self::WINDOW_MINUTES);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function shouldCount(Request $request, Article $article): bool
    {
        return $request->isMethod('GET')
            && $request->user()?->id !== $article->user_id
            && ! $request->hasCookie(self::COOKIE_PREFIX.$article->id)
            && ! $this->isBot($request)
            && ! $this->isPrefetch($request);
    }

    private function isBot(Request $request): bool
    {
        $agent = strtolower((string) $request->userAgent());

        foreach (self::BOT_SIGNATURES as $signature) {
            if (str_contains($agent, $signature)) {
                return true;
            }
        }

        return false;
    }

    private function isPrefetch(Request $request): bool
    {
        return str_contains(strtolower((string) $request->header('Sec-Purpose')), 'prefetch')
            || strtolower((string) $request->header('Purpose')) === 'prefetch'
            || strtolower((string) $request->header('X-Moz')) === 'prefetch'
            || strtolower((string) $request->header('X-Purpose')) === 'preview';
    }

    /**
     * The lower-cased host of the Referer header, or null when it is missing,
     * malformed or points back at this site.
     */
    public function referrerHost(Request $request): ?string
    {
        $referer = mb_substr(trim((string) $request->headers->get('referer')), 0, 2048);
        $parts = $referer === '' ? false : parse_url($referer);

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($host === '' || strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }

        return $host === strtolower($request->getHost()) ? null : $host;
    }

    private function recordReferrer(Request $request, Article $article): void
    {
        $host = $this->referrerHost($request);
        if ($host === null) {
            return;
        }

        $increment = fn (): int => ArticleReferrer::query()
            ->where('article_id', $article->id)->where('host', $host)
            ->incrementEach(['count' => 1], ['last_seen_at' => now()]);

        if ($increment() > 0) {
            return;
        }

        if (ArticleReferrer::query()->where('article_id', $article->id)->count() >= self::MAX_REFERRER_HOSTS) {
            return;
        }

        try {
            ArticleReferrer::query()->create(['article_id' => $article->id, 'host' => $host, 'count' => 1, 'last_seen_at' => now()]);
        } catch (QueryException) {
            $increment();
        }
    }
}
