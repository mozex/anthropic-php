<?php

declare(strict_types=1);

namespace Anthropic\Responses\Concerns;

use Psr\Http\Message\StreamInterface;

/**
 * Reads a live stream as it arrives.
 *
 * @internal
 */
trait ReadsReadyBytes
{
    /**
     * What the stream has ready, waiting only while it has nothing. PHP keeps `fread()` waiting for the whole length
     * asked for when an answer comes in chunks (`Transfer-Encoding: chunked`, as the API streams), which would hand over
     * a stream's events in batches: so one byte is waited for, and the rest of what came with it is then in PHP's buffer.
     */
    private static function readReady(StreamInterface $stream): string
    {
        // a file or memory has it all; a stream without PHP's metadata (one this client splices) gives what it has
        if ($stream->isSeekable() || $stream->getMetadata('unread_bytes') === null) {
            return $stream->read(65536);
        }

        $byte = $stream->read(1);
        $buffered = $stream->getMetadata('unread_bytes');

        return is_int($buffered) && $buffered > 0 ? $byte.$stream->read($buffered) : $byte;
    }
}
