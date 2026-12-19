<?php

namespace App\Http\Requests;

use App\Models\Book;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ReorderBookChaptersRequest extends FormRequest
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
        return [
            'order' => ['required', 'array', 'list'],
            'order.*' => ['integer'],
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            /** @var Book $book */
            $book = $this->route('book');
            $expected = $book->chapters()->pluck('id')->sort()->values()->all();
            $given = collect((array) $this->input('order'))->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
            if ($expected !== $given) {
                $validator->errors()->add('order', __('The order must list every chapter of the book exactly once.'));
            }
        }];
    }
}
