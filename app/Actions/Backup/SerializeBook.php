<?php

namespace App\Actions\Backup;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns one books row, with its chapters and GitHub file records, into the array stored in an archive's data.json.
 */
class SerializeBook
{
    /**
     * @param  Collection<int|string, string|null>  $usernames
     * @return array<string, mixed>
     */
    public function __invoke(\stdClass $book, $usernames): array
    {
        $chapters = DB::table('book_chapters')->where('book_id', $book->id)->orderBy('position')->orderBy('id')->get();
        /** @var Collection<int|string, Collection<int, \stdClass>> $chapterTranslations */
        $chapterTranslations = DB::table('book_chapter_translations')->whereIn('book_chapter_id', $chapters->pluck('id'))->orderBy('id')->get()->groupBy('book_chapter_id');

        return [
            'sync_id' => $book->sync_id,
            'slug' => $book->slug,
            'cover' => $book->cover,
            'owner' => $usernames->get($book->user_id),
            'topics' => $book->topics !== null ? json_decode($book->topics, true) : [],
            'toc_depth' => $book->toc_depth,
            'price' => $book->price,
            'is_published' => (bool) $book->is_published,
            'published_at' => $book->published_at,
            'created_at' => $book->created_at,
            'updated_at' => $book->updated_at,
            'translations' => DB::table('book_translations')->where('book_id', $book->id)->orderBy('id')->get()
                ->map(fn (object $translation): array => [
                    'locale' => $translation->locale,
                    'title' => $translation->title,
                    'summary' => $translation->summary,
                    'created_at' => $translation->created_at,
                    'updated_at' => $translation->updated_at,
                ])->all(),
            'chapters' => $chapters->map(fn (object $chapter): array => [
                'slug' => $chapter->slug,
                'position' => $chapter->position,
                'free' => (bool) $chapter->free,
                'created_at' => $chapter->created_at,
                'updated_at' => $chapter->updated_at,
                'translations' => ($chapterTranslations->get($chapter->id) ?? collect())->map(fn (\stdClass $translation): array => [
                    'locale' => $translation->locale,
                    'title' => $translation->title,
                    'content' => $translation->content,
                    'created_at' => $translation->created_at,
                    'updated_at' => $translation->updated_at,
                ])->all(),
            ])->all(),
            'github_files' => DB::table('book_github_files')->where('book_id', $book->id)->orderBy('id')->get()
                ->map(fn (object $file): array => [
                    'repository' => $file->repository,
                    'branch' => $file->branch,
                    'path' => $file->path,
                    'remote_sha' => $file->remote_sha,
                    'created_at' => $file->created_at,
                    'updated_at' => $file->updated_at,
                ])->all(),
        ];
    }
}
