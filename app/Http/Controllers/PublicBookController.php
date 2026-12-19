<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\BookChapter;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PublicBookController extends Controller
{
    public function index(Request $request): Response
    {
        $forcedLocale = $this->forceLocale($request);

        return Inertia::render('books/public-index', [
            'forcedLocale' => $forcedLocale,
            'social' => $this->socialMetadata(__('Public books'), __('Books that bring chapters together.'), 'website', route('public.books.index')),
            'books' => Book::query()->publiclyVisible()->withCount('chapters')
                ->latest('id')->paginate(20)->withQueryString()->through(fn (Book $book): array => [
                    ...$book->only(['title', 'slug', 'summary', 'topics', 'price', 'cover_url']),
                    'chapters_count' => $book->chapters_count,
                    ...$book->languageMetadata(),
                ]),
        ]);
    }

    public function show(Request $request, Book $book): Response
    {
        $forcedLocale = $this->authorizeVisible($request, $book);

        return Inertia::render('books/public-show', [
            'forcedLocale' => $forcedLocale,
            'social' => $this->socialMetadata($book->title, (string) $book->summary, 'book', route('public.books.show', $book->slug), $book->cover_url === null ? null : url($book->cover_url)),
            'book' => [
                ...$book->only(['title', 'slug', 'summary', 'topics', 'price', 'cover_url']),
                ...$book->languageMetadata(),
                'chapters' => $book->chapterOutline()->map(fn (BookChapter $chapter): array => [
                    'title' => $chapter->title,
                    'slug' => $chapter->slug,
                    'free' => $chapter->free,
                    'readable' => $this->isReadable($book, $chapter),
                ])->all(),
            ],
        ]);
    }

    public function chapter(Request $request, Book $book, BookChapter $chapter): Response
    {
        $forcedLocale = $this->authorizeVisible($request, $book);
        abort_unless($this->isReadable($book, $chapter), 404);

        $chapters = $book->chapterOutline();
        $position = $chapters->search(fn (BookChapter $candidate): bool => $candidate->is($chapter));
        $link = fn (?BookChapter $other): ?array => $other === null || ! $this->isReadable($book, $other) ? null : ['title' => $other->title, 'slug' => $other->slug];

        return Inertia::render('books/public-chapter', [
            'forcedLocale' => $forcedLocale,
            'social' => $this->socialMetadata($chapter->title.' | '.$book->title, (string) $book->summary, 'article', route('public.books.chapter', [$book->slug, $chapter->slug])),
            'book' => [
                'title' => $book->title,
                'slug' => $book->slug,
                'cover_url' => $book->cover_url,
                'tocDepth' => $book->toc_depth,
                'chapters' => $chapters->map(fn (BookChapter $other): array => [
                    'title' => $other->title,
                    'slug' => $other->slug,
                    'readable' => $this->isReadable($book, $other),
                ])->all(),
            ],
            'chapter' => [
                ...$chapter->only(['title', 'content', 'slug']),
                'resolvedLocale' => $chapter->resolvedTranslation()?->locale,
                'previous' => $position === false ? null : $link($chapters->get($position - 1, null)),
                'next' => $position === false ? null : $link($chapters->get($position + 1)),
            ],
        ]);
    }

    private function isReadable(Book $book, BookChapter $chapter): bool
    {
        return $book->price === 0 || $chapter->free;
    }

    private function authorizeVisible(Request $request, Book $book): ?string
    {
        $locale = $this->forceLocale($request);
        abort_unless(Book::query()->publiclyVisible()->whereKey($book->getKey())->exists(), 404);

        return $locale;
    }

    /** The language the reader asked for with ?lang=, which every link on the page has to carry on. */
    private function forceLocale(Request $request): ?string
    {
        $locale = $request->validate(['lang' => ['nullable', Rule::in(config('articles.locales'))]])['lang'] ?? null;
        if ($locale !== null) {
            app()->setLocale($locale);
        }

        return $locale;
    }
}
