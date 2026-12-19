<?php

namespace App\Actions\Backup;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Writes one book from an archive. An existing book (matched by sync_id) keeps
 * its id and gets its translations and chapters replaced wholesale. The query
 * builder is used on purpose: model events would rewrite translations.
 */
class StoreBook
{
    /**
     * @param  array<string, mixed>  $book
     */
    public function assertNoConflicts(array $book, ?int $existingId, bool $restoreFiles): void
    {
        $slugTaken = DB::table('books')->where('slug', $book['slug'])
            ->when($existingId !== null, fn ($query) => $query->where('id', '!=', $existingId))->exists();

        if ($slugTaken) {
            throw new RuntimeException("Slug \"{$book['slug']}\" is already used by a different book; nothing was restored.");
        }

        if (! $restoreFiles) {
            return;
        }

        foreach ($book['github_files'] ?? [] as $file) {
            $taken = DB::table('book_github_files')
                ->where('repository', $file['repository'])->where('branch', $file['branch'])->where('path', $file['path'])
                ->when($existingId !== null, fn ($query) => $query->where('book_id', '!=', $existingId))->exists();

            if ($taken) {
                throw new RuntimeException("GitHub path \"{$file['path']}\" is already linked to a different book; nothing was restored.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $book
     * @param  callable(?string): int  $resolveUser
     * @return array{id: int, created: bool, skipped_files: int}
     */
    public function __invoke(array $book, ?int $existingId, callable $resolveUser, bool $restoreFiles): array
    {
        $values = [
            'slug' => $book['slug'],
            'cover' => $book['cover'] ?? null,
            'user_id' => $resolveUser($book['owner']),
            'topics' => json_encode($book['topics'] ?? [], JSON_UNESCAPED_UNICODE),
            'toc_depth' => $book['toc_depth'],
            'price' => $book['price'],
            'is_published' => $book['is_published'],
            'published_at' => $book['published_at'] ?? null,
            'created_at' => $book['created_at'],
            'updated_at' => $book['updated_at'],
        ];

        if ($existingId === null) {
            $bookId = DB::table('books')->insertGetId(['sync_id' => $book['sync_id'], ...$values]);
        } else {
            $bookId = $existingId;
            DB::table('books')->where('id', $bookId)->update($values);
            DB::table('book_chapters')->where('book_id', $bookId)->delete();
            DB::table('book_translations')->where('book_id', $bookId)->delete();
        }

        foreach ($book['translations'] as $translation) {
            DB::table('book_translations')->insert(['book_id' => $bookId, ...$translation]);
        }

        foreach ($book['chapters'] as $chapter) {
            $chapterId = DB::table('book_chapters')->insertGetId([
                'book_id' => $bookId,
                ...array_diff_key($chapter, ['translations' => true]),
            ]);

            foreach ($chapter['translations'] as $translation) {
                DB::table('book_chapter_translations')->insert(['book_chapter_id' => $chapterId, ...$translation]);
            }
        }

        $files = $book['github_files'] ?? [];

        if ($restoreFiles) {
            DB::table('book_github_files')->where('book_id', $bookId)->delete();
            foreach ($files as $file) {
                DB::table('book_github_files')->insert(['book_id' => $bookId, ...$file]);
            }
        }

        return ['id' => $bookId, 'created' => $existingId === null, 'skipped_files' => $restoreFiles ? 0 : count($files)];
    }
}
