<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\ValueObjects\ApiKey;
use Anthropic\ValueObjects\Transporter\BaseUri;
use Anthropic\ValueObjects\Transporter\Headers;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\QueryParams;
use Anthropic\ValueObjects\Upload;
use GuzzleHttp\Psr7\Utils;

/**
 * The multipart body an upload payload sends.
 *
 * @param  array<string, mixed>  $parameters
 */
function multipartBody(array $parameters): string
{
    return (string) Payload::upload('files', $parameters)->toRequest(BaseUri::from('api.anthropic.com/v1'), Headers::withAuthorization(ApiKey::from('foo')), QueryParams::create())->getBody();
}

test('an upload sends its name whole and its content type, with the expiry beside it', function () {
    // composed: the docs' document.pdf, and a skill's file under its directory
    $body = multipartBody(['file' => Upload::fromString('%PDF-1.4', 'document.pdf', 'application/pdf'), 'expires_in_seconds' => 3600]);
    $files = multipartBody(['files' => [Upload::fromString('# Refunds', 'refunds/SKILL.md'), Upload::fromString('print(1)', 'refunds/scripts/check.py', 'text/x-python')]]);

    expect($body)->toContain("Content-Disposition: form-data; name=\"file\"; filename=\"document.pdf\"\r\nContent-Type: application/pdf")
        ->toContain('%PDF-1.4')
        ->toContain("Content-Disposition: form-data; name=\"expires_in_seconds\"\r\n")
        ->and($files)->toContain('name="files[]"; filename="refunds/SKILL.md"')
        ->toContain('name="files[]"; filename="refunds/scripts/check.py"'."\r\nContent-Type: text/x-python");
});

test('an upload without a content type sends none, whatever its path ends in', function () {
    $temp = tempnam(sys_get_temp_dir(), 'anthropic');
    $path = $temp.'.json';
    file_put_contents($path, '{}');

    $body = multipartBody(['file' => Upload::fromPath($path, 'notes.txt')]);

    expect($body)->toContain("Content-Disposition: form-data; name=\"file\"; filename=\"notes.txt\"\r\n\r\n{}")
        ->not->toContain('Content-Type: application/json');

    unlink($path);
    unlink($temp);
});

test('a name a user chose can\'t add a header or close its quotes', function () {
    // composed: a client-chosen name with a quote, a line break and a header after it
    $body = multipartBody(['file' => Upload::fromString('%PDF-1.4', "report\".pdf\r\nX-Injected: yes")]);

    expect($body)->toContain('filename="report%22.pdfX-Injected: yes"')
        ->not->toContain("\r\nX-Injected");
});

test('an upload reads a stream or a path as it is sent, named by it', function () {
    $path = tempnam(sys_get_temp_dir(), 'anthropic');
    file_put_contents($path, 'Hello');

    $fromPath = Upload::fromPath($path, contentType: 'text/plain');
    $fromStream = Upload::fromStream(Utils::streamFor('Hello'), 'greeting.txt');
    $fromResource = Upload::fromStream(fopen($path, 'rb'));

    expect($fromPath->filename)->toBe(basename($path))
        ->and((string) $fromPath->stream)->toBe('Hello')
        ->and($fromStream->filename)->toBe('greeting.txt')
        ->and($fromResource->filename)->toBe(basename($path))
        ->and(fn () => Upload::fromPath($path.'.missing'))->toThrow(InvalidArgumentException::class, 'An upload reads a file that exists and is readable: ['.basename($path).".missing] isn't one.")
        ->and(fn () => Upload::fromStream('Hello'))->toThrow(InvalidArgumentException::class, 'An upload reads a PHP stream resource or a PSR-7 stream, string given.')
        ->and(fn () => Upload::fromString('Hello', ' '))->toThrow(InvalidArgumentException::class, 'An upload needs a filename.')
        ->and(Upload::fromString('Hello', 'greeting.txt', ' ')->headers('file'))->not->toHaveKey('Content-Type');

    unlink($path);
});
