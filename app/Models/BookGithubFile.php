<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file InkRail wrote to the Zenn repository for a book, with the blob SHA it had then.
 *
 * @property int $book_id
 * @property string $repository
 * @property string $branch
 * @property string $path
 * @property string $remote_sha
 */
#[Fillable(['repository', 'branch', 'path', 'remote_sha'])]
class BookGithubFile extends Model
{
    /** @return BelongsTo<Book, $this> */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}
