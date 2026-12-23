<?php

declare(strict_types=1);

namespace Anthropic\Responses\Concerns;

use Anthropic\Exceptions\TimeoutException;
use GuzzleHttp\Handler\ChunkedBodyStream;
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
     *
     * @return string|null null when the body was cut off
     */
    private static function readReady(StreamInterface $stream): ?string
    {
        // a file or memory has it all; a stream without PHP's metadata (one this client splices) gives what it has
        if ($stream->isSeekable() || $stream->getMetadata('unread_bytes') === null) {
            return $stream->read(65536);
        }

        if (self::decodesChunksItself($stream)) {
            return self::readWaiting($stream, 65536);
        }

        $byte = self::readWaiting($stream, 1);

        if ($byte === null) {
            return null;
        }

        $buffered = $stream->getMetadata('unread_bytes');

        return is_int($buffered) && $buffered > 0 ? $byte.$stream->read($buffered) : $byte;
    }

    /**
     * Whether the body is one Guzzle decodes itself, from 8.3 on: it gives what it has too, and holds it where PHP's
     * metadata doesn't count it. Every version before puts PHP's own filter on the stream, which keeps a long read waiting.
     */
    private static function decodesChunksItself(StreamInterface $stream): bool
    {
        if (! class_exists(ChunkedBodyStream::class)) {
            return false;
        }

        // a compressed body too, in chunks or not
        if (str_starts_with($stream::class, 'GuzzleHttp\\Handler\\')) {
            return true;
        }

        // one a middleware wrapped, by the header PHP would have left out had it decoded the chunks
        $headers = $stream->getMetadata('wrapper_data');

        return is_array($headers) && preg_grep('/^transfer-encoding:/i', array_filter($headers, is_string(...))) !== [];
    }

    /**
     * What arrived of an error's body, to its end or to where it was cut off or went silent: Guzzle 8 throws there, where
     * Guzzle 7 ends the body.
     */
    private static function arrived(StreamInterface $body): string
    {
        $arrived = '';

        try {
            if ($body->isSeekable()) {
                $body->rewind();
            }

            while (! $body->eof() && ($bytes = $body->read(65536)) !== '') {
                $arrived .= $bytes;
            }
        } catch (RuntimeException) {
        }

        return $arrived;
    }

    /**
     * A read that waits the HTTP client's timeout twice before it fails: a model can think for longer than the timeout
     * without sending anything.
     *
     * @return string|null null when the body was cut off: Guzzle 8 throws then, its body never at its end, where Guzzle 7
     *                     gives an empty string and says it's at the end
     *
     * @throws TimeoutException when the second read waits it out too
     */
    private static function readWaiting(StreamInterface $stream, int $length): ?string
    {
        for ($silent = false; ; $silent = true) {
            try {
                return $stream->read($length);
            } catch (RuntimeException $exception) {
                if ($stream->getMetadata('timed_out') !== true) {
                    return str_starts_with($exception->getMessage(), 'Response body ended before') ? null : throw $exception;
                }

                if ($silent) {
                    throw new TimeoutException(new class('The stream timed out: nothing arrived for twice the HTTP client\'s timeout.', 0, $exception) extends RuntimeException implements ClientExceptionInterface {});
                }
            }
        }
    }
}
