<?php

use App\Http\Controllers\Admin\SecurityEventController;
use App\Http\Controllers\ArticleBackupController;
use App\Http\Controllers\ArticleController;
use App\Http\Controllers\ArticleFeedController;
use App\Http\Controllers\ArticleHistoryController;
use App\Http\Controllers\ArticleImageController;
use App\Http\Controllers\ArticlePackageController;
use App\Http\Controllers\BookChapterController;
use App\Http\Controllers\BookController;
use App\Http\Controllers\BookPackageController;
use App\Http\Controllers\BookZennPushController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeleteNotificationController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MarkNotificationAsReadController;
use App\Http\Controllers\OgpController;
use App\Http\Controllers\PublicArticleController;
use App\Http\Controllers\PublicBookController;
use App\Http\Controllers\SandboxController;
use App\Http\Controllers\SandboxImportController;
use App\Http\Controllers\ZennImportController;
use App\Http\Controllers\ZennPushController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::post('sandbox', SandboxController::class)
    ->middleware('throttle:6,1')
    ->block(10, 10)
    ->name('sandbox.start');

Route::post('locale', LocaleController::class)->name('locale.update');

Route::get('images/{path}', [ArticleImageController::class, 'show'])
    ->where('path', '.+\.(png|jpg|jpeg|gif|webp)')
    ->name('images.show');

Route::get('ogp', OgpController::class)->middleware('throttle:60,1')->name('ogp');

Route::get('rss.xml', ArticleFeedController::class)->name('public.articles.feed');

Route::get('p', [PublicArticleController::class, 'index'])
    ->name('public.articles.index');

Route::get('p/{article:slug}.md', [PublicArticleController::class, 'markdown'])->name('public.articles.markdown');

Route::get('p/{article:slug}', [PublicArticleController::class, 'show'])
    ->name('public.articles.show');

Route::get('b', [PublicBookController::class, 'index'])->name('public.books.index');
Route::get('b/{book:slug}', [PublicBookController::class, 'show'])->name('public.books.show');
Route::get('b/{book:slug}/{chapter:slug}', [PublicBookController::class, 'chapter'])->scopeBindings()->name('public.books.chapter');

Route::patch('notifications/{notification}/read', MarkNotificationAsReadController::class)
    ->middleware('auth')
    ->name('notifications.read');

Route::delete('notifications/{notification}', DeleteNotificationController::class)
    ->middleware('auth')
    ->name('notifications.destroy');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('sandbox/import', SandboxImportController::class)->middleware(['can:import-from-zenn', 'throttle:6,1'])->name('sandbox.import');
    Route::get('articles/{article}/history', [ArticleHistoryController::class, 'index'])->name('articles.history');
    Route::post('articles/{article}/translation-review', [ArticleHistoryController::class, 'confirm'])->name('articles.review');
    Route::post('articles/{article}/revisions/{revision}/restore', [ArticleHistoryController::class, 'restore'])->name('articles.restore');
    Route::delete('articles/{article}/translations/{translationLocale}', [ArticleHistoryController::class, 'destroy'])->name('articles.translations.destroy');
    Route::post('article-images', [ArticleImageController::class, 'store'])->middleware('throttle:30,1')->name('article-images.store');
    Route::post('articles/{article}/zenn', ZennPushController::class)->name('articles.zenn.push');
    Route::post('articles/import', [ArticlePackageController::class, 'import'])->middleware('throttle:10,1')->name('articles.package.import');
    Route::get('articles/{article}/package', [ArticlePackageController::class, 'export'])->middleware('throttle:30,1')->name('articles.package.export');
    Route::resource('articles', ArticleController::class);

    Route::get('books', [BookController::class, 'index'])->name('books.index');
    Route::get('books/create', [BookController::class, 'create'])->name('books.create');
    Route::post('books/import', [BookPackageController::class, 'import'])->middleware('throttle:10,1')->name('books.package.import');
    Route::post('books', [BookController::class, 'store'])->name('books.store');
    Route::get('books/{book}', [BookController::class, 'show'])->name('books.show');
    Route::get('books/{book}/package', [BookPackageController::class, 'export'])->middleware('throttle:30,1')->name('books.package.export');
    Route::get('books/{book}/edit', [BookController::class, 'edit'])->name('books.edit');
    Route::patch('books/{book}', [BookController::class, 'update'])->name('books.update');
    Route::patch('books/{book}/cover', [BookController::class, 'updateCover'])->name('books.cover.update');
    Route::post('books/{book}/zenn', BookZennPushController::class)->name('books.zenn.push');
    Route::scopeBindings()->prefix('books/{book}/chapters')->name('books.chapters.')->group(function () {
        Route::get('create', [BookChapterController::class, 'create'])->name('create');
        Route::post('/', [BookChapterController::class, 'store'])->name('store');
        Route::patch('order', [BookChapterController::class, 'reorder'])->name('reorder');
        Route::get('{chapter}/edit', [BookChapterController::class, 'edit'])->name('edit');
        Route::patch('{chapter}', [BookChapterController::class, 'update'])->name('update');
        Route::delete('{chapter}', [BookChapterController::class, 'destroy'])->name('destroy');
    });

    Route::get('dashboard', DashboardController::class)->withoutMiddleware('verified')->name('dashboard');
    Route::post('zenn/import', ZennImportController::class)->middleware('throttle:6,1')->name('zenn.import');

    Route::prefix('backups')->name('backups.')->middleware('throttle:10,1')->where(['filename' => 'inkrail-[0-9]{8}-[0-9]{6}(-[a-z0-9]{4})?\.zip'])->group(function () {
        Route::post('/', [ArticleBackupController::class, 'store'])->withoutMiddleware('verified')->name('store');
        Route::post('upload', [ArticleBackupController::class, 'upload'])->withoutMiddleware('verified')->name('upload');
        Route::get('{filename}', [ArticleBackupController::class, 'download'])->withoutMiddleware('verified')->name('download');
        Route::post('{filename}/restore', [ArticleBackupController::class, 'restore'])->withoutMiddleware('verified')->name('restore');
        Route::delete('{filename}', [ArticleBackupController::class, 'destroy'])->withoutMiddleware('verified')->name('destroy');
    });

    Route::get('admin/security-events', SecurityEventController::class)
        ->middleware('can:view-security-events')
        ->name('admin.security-events.index');
});

require __DIR__.'/settings.php';
