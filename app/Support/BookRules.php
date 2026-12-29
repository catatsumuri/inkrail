<?php

namespace App\Support;

use App\Models\Book;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * The limits on a book's values, shared by the edit forms and the package
 * import so that neither accepts what the other refuses. Presence rules and
 * uniqueness differ between them and stay with the caller.
 */
class BookRules
{
    private const SLUG = 'regex:/\A[a-z0-9_-]+\z/';

    /** @return list<string> */
    public static function slug(): array
    {
        return ['string', 'min:12', 'max:50', self::SLUG];
    }

    /** @return list<string> */
    public static function chapterSlug(): array
    {
        return ['string', 'max:50', self::SLUG];
    }

    /** @return list<string> */
    public static function summary(): array
    {
        return ['nullable', 'string', 'max:5000'];
    }

    /** @return list<string> */
    public static function topics(): array
    {
        return ['array', 'list', 'max:5'];
    }

    /** @return list<string> */
    public static function topic(): array
    {
        return ['required', 'string', 'max:255', 'distinct:ignore_case'];
    }

    /** @return list<string> */
    public static function tocDepth(): array
    {
        return ['integer', 'between:0,3'];
    }

    /** @return list<string|In> */
    public static function price(): array
    {
        return ['integer', Rule::in(Book::allowedPrices())];
    }
}
