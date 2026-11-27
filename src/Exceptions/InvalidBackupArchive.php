<?php

declare(strict_types=1);

namespace Topoff\DatabaseDownloader\Exceptions;

use RuntimeException;

/**
 * The archive itself is unusable (incomplete upload, damaged, no dumps inside).
 * A wrong or missing password is not this: that is a configuration error and
 * trying an older archive would not help.
 */
class InvalidBackupArchive extends RuntimeException {}
