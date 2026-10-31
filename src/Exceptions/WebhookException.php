<?php

declare(strict_types=1);

namespace Anthropic\Exceptions;

use Exception;

/**
 * A webhook delivery that can't be trusted or read: a missing or stale header, a signature that doesn't match, a
 * signing secret that isn't one, or a body that isn't a webhook event.
 */
class WebhookException extends Exception {}
