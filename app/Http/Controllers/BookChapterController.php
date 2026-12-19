<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReorderBookChaptersRequest;
use App\Http\Requests\StoreBookChapterRequest;
use App\Http\Requests\UpdateBookChapterRequest;
use App\Models\Book;
use App\Models\BookChapter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BookChapterController extends Controller
{
    public function create(Request $request, Book $book): Response
    {
        $this->authorizeOwner($request, $book);

        return Inertia::render('books/chapters/create', [
            'book' => $book->only(['id', 'title']),
        ]);
    }

    public function store(StoreBookChapterRequest $request, Book $book): RedirectResponse
    {
        $this->authorizeOwner($request, $book);

        $chapter = DB::transaction(function () use ($request, $book): BookChapter {
            $chapter = new BookChapter(array_filter([
                'slug' => $request->validated('slug'),
                'free' => $request->boolean('free'),
            ], fn ($value): bool => $value !== null));
            $book->chapters()->save($chapter);
            $chapter->replaceTranslations($request->validated('translations'));

            return $chapter;
        });

        return to_route('books.chapters.edit', [$book, $chapter]);
    }

    public function edit(Request $request, Book $book, BookChapter $chapter): Response
    {
        $this->authorizeOwner($request, $book);

        return Inertia::render('books/chapters/edit', [
            'book' => $book->only(['id', 'title']),
            'chapter' => [
                ...$chapter->only(['id', 'slug', 'free']),
                'translations' => $chapter->translations->mapWithKeys(fn ($translation) => [
                    $translation->locale => $translation->only(['title', 'content']),
                ])->all(),
            ],
        ]);
    }

    public function update(UpdateBookChapterRequest $request, Book $book, BookChapter $chapter): RedirectResponse
    {
        $this->authorizeOwner($request, $book);

        DB::transaction(function () use ($request, $chapter): void {
            $chapter->update(array_filter([
                'slug' => $request->validated('slug'),
                'free' => $request->boolean('free'),
            ], fn ($value): bool => $value !== null));
            $chapter->replaceTranslations($request->validated('translations'));
        });

        return to_route('books.chapters.edit', [$book, $chapter]);
    }

    public function destroy(Request $request, Book $book, BookChapter $chapter): RedirectResponse
    {
        $this->authorizeOwner($request, $book);

        $chapter->delete();

        return to_route('books.show', $book);
    }

    public function reorder(ReorderBookChaptersRequest $request, Book $book): RedirectResponse
    {
        $this->authorizeOwner($request, $book);

        DB::transaction(function () use ($request, $book): void {
            foreach (array_values($request->validated('order')) as $index => $id) {
                $book->chapters()->whereKey($id)->update(['position' => $index + 1]);
            }
        });

        return back();
    }

    private function authorizeOwner(Request $request, Book $book): void
    {
        abort_unless($book->user_id === $request->user()->id, 403);
    }
}
