<?php

namespace App\Http\Requests;

use App\Models\Book;
use App\Support\ArticleEyecatch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBookRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'min:12', 'max:50', 'regex:/\A[a-z0-9_-]+\z/', Rule::unique(Book::class, 'slug')->ignore($this->route('book'))],
            'cover' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:'.ArticleEyecatch::PATTERN],
            'summary' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'topics' => ['sometimes', 'array', 'list', 'max:5'],
            'topics.*' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
            'is_published' => ['sometimes', 'boolean'],
            'toc_depth' => ['required', 'integer', 'between:0,3'],
            'price' => ['required', 'integer', Rule::in([0, ...range(200, 5000, 100)])],
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var Book $book */
            $book = $this->route('book');
            if ($this->filled('slug') && $this->input('slug') !== $book->slug && $book->githubFiles()->exists()) {
                $validator->errors()->add('slug', __('The slug of a book that was sent to GitHub cannot be changed.'));
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'price.in' => __('The price must be 0, or between 200 and 5000 in steps of 100.'),
            'slug.regex' => __('The slug may only contain a-z, 0-9, hyphen and underscore.'),
        ];
    }
}
