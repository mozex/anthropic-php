<?php

declare(strict_types=1);

namespace Anthropic\Exceptions;

use RuntimeException;

/**
 * A profile's file that others on the machine could change, or a credentials file they could read, refused as the
 * official SDKs refuse them: a profile decides where its tokens go. The message says how to fix it.
 */
class UnsafeFileException extends RuntimeException {}
