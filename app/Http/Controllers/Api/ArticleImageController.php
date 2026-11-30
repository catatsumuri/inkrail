<?php

namespace App\Http\Controllers\Api;

use App\Actions\LogSecurityEvent;
use App\Actions\StoreArticleImage;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreArticleImageRequest;
use Illuminate\Http\JsonResponse;

class ArticleImageController extends Controller
{
    public function __invoke(StoreArticleImageRequest $request, StoreArticleImage $storeImage, LogSecurityEvent $audit): JsonResponse
    {
        $image = $storeImage($request->user(), $request->file('image'));
        $audit('articles.image_uploaded', $image, ['mime' => $image->mime, 'size' => $image->size], causer: $request->user());

        return response()->json(['url' => $image->url()], 201);
    }
}
