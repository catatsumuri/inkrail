<?php

namespace App\Http\Controllers;

use App\Actions\Zenn\RenderZennBook;
use App\Http\Requests\StoreBookRequest;
use App\Http\Requests\UpdateBookRequest;
use App\Models\Book;
use App\Models\BookChapter;
use App\Support\ArticleEyecatch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class BookController extends Controller
{
    public function index(Request $request): Response
    {
        $books = $request->user()->books()->latest('id')->get()
            ->map(fn (Book $book): array => [
                ...$book->only(['id', 'slug', 'title', 'summary', 'topics', 'is_published', 'cover_url']),
            ])->all();

        return Inertia::render('books/index', [
            'books' => $books,
            'packageDataLimitMiB' => round(config()->integer('articles.package_max_data_bytes') / 1_048_576, 2),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('books/create');
    }

    public function store(StoreBookRequest $request): RedirectResponse
    {
        $attributes = $request->validated();
        $attributes['is_published'] = $request->boolean('is_published');
        $attributes['published_at'] = $attributes['is_published'] ? now() : null;
        if (blank($attributes['slug'] ?? null)) {
            unset($attributes['slug']);
        }

        $book = $request->user()->books()->create($attributes);

        return to_route('books.show', $book);
    }

    public function show(Request $request, Book $book): Response
    {
        $this->authorizeOwner($request, $book);

        return Inertia::render('books/show', [
            'book' => $book->only(['id', 'slug', 'title', 'summary', 'topics', 'toc_depth', 'price', 'is_published', 'published_at', 'cover_url']),
            'chapters' => $book->chapters()->get()->map(fn (BookChapter $chapter): array => [
                ...$chapter->only(['id', 'slug', 'title', 'free', 'position']),
            ])->all(),
            'canPushToZenn' => Gate::allows('push-book-to-zenn', $book),
            'zennBlocker' => $this->zennBlocker($book),
        ]);
    }

    public function edit(Request $request, Book $book): Response
    {
        $this->authorizeOwner($request, $book);

        return Inertia::render('books/edit', [
            'book' => $book->only(['id', 'slug', 'cover', 'cover_url', 'title', 'summary', 'topics', 'is_published', 'toc_depth', 'price']),
            'slugLocked' => $book->githubFiles()->exists(),
        ]);
    }

    public function update(UpdateBookRequest $request, Book $book): RedirectResponse
    {
        $this->authorizeOwner($request, $book);

        $attributes = $request->validated();
        if (array_key_exists('is_published', $attributes)) {
            $attributes['published_at'] = $attributes['is_published'] ? ($book->published_at ?? now()) : null;
        }

        $book->update($attributes);

        return to_route('books.show', $book);
    }

    public function updateCover(Request $request, Book $book): RedirectResponse
    {
        $this->authorizeOwner($request, $book);

        $validated = $request->validate(['cover' => ['nullable', 'string', 'max:255', 'regex:'.ArticleEyecatch::PATTERN]]);
        $book->update(['cover' => $validated['cover'] ?? null]);

        return back();
    }

    /** Why the book cannot be sent to Zenn right now, or null when it can. */
    private function zennBlocker(Book $book): ?string
    {
        if ($book->is_published || $book->price !== 0) {
            return 'Only unpublished, free books can be sent to Zenn for now.';
        }

        return $book->translations->contains('locale', RenderZennBook::LOCALE) ? null : 'The book has no Japanese version to send.';
    }

    private function authorizeOwner(Request $request, Book $book): void
    {
        abort_unless($book->user_id === $request->user()->id, 403);
    }
}
