<?php

namespace Database\Seeders;

use App\Actions\StoreArticleImage;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;

/**
 * Sample books for the development user. Safe to run repeatedly: books and
 * chapters are matched by slug and existing rows are left untouched.
 * The first book has a cover and an illustrated first chapter to try images with; the second has no cover.
 */
class BookSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::where('email', 'test@example.com')->firstOrFail();
        $cover = $this->image($user, 'book-cover.png');
        $illustration = $this->image($user, 'chapter-image.png');

        foreach ($this->books() as $data) {
            $book = $user->books()->firstOrCreate(['slug' => $data['slug']], [
                'cover' => $data['cover'] ? $cover->path : null,
                'topics' => $data['topics'],
                'toc_depth' => $data['toc_depth'],
                'price' => $data['price'],
                'is_published' => $data['is_published'],
                'published_at' => $data['is_published'] ? now() : null,
            ]);
            foreach ($data['translations'] as $locale => $translation) {
                $book->translations()->firstOrCreate(['locale' => $locale], $translation);
            }

            foreach ($data['chapters'] as $chapterData) {
                $chapter = $book->chapters()->firstOrCreate(
                    ['slug' => $chapterData['slug']],
                    ['free' => $chapterData['free']],
                );
                foreach ($chapterData['translations'] as $locale => $translation) {
                    if ($chapterData['illustrated'] ?? false) {
                        $translation['content'] .= "\n![InkRail](/images/{$illustration->path})\n";
                    }
                    $chapter->translations()->firstOrCreate(['locale' => $locale], $translation);
                }
            }
        }
    }

    /** Stores a sample image the way an upload would, so it can be sent to Zenn. */
    private function image(User $user, string $file): ArticleImage
    {
        return app(StoreArticleImage::class)($user, new UploadedFile(__DIR__.'/assets/'.$file, $file, 'image/png', null, true));
    }

    /** @return list<array<string, mixed>> */
    private function books(): array
    {
        return [
            [
                'slug' => 'getting-started-with-inkrail',
                'cover' => true,
                'topics' => ['inkrail', 'markdown', 'zenn'],
                'toc_depth' => 2,
                'price' => 0,
                'is_published' => false,
                'translations' => [
                    'en' => ['title' => 'Getting started with InkRail', 'summary' => 'A short guide to writing, organizing and publishing with InkRail.'],
                    'ja' => ['title' => 'InkRail をはじめよう', 'summary' => 'InkRail で書き、整理し、公開するための短いガイドです。'],
                ],
                'chapters' => [
                    [
                        'slug' => 'introduction',
                        'free' => true,
                        'illustrated' => true,
                        'translations' => [
                            'en' => ['title' => 'Introduction', 'content' => "## What is InkRail?\n\nInkRail is a place to write articles and books in Markdown.\n\n:::message\nThis chapter is free to read.\n:::\n\n## What you will learn\n\n- Writing a chapter\n- Reordering chapters\n- Keeping text in more than one language\n"],
                            'ja' => ['title' => 'はじめに', 'content' => "## InkRail とは\n\nInkRail は、記事や本を Markdown で書くための場所です。\n\n:::message\nこのチャプターは無料で読めます。\n:::\n\n## この本で学べること\n\n- チャプターの書き方\n- チャプターの並べ替え\n- 複数の言語で本文を持つ方法\n"],
                        ],
                    ],
                    [
                        'slug' => 'writing-a-chapter',
                        'free' => true,
                        'translations' => [
                            'en' => ['title' => 'Writing a chapter', 'content' => "## Create a chapter\n\nOpen a book and choose **Add chapter**. Give it a title and write the body in Markdown.\n\n```ts\nconst greeting = 'Hello, InkRail';\nconsole.log(greeting);\n```\n\n## Slugs\n\nThe slug is part of the URL. Leave it blank to generate one.\n"],
                            'ja' => ['title' => 'チャプターを書く', 'content' => "## チャプターを作る\n\n本を開いて **チャプターを追加** を選びます。タイトルを付けて、本文を Markdown で書きます。\n\n```ts\nconst greeting = 'Hello, InkRail';\nconsole.log(greeting);\n```\n\n## スラッグ\n\nスラッグは URL の一部になります。空欄にすると自動で作られます。\n"],
                        ],
                    ],
                    [
                        'slug' => 'reordering',
                        'free' => false,
                        'translations' => [
                            'en' => ['title' => 'Reordering chapters', 'content' => "## Drag to reorder\n\nDrag the handle at the left of a chapter to move it. With the keyboard, focus the handle and press the up or down arrow key.\n\n## Why order matters\n\nChapters are read from top to bottom, so put the introduction first.\n"],
                            'ja' => ['title' => 'チャプターを並べ替える', 'content' => "## ドラッグで並べ替え\n\nチャプター左端のつまみをドラッグすると移動できます。キーボードでは、つまみにフォーカスして上下の矢印キーを押します。\n\n## 順序が大切な理由\n\nチャプターは上から順に読まれるので、はじめにを先頭に置きましょう。\n"],
                        ],
                    ],
                    [
                        'slug' => 'wrapping-up',
                        'free' => false,
                        'translations' => [
                            'en' => ['title' => 'Wrapping up', 'content' => "## Next steps\n\nPublish the book when you are ready. Until then it stays a draft that only you can see.\n"],
                            'ja' => ['title' => 'おわりに', 'content' => "## 次のステップ\n\n準備ができたら本を公開しましょう。それまでは、あなただけが見られる下書きのままです。\n"],
                        ],
                    ],
                ],
            ],
            [
                'slug' => 'advanced-markdown-patterns',
                'cover' => false,
                'topics' => ['markdown'],
                'toc_depth' => 3,
                'price' => 0,
                'is_published' => false,
                'translations' => [
                    'en' => ['title' => 'Advanced Markdown patterns', 'summary' => 'Another draft book, with a deeper table of contents.'],
                    'ja' => ['title' => '実践 Markdown パターン集', 'summary' => '目次を深くした、もう1冊の下書きのサンプルです。'],
                ],
                'chapters' => [
                    [
                        'slug' => 'tables-and-lists',
                        'free' => true,
                        'translations' => [
                            'en' => ['title' => 'Tables and lists', 'content' => "## Tables\n\n| Name | Role |\n| --- | --- |\n| Ink | Writing |\n| Rail | Publishing |\n"],
                            'ja' => ['title' => '表とリスト', 'content' => "## 表\n\n| 名前 | 役割 |\n| --- | --- |\n| Ink | 執筆 |\n| Rail | 公開 |\n"],
                        ],
                    ],
                    [
                        'slug' => 'diagrams',
                        'free' => false,
                        'translations' => [
                            'en' => ['title' => 'Diagrams', 'content' => "## Diagrams\n\nThis chapter is still a stub.\n"],
                            'ja' => ['title' => '図を描く', 'content' => "## 図を描く\n\nこのチャプターはまだ下書きです。\n"],
                        ],
                    ],
                ],
            ],
        ];
    }
}
