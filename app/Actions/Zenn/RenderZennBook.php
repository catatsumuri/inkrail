<?php

namespace App\Actions\Zenn;

use App\Models\ArticleImage;
use App\Models\Book;
use Illuminate\Support\Facades\Storage;

/**
 * Render the Japanese version of a book as the files of a Zenn book: books/<slug>/config.yaml
 * and one markdown file per chapter. A chapter without a Japanese title is skipped.
 */
class RenderZennBook
{
    public const LOCALE = 'ja';

    /**
     * Returns null when the book has no Japanese version.
     *
     * The cover is a binary file Zenn expects as books/<slug>/cover.jpg or cover.png, so it is kept apart from the text files.
     * When the cover cannot be sent, coverSkipped holds the reason as a translatable sentence.
     *
     * @return array{files: array<string, string>, skipped: list<string>, cover: array{path: string, bytes: string}|null, coverSkipped: string|null}|null
     */
    public function __invoke(Book $book): ?array
    {
        $translation = $book->translations->firstWhere('locale', self::LOCALE);

        if ($translation === null) {
            return null;
        }

        $directory = "books/{$book->slug}";
        $files = [];
        $slugs = [];
        $skipped = [];

        foreach ($book->chapters()->get() as $chapter) {
            $chapterTranslation = $chapter->translations->firstWhere('locale', self::LOCALE);

            if ($chapterTranslation === null || trim($chapterTranslation->title) === '') {
                $skipped[] = $chapter->slug;

                continue;
            }

            $header = 'title: '.$this->encode($chapterTranslation->title)."\n";
            if ($chapter->free) {
                $header .= "free: true\n";
            }
            $ending = $chapterTranslation->content === '' || str_ends_with($chapterTranslation->content, "\n") ? '' : "\n";
            $files["{$directory}/{$chapter->slug}.md"] = "---\n{$header}---\n\n{$chapterTranslation->content}{$ending}";
            $slugs[] = $chapter->slug;
        }

        $config = 'title: '.$this->encode($translation->title)."\n"
            .'summary: '.$this->encode($translation->summary ?? '')."\n"
            .'topics: '.$this->encode($book->topics)."\n"
            .'published: '.($book->is_published ? 'true' : 'false')."\n"
            .'price: '.$book->price."\n"
            .'toc_depth: '.$book->toc_depth."\n"
            .'inkrail_id: '.$this->encode($book->sync_id)."\n"
            .($slugs === [] ? "chapters: []\n" : "chapters:\n".implode('', array_map(fn (string $slug): string => '  - '.$this->encode($slug)."\n", $slugs)));

        [$cover, $coverSkipped] = $this->cover($book, $directory);

        return ['files' => ["{$directory}/config.yaml" => $config, ...$files], 'skipped' => $skipped, 'cover' => $cover, 'coverSkipped' => $coverSkipped];
    }

    private const MAX_COVER_BYTES = 3_000_000;

    /** @return array{0: array{path: string, bytes: string}|null, 1: string|null} */
    private function cover(Book $book, string $directory): array
    {
        if ($book->cover === null) {
            return [null, null];
        }

        $extension = ['png' => 'png', 'jpg' => 'jpg', 'jpeg' => 'jpg'][strtolower(pathinfo($book->cover, PATHINFO_EXTENSION))] ?? null;
        if ($extension === null) {
            return [null, 'The cover image was not sent because Zenn only accepts JPEG and PNG covers.'];
        }

        $disk = Storage::disk(ArticleImage::disk());
        $local = ArticleImage::DIRECTORY.'/'.$book->cover;
        $bytes = preg_match('/\A[0-9a-f]{64}\.(png|jpg)\z/', $book->cover) === 1 && $disk->exists($local) && $disk->size($local) <= self::MAX_COVER_BYTES
            ? $disk->get($local)
            : null;

        if (! is_string($bytes) || hash('sha256', $bytes) !== pathinfo($book->cover, PATHINFO_FILENAME)) {
            return [null, 'The cover image was not sent because its file is missing, damaged or over 3 MB.'];
        }

        return [['path' => "{$directory}/cover.{$extension}", 'bytes' => $bytes], null];
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
