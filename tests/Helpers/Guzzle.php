<?php

declare(strict_types=1);

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * What the installed Guzzle throws when no response came back, a refused connection apart.
 */
function guzzleUnanswered(string $message, RequestInterface $request): TransferException
{
    return ClientInterface::MAJOR_VERSION >= 8 ? new NetworkException($message, $request) : new RequestException($message, $request);
}

/**
 * What the installed Guzzle throws when a response's body was cut off.
 */
function guzzleCutOff(string $message, RequestInterface $request, ResponseInterface $response): TransferException
{
    return ClientInterface::MAJOR_VERSION >= 8 ? new ResponseTransferException($message, $request, $response) : new RequestException($message, $request, $response);
}

/**
 * The installed Guzzle's base exception, which says nothing of what failed.
 */
function guzzleFailure(string $message, RequestInterface $request): TransferException
{
    return new TransferException($message, ...(ClientInterface::MAJOR_VERSION >= 8 ? [$request] : []));
}

/**
 * A network body that gives what arrived, then throws as Guzzle 8's does when it was cut off.
 */
function cutOffBody(string $arrived): StreamInterface
{
    $pieces = [$arrived];
    $read = function () use (&$pieces): string {
        return array_shift($pieces) ?? throw new RuntimeException('Response body ended before the declared Content-Length was reached');
    };
    // read whole, what arrived is lost
    $contents = function () use ($read): string {
        for ($contents = ''; ; $contents .= $read());
    };

    return FnStream::decorate(new NoSeekStream(Utils::streamFor('')), ['eof' => fn (): bool => false, 'read' => $read, 'getContents' => $contents, '__toString' => $contents]);
}

/**
 * The base URI of a server in a process of its own, which reads one request, runs the code with its connection as `$c`,
 * and closes it. `$chunk()` sends text as one HTTP chunk.
 */
function answeringServer(string $code): string
{
    static $servers = null;

    // one that still answers when the suite ends is stopped
    if ($servers === null) {
        $servers = new ArrayObject;
        register_shutdown_function(fn () => array_map(fn (array $server): bool => proc_terminate($server[0]), $servers->getArrayCopy()));
    }

    $script = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $c = stream_socket_accept($server, 30);
        for ($sent = ''; ! str_contains($sent, "\r\n\r\n");) { $sent .= fread($c, 8192); feof($c) && exit; }
        preg_match('/content-length: (\d+)/i', $sent, $length);
        for ($body = explode("\r\n\r\n", $sent, 2)[1]; strlen($body) < (int) ($length[1] ?? 0);) { $body .= fread($c, 8192); feof($c) && exit; }
        $chunk = function (string $text) use ($c): void { fwrite($c, dechex(strlen($text))."\r\n{$text}\r\n"); };
        PHP;
    $process = proc_open([PHP_BINARY, '-r', "{$script}\n{$code}\nfclose(\$c);"], [1 => ['pipe', 'w']], $pipes);

    $servers[] = [$process, $pipes];

    return 'http://'.trim((string) fgets($pipes[1])).'/v1';
}

/**
 * A network body whose reads fail where null is queued, as PHP's do on a timeout or a broken connection.
 *
 * @param  list<string|null>  $pieces
 */
function stallingBody(array $pieces, bool $timesOut): StreamInterface
{
    return FnStream::decorate(new NoSeekStream(Utils::streamFor('')), [
        'read' => function (int $length) use (&$pieces): string {
            if ($pieces === []) {
                return '';
            }

            $piece = array_shift($pieces);

            if ($piece === null) {
                throw new RuntimeException('Unable to read from stream');
            }

            if (strlen($piece) > $length) {
                array_unshift($pieces, substr($piece, $length));
            }

            return substr($piece, 0, $length);
        },
        'eof' => function () use (&$pieces): bool {
            return $pieces === [];
        },
        'getMetadata' => fn (?string $key = null): mixed => ['unread_bytes' => 0, 'timed_out' => $timesOut][$key] ?? null,
    ]);
}
