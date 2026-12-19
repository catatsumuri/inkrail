<?php

namespace App\Console\Commands;

use App\Actions\Zenn\RenderZennBook;
use App\Models\Book;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ExportBookToZennCommand extends Command
{
    /** @var string */
    protected $signature = 'books:export-zenn
        {slug? : InkRail book slug (every book when omitted)}
        {--path= : Zenn repository directory (defaults to ZENN_REPOSITORY_PATH)}';

    /** @var string */
    protected $description = 'Write the Japanese version of a book as a Zenn book directory';

    public function handle(RenderZennBook $render): int
    {
        $repository = $this->option('path') ?: config('articles.zenn_repository_path');

        if (! is_string($repository) || ! is_dir($repository.'/books')) {
            $this->error('Zenn repository with a books directory was not found. Pass --path or set ZENN_REPOSITORY_PATH.');

            return self::FAILURE;
        }

        $slug = $this->argument('slug');
        $books = Book::query()->when($slug !== null, fn ($query) => $query->where('slug', $slug))->orderBy('id')->get();

        if ($books->isEmpty()) {
            $this->error('Book was not found.');

            return self::FAILURE;
        }

        $exported = 0;
        foreach ($books as $book) {
            $rendered = $render($book);

            if ($rendered === null) {
                $this->warn("Skipped {$book->slug}: it has no Japanese version.");

                continue;
            }

            foreach ($rendered['files'] as $path => $contents) {
                File::ensureDirectoryExists(dirname("{$repository}/{$path}"));
                File::put("{$repository}/{$path}", $contents);
            }
            if ($rendered['cover'] !== null) {
                File::put("{$repository}/{$rendered['cover']['path']}", $rendered['cover']['bytes']);
            }
            if ($rendered['coverSkipped'] !== null) {
                $this->warn("Skipped the cover of {$book->slug}: ".__($rendered['coverSkipped']));
            }
            foreach ($rendered['skipped'] as $chapterSlug) {
                $this->warn("Skipped chapter {$book->slug}/{$chapterSlug}: it has no Japanese title.");
            }
            $this->info("Exported {$book->slug} to {$repository}/books/{$book->slug}");
            $exported++;
        }

        return $exported > 0 ? self::SUCCESS : self::FAILURE;
    }
}
