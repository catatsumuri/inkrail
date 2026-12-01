<?php

namespace App\Exceptions;

/**
 * The linked Zenn file no longer exists on the remote branch, so there is nothing to overwrite
 * and the article can be created again once the user confirms it.
 */
class ZennRemoteFileMissingException extends ZennPushException {}
