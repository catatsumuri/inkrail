<?php

namespace App\Http\Requests;

use App\Models\Book;
use App\Models\BookChapter;
use App\Support\BookRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreBookChapterRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Book $book */
        $book = $this->route('book');

        return $book->user_id === $this->user()?->id;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var Book $book */
        $book = $this->route('book');
        /** @var BookChapter|null $chapter */
        $chapter = $this->route('chapter');

        return [
            'slug' => ['nullable', ...BookRules::chapterSlug(), Rule::unique(BookChapter::class, 'slug')->where('book_id', $book->id)->ignore($chapter)],
            'free' => ['sometimes', 'boolean'],
            'translations' => ['required', 'array:'.implode(',', config('articles.locales'))],
            'translations.*' => ['array:title,content'],
            'translations.*.title' => ['nullable', 'string', 'max:255'],
            'translations.*.content' => ['nullable', 'string'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'slug.regex' => __('The slug may only contain a-z, 0-9, hyphen and underscore.'),
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $translations = (array) $this->input('translations', []);
            $titled = collect($translations)->contains(fn ($translation): bool => filled($translation['title'] ?? null));
            if (! $titled && ! $validator->errors()->has('translations')) {
                $validator->errors()->add('translations', __('Enter a title in at least one language.'));
            }
            /** @var Book $book */
            $book = $this->route('book');
            if ($this->route('chapter') === null && $book->chapters()->count() >= BookChapter::MAX_PER_BOOK) {
                $validator->errors()->add('translations', __('A book can have up to :count chapters.', ['count' => BookChapter::MAX_PER_BOOK]));
            }
        }];
    }
}
