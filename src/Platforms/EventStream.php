<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Responses\Concerns\ReadsReadyBytes;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Reads AWS's event stream encoding (`application/vnd.amazon.eventstream`), the framing Amazon Bedrock's
 * `InvokeModelWithResponseStream` answers in: each message a prelude (its total length, its headers' length and the
 * CRC32 of those eight bytes), typed headers, a payload and the CRC32 of everything before it. One frame at a time, so
 * a long answer streams; a checksum that doesn't match, or a stream that ends inside a frame, throws.
 *
 * @internal
 *
 * @phpstan-type Header array{name: string, type: int, value: bool|int|string}
 * @phpstan-type Frame array{total_length: int, headers_length: int, prelude_crc: int, headers: list<Header>, payload: string, message_crc: int}
 */
class EventStream
{
    use ReadsReadyBytes;

    /**
     * A frame's prelude: its total length, its headers' length and the CRC32 of those eight bytes, 4 bytes each.
     */
    private const PRELUDE = 12;

    /**
     * A frame's prelude and message checksum (4 bytes).
     */
    private const OVERHEAD = self::PRELUDE + 4;

    /**
     * The largest frame read: AWS's limit is 16 MiB of payload and 128 KiB of headers.
     */
    private const MAX_FRAME = 16 * 1024 * 1024 + 128 * 1024 + self::OVERHEAD;

    public function __construct(private readonly StreamInterface $body) {}

    /**
     * The next frame, or null when the stream ends between frames.
     *
     * @return Frame|null
     */
    public function next(): ?array
    {
        $prelude = $this->take(self::PRELUDE);

        if ($prelude === '') {
            return null;
        }

        if (strlen($prelude) < self::PRELUDE) {
            throw new RuntimeException('The event stream ended inside a message.');
        }

        // the length can't be trusted before its checksum, so a corrupted one never decides how much is read
        [$length] = self::prelude($prelude);

        if ($length < self::OVERHEAD || $length > self::MAX_FRAME) {
            throw new RuntimeException("An event stream message can't be {$length} bytes long.");
        }

        $rest = $this->take($length - self::PRELUDE);

        if (strlen($rest) < $length - self::PRELUDE) {
            throw new RuntimeException('The event stream ended inside a message.');
        }

        return self::decode($prelude.$rest);
    }

    /**
     * One whole frame decoded.
     *
     * @return Frame
     */
    public static function decode(string $frame): array
    {
        if (strlen($frame) < self::OVERHEAD) {
            throw new RuntimeException('An event stream message is at least 16 bytes long.');
        }

        [$total, $headersLength, $preludeCrc] = self::prelude(substr($frame, 0, self::PRELUDE));

        if ($total !== strlen($frame) || $headersLength > $total - self::OVERHEAD) {
            throw new RuntimeException('Message checksum mismatch');
        }

        /** @var array{1: int} $crc */
        $crc = unpack('N', substr($frame, -4));

        if ((crc32(substr($frame, 0, -4)) & 0xFFFFFFFF) !== $crc[1]) {
            throw new RuntimeException('Message checksum mismatch');
        }

        return [
            'total_length' => $total,
            'headers_length' => $headersLength,
            'prelude_crc' => $preludeCrc,
            'headers' => self::headers(substr($frame, self::PRELUDE, $headersLength)),
            'payload' => substr($frame, self::PRELUDE + $headersLength, $total - $headersLength - self::OVERHEAD),
            'message_crc' => $crc[1],
        ];
    }

    /**
     * The frame's headers by name (the last of a name wins).
     *
     * @param  Frame  $frame
     * @return array<string, bool|int|string>
     */
    public static function headerValues(array $frame): array
    {
        $values = [];

        foreach ($frame['headers'] as $header) {
            $values[$header['name']] = $header['value'];
        }

        return $values;
    }

    /**
     * The prelude's total length, headers length and checksum, the checksum checked.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function prelude(string $prelude): array
    {
        /** @var array{1: int, 2: int, 3: int} $values */
        $values = unpack('N3', $prelude);

        if ((crc32(substr($prelude, 0, 8)) & 0xFFFFFFFF) !== $values[3]) {
            throw new RuntimeException('Prelude checksum mismatch');
        }

        return [$values[1], $values[2], $values[3]];
    }

    /**
     * The headers: each a name (one byte of length), a type and a value of that type.
     *
     * @return list<Header>
     */
    private static function headers(string $bytes): array
    {
        $headers = [];
        $offset = 0;
        $length = strlen($bytes);

        while ($offset < $length) {
            $nameLength = ord($bytes[$offset]);
            $name = self::slice($bytes, $offset + 1, $nameLength);
            $offset += 1 + $nameLength;
            $type = ord(self::slice($bytes, $offset, 1));
            $offset++;
            // bytes and strings carry their length in two bytes
            $variable = in_array($type, [6, 7], true) ? self::unsigned('n', self::slice($bytes, $offset, 2)) : 0;

            [$value, $size] = match ($type) {
                0 => [true, 0],
                1 => [false, 0],
                2 => [self::signed(ord(self::slice($bytes, $offset, 1)), 8), 1],
                3 => [self::signed(self::unsigned('n', self::slice($bytes, $offset, 2)), 16), 2],
                4 => [self::signed(self::unsigned('N', self::slice($bytes, $offset, 4)), 32), 4],
                // a 64-bit value already reads as signed on a 64-bit PHP
                5, 8 => [self::unsigned('J', self::slice($bytes, $offset, 8)), 8],
                6, 7 => [self::slice($bytes, $offset + 2, $variable), 2 + $variable],
                9 => [self::slice($bytes, $offset, 16), 16],
                default => throw new RuntimeException("An event stream header can't have the type {$type}."),
            };

            $headers[] = ['name' => $name, 'type' => $type, 'value' => $value];
            $offset += $size;
        }

        return $headers;
    }

    /**
     * Exactly the bytes asked for, or the error that the headers end too soon.
     */
    private static function slice(string $bytes, int $offset, int $length): string
    {
        if ($offset + $length > strlen($bytes)) {
            throw new RuntimeException('An event stream message\'s headers end inside a header.');
        }

        return substr($bytes, $offset, $length);
    }

    private static function unsigned(string $format, string $bytes): int
    {
        /** @var array{1: int} $value */
        $value = unpack($format, $bytes);

        return $value[1];
    }

    private static function signed(int $value, int $bits): int
    {
        return $value >= 2 ** ($bits - 1) ? $value - 2 ** $bits : $value;
    }

    /**
     * Up to the bytes asked for, never asking the body for more: PHP keeps a read of an answer sent in chunks waiting for
     * its whole length, so a longer one would hold a frame back until later ones arrived. A network body can answer with
     * less than it was asked for, and can call itself ended as its last byte is read, so only an empty read ends it.
     */
    private function take(int $length): string
    {
        $taken = '';

        while (strlen($taken) < $length && ($chunk = self::readWaiting($this->body, $length - strlen($taken)) ?? '') !== '') {
            $taken .= $chunk;
        }

        return $taken;
    }
}
