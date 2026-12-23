<?php

declare(strict_types=1);

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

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
 * The base URI of a server in a process of its own, which reads one request, runs the code with its connection as `$c`,
 * and closes it. `$chunk()` sends text as one HTTP chunk.
 */
function answeringServer(string $code): string
{
    static $servers = [];
    $script = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $c = stream_socket_accept($server, 30);
        for ($sent = ''; ! str_contains($sent, "\r\n\r\n");) { $sent .= fread($c, 8192); }
        preg_match('/content-length: (\d+)/i', $sent, $length);
        for ($body = explode("\r\n\r\n", $sent, 2)[1]; strlen($body) < (int) ($length[1] ?? 0);) { $body .= fread($c, 8192); }
        $chunk = function (string $text) use ($c): void { fwrite($c, dechex(strlen($text))."\r\n{$text}\r\n"); };
        PHP;
    $process = proc_open([PHP_BINARY, '-r', "{$script}\n{$code}\nfclose(\$c);"], [1 => ['pipe', 'w']], $pipes);

    // kept, since a process dropped is waited for
    $servers[] = [$process, $pipes];

    return 'http://'.trim((string) fgets($pipes[1])).'/v1';
}
