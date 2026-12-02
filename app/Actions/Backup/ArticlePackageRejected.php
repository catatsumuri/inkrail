<?php

namespace App\Actions\Backup;

use RuntimeException;

/**
 * An article package that must not be imported. The message is safe to show to the user.
 */
class ArticlePackageRejected extends RuntimeException {}
