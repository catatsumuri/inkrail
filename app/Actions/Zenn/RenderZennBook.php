<?php

namespace App\Actions\Zenn;

use App\Models\Book;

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
     * @return array{files: array<string, string>, skipped: list<string>}|null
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

        return ['files' => ["{$directory}/config.yaml" => $config, ...$files], 'skipped' => $skipped];
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
