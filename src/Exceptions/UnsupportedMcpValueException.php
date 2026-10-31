<?php

declare(strict_types=1);

namespace Anthropic\Exceptions;

/**
 * An MCP value the Claude API can't take (audio, a resource link, an image or a resource of a type it doesn't read),
 * thrown by the `Tools\Mcp\Mcp` helpers as the official SDKs throw their `UnsupportedMCPValueError`. In a tool's result,
 * the tool runner answers Claude with its message.
 */
class UnsupportedMcpValueException extends InvalidArgumentException {}
