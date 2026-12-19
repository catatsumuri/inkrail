<?php

namespace App\Http\Requests;

use App\Models\Book;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBookRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'min:12', 'max:50', 'regex:/\A[a-z0-9_-]+\z/', Rule::unique(Book::class, 'slug')],
            'summary' => ['nullable', 'string', 'max:5000'],
            'topics' => ['sometimes', 'array', 'list', 'max:5'],
            'topics.*' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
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
