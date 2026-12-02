<?php

namespace App\Http\Controllers;

use App\Support\OgpMetadataFetcher;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

class OgpController extends Controller
{
    /**
     * Return Open Graph metadata for a link card.
     */
    public function __invoke(Request $request, OgpMetadataFetcher $fetcher): JsonResponse
    {
        $url = $request->validate(['url' => ['required', 'string', 'url:http,https', 'max:2048']])['url'];
        $key = 'ogp:'.sha1($url);

        $metadata = $this->remembered($key);

        if ($metadata === null) {
            $lock = $this->lock($key);

            if ($lock === false) {
                return response()->json(['message' => 'Metadata is being fetched.'], 404);
            }

            try {
                $metadata = $fetcher->fetch($url) ?: false;
                $this->remember($key, $metadata);
            } finally {
                $lock?->release();
            }
        }

        return $metadata === false
            ? response()->json(['message' => 'Metadata unavailable.'], 404)
            : response()->json($metadata)->header('Cache-Control', 'public, max-age=3600');
    }

    /**
     * Only one request per URL fetches at a time; the others answer at once and the card retries later.
     * Returns false when another request holds the lock and null when locking itself is unavailable.
     */
    private function lock(string $key): Lock|false|null
    {
        try {
            $lock = Cache::lock("{$key}:lock", 15);

            return $lock->get() ? $lock : false;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Link cards are best effort: a cache outage must not turn into a failed response.
     *
     * @return array<string, string|null>|false|null
     */
    private function remembered(string $key): array|false|null
    {
        try {
            return Cache::get($key);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @param  array<string, string|null>|false  $metadata
     */
    private function remember(string $key, array|false $metadata): void
    {
        try {
            Cache::put($key, $metadata, $metadata === false ? now()->addMinutes(2) : now()->addDay());
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
