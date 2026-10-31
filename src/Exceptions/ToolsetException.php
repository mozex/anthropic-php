<?php

declare(strict_types=1);

namespace Anthropic\Exceptions;

use LogicException;

/**
 * A toolset handler set up or driven wrong (a `confirm` it needs and lacks, a `browserState()` that throws, a tool
 * runner asked to add a toolset): the run stops, and nothing reaches Claude, as the official SDKs' toolset usage errors
 * do.
 */
class ToolsetException extends LogicException {}
