<?php

declare(strict_types=1);

namespace Anthropic\Responses\Concerns;

use Anthropic\Exceptions\TimeoutException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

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

        $byte = self::readWaiting($stream, 1);
        $buffered = $stream->getMetadata('unread_bytes');

        return is_int($buffered) && $buffered > 0 ? $byte.$stream->read($buffered) : $byte;
    }

    /**
     * A read that waits the HTTP client's timeout twice before it fails: a model can think for longer than the timeout
     * without sending anything.
     *
     * @throws TimeoutException when the second read waits it out too
     */
    private static function readWaiting(StreamInterface $stream, int $length): string
    {
        for ($silent = false; ; $silent = true) {
            try {
                return $stream->read($length);
            } catch (RuntimeException $exception) {
                if ($stream->getMetadata('timed_out') !== true) {
                    throw $exception;
                }

                if ($silent) {
                    throw new TimeoutException(new class('The stream timed out: nothing arrived for twice the HTTP client\'s timeout.', 0, $exception) extends RuntimeException implements ClientExceptionInterface {});
                }
            }
        }
    }
}
