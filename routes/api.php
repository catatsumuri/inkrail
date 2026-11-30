<?php

use App\Http\Controllers\Api\ArticleController;
use App\Http\Controllers\Api\ArticleImageController;
use App\Http\Middleware\RequireArticleToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.')->middleware([RequireArticleToken::class, 'verified'])->group(function () {
    Route::post('article-images', ArticleImageController::class)->middleware('throttle:article-api-write')->name('article-images.store');
    Route::get('articles', [ArticleController::class, 'index'])->middleware('throttle:article-api-read')->name('articles.index');
    Route::get('articles/{slug}', [ArticleController::class, 'show'])->middleware('throttle:article-api-read')->name('articles.show');
    Route::post('articles', [ArticleController::class, 'store'])->middleware('throttle:article-api-write')->name('articles.store');
    Route::patch('articles/{slug}', [ArticleController::class, 'update'])->middleware('throttle:article-api-write')->name('articles.update');
    Route::delete('articles/{slug}', [ArticleController::class, 'destroy'])->middleware('throttle:article-api-write')->name('articles.destroy');
});
