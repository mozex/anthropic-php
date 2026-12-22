<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Contracts\TransporterContract;
use Anthropic\Exceptions\TransporterException;
use Anthropic\ValueObjects\Transporter\DownloadStream;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

// composed: a file's bytes, as a streamed body gives them (no size, no rewind)
function downloadOf(string $bytes, array $headers): DownloadStream
{
    return DownloadStream::fromResponse(new Response(200, $headers, FnStream::decorate(new NoSeekStream(Utils::streamFor($bytes)), ['getSize' => fn (): ?int => null])));
}

test('a download cut off partway throws instead of ending', function (string $bytes, Closure $read) {
    $download = downloadOf($bytes, ['Content-Length' => '11']);

    expect(fn () => $read($download))->toThrow(TransporterException::class, 'The download was cut off: '.strlen($bytes).' of 11 bytes arrived.');
})->with(['partway' => ['chart'], 'before its first byte' => ['']])->with([
    'read in a loop' => [function (DownloadStream $download): void {
        while (! $download->eof()) {
            $download->read(3);
        }
    }],
    'read at once' => [fn (DownloadStream $download): string => $download->getContents()],
    'as a string' => [fn (DownloadStream $download): string => (string) $download],
]);

test('a whole download reads to its end, its size known', function () {
    $download = downloadOf('chart bytes', ['Content-Length' => '11']);
    $first = $download->read(5);

    expect($first.$download->getContents())->toBe('chart bytes')
        ->and($download->eof())->toBeTrue()
        ->and($download->getSize())->toBe(11)
        ->and($download->isWritable())->toBeFalse()
        ->and(fn () => $download->write('x'))->toThrow(RuntimeException::class);
});

test('a length that does not count what is read is left alone', function (array $headers) {
    $download = downloadOf('chart', $headers);

    expect($download->getContents())->toBe('chart')
        ->and($download->getSize())->toBeNull();
})->with([
    'none' => [[]],
    'not a number' => [['Content-Length' => 'eleven']],
    'of the bytes before the HTTP client decoded them' => [['Content-Length' => '11', 'Content-Encoding' => 'gzip']],
    'beside chunks' => [['Content-Length' => '11', 'Transfer-Encoding' => 'chunked']],
]);

test('a download that can be rewound counts from where it was moved to', function () {
    $download = DownloadStream::fromResponse(new Response(200, ['Content-Length' => '11'], 'chart bytes'));
    $twice = [(string) $download, (string) $download];
    $download->seek(6);

    expect($twice)->toBe(['chart bytes', 'chart bytes'])
        ->and($download->tell())->toBe(6)
        ->and($download->getContents())->toBe('bytes')
        ->and(fn () => $download->read(5) === '' && $download->eof())->not->toThrow(TransporterException::class);
});

test('files and skill versions download through it', function (Closure $download) {
    $transporter = Mockery::mock(TransporterContract::class);
    $transporter->shouldReceive('requestStream')->once()->andReturn(new Response(200, ['Content-Length' => '11'], 'chart'));

    expect(fn () => $download(new Client($transporter))->getContents())->toThrow(TransporterException::class, 'cut off');
})->with([
    'a file' => [fn (Client $client) => $client->files()->downloadStream('file_011CNha8iCJcU1wXNR6q4V8w')],
    "a skill's version" => [fn (Client $client) => $client->skills()->versions()->downloadStream('skill_01AbCdEfGhIjKlMnOpQrStUv', 'skver_01AbCdEfGhIjKlMnOpQrStUv')],
]);
