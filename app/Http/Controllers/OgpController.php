<?php

namespace App\Http\Controllers;

use App\Support\OgpMetadataFetcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class OgpController extends Controller
{
    /**
     * Return Open Graph metadata for a link card.
     */
    public function __invoke(Request $request, OgpMetadataFetcher $fetcher): JsonResponse
    {
        $url = $request->validate(['url' => ['required', 'string', 'url:http,https', 'max:2048']])['url'];
        $key = 'ogp:'.sha1($url);

        $metadata = Cache::get($key);

        if ($metadata === null) {
            $metadata = $fetcher->fetch($url) ?: false;
            Cache::put($key, $metadata, $metadata === false ? now()->addMinutes(10) : now()->addDay());
        }

        return $metadata === false
            ? response()->json(['message' => 'Metadata unavailable.'], 404)
            : response()->json($metadata)->header('Cache-Control', 'public, max-age=3600');
    }
}
