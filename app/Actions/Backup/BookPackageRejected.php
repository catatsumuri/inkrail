<?php

namespace App\Actions\Backup;

use RuntimeException;

/**
 * A book package that must not be imported. The message is safe to show to the user.
 */
class BookPackageRejected extends RuntimeException {}
