<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The message is shown to the user as it is, so it must be a fixed, translatable sentence:
 * never put a GitHub response, a path or a token in it. Keep such details in `previous`.
 */
class ZennImportException extends RuntimeException {}
