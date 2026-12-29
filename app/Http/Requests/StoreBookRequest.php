<?php

namespace App\Http\Requests;

use App\Models\Book;
use App\Support\BookRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBookRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', ...BookRules::slug(), Rule::unique(Book::class, 'slug')],
            'summary' => BookRules::summary(),
            'topics' => ['sometimes', ...BookRules::topics()],
            'topics.*' => BookRules::topic(),
            'is_published' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'slug.regex' => __('The slug may only contain a-z, 0-9, hyphen and underscore.'),
        ];
    }
}
