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

test('a directory becomes its files, each named with the directory and its path inside, a linked directory left out', function () {
    // composed: the guide's skill with its script under scripts/, beside a directory linked into it and an empty one
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anthropic-'.bin2hex(random_bytes(4));
    $skill = $base.DIRECTORY_SEPARATOR.'financial_skill';
    mkdir($skill.DIRECTORY_SEPARATOR.'scripts', recursive: true);
    mkdir($base.DIRECTORY_SEPARATOR.'elsewhere');
    mkdir($base.DIRECTORY_SEPARATOR.'empty');
    file_put_contents($skill.DIRECTORY_SEPARATOR.'SKILL.md', skillsGuideFiles()['financial_skill/SKILL.md']);
    file_put_contents($skill.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'analyze.py', skillsGuideFiles()['financial_skill/analyze.py']);
    file_put_contents($base.DIRECTORY_SEPARATOR.'elsewhere'.DIRECTORY_SEPARATOR.'secret.txt', 'not part of the skill');
    $link = $skill.DIRECTORY_SEPARATOR.'linked';
    memoryLink($base.DIRECTORY_SEPARATOR.'elsewhere', $link);

    try {
        // a trailing separator and a relative part still name it by the directory itself
        $uploads = Upload::fromDirectory($skill.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR);

        expect(is_dir($link))->toBeTrue()
            ->and(array_map(fn (Upload $upload): string => $upload->filename, $uploads))->toBe(['financial_skill/SKILL.md', 'financial_skill/scripts/analyze.py'])
            ->and((string) $uploads[0]->stream)->toBe(skillsGuideFiles()['financial_skill/SKILL.md'])
            ->and($uploads[0]->contentType)->toBeNull()
            ->and(fn () => Upload::fromDirectory($base.DIRECTORY_SEPARATOR.'missing'))->toThrow(InvalidArgumentException::class, "An upload reads a directory that exists: [missing] isn't one.")
            ->and(fn () => Upload::fromDirectory($base.DIRECTORY_SEPARATOR.'empty'))->toThrow(InvalidArgumentException::class, 'The directory [empty] holds no file to upload.')
            // a blank path would be the working directory
            ->and(fn () => Upload::fromDirectory(' '))->toThrow(InvalidArgumentException::class, 'An upload reads a directory: none was given.');

        // a link to the skill's directory names it by the link, as Python's files_from_dir() does
        $named = $base.DIRECTORY_SEPARATOR.'refunds';
        memoryLink($skill, $named);
        $linked = Upload::fromDirectory($named);

        expect($linked[0]->filename)->toBe('refunds/SKILL.md');

        foreach ($linked as $upload) {
            $upload->stream->close();
        }
    } finally {
        foreach ($uploads ?? [] as $upload) {
            $upload->stream->close();
        }

        // PHP's stat cache can hold a junction as gone once its path was resolved
        clearstatcache(true);

        foreach ([$link, $base.DIRECTORY_SEPARATOR.'refunds'] as $made) {
            if (is_link($made) || file_exists($made)) {
                PHP_OS_FAMILY === 'Windows' ? rmdir($made) : unlink($made);
            }
        }

        unlink($skill.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'analyze.py');
        unlink($skill.DIRECTORY_SEPARATOR.'SKILL.md');
        unlink($base.DIRECTORY_SEPARATOR.'elsewhere'.DIRECTORY_SEPARATOR.'secret.txt');
        array_map(rmdir(...), [$skill.DIRECTORY_SEPARATOR.'scripts', $skill, $base.DIRECTORY_SEPARATOR.'elsewhere', $base.DIRECTORY_SEPARATOR.'empty', $base]);
    }
});

test('a directory\'s dot files go too, and one that can\'t be read throws rather than being left out', function () {
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anthropic-'.bin2hex(random_bytes(4));
    $closed = $base.DIRECTORY_SEPARATOR.'closed';
    mkdir($closed, recursive: true);
    file_put_contents($base.DIRECTORY_SEPARATOR.'.env.example', 'KEY=');
    file_put_contents($base.DIRECTORY_SEPARATOR.'SKILL.md', skillsGuideFiles()['financial_skill/SKILL.md']);

    try {
        $names = array_map(fn (Upload $upload): string => $upload->filename, Upload::fromDirectory($base));
        // Windows has no mode for it: an entry in its access list
        PHP_OS_FAMILY === 'Windows' ? exec('icacls '.escapeshellarg($closed).' /deny *S-1-1-0:(RD) 2>&1') : chmod($closed, 0000);
        // scandir() warns, which PHPUnit reports even under @
        set_error_handler(static fn (): bool => true);

        try {
            expect($names)->toBe([basename($base).'/.env.example', basename($base).'/SKILL.md'])
                ->and(fn () => Upload::fromDirectory($base))->toThrow(InvalidArgumentException::class, basename($base)."/closed] can't be read");
        } finally {
            restore_error_handler();
        }
    } finally {
        PHP_OS_FAMILY === 'Windows' ? exec('icacls '.escapeshellarg($closed).' /remove:d *S-1-1-0 2>&1') : chmod($closed, 0700);
        rmdir($closed);
        unlink($base.DIRECTORY_SEPARATOR.'.env.example');
        unlink($base.DIRECTORY_SEPARATOR.'SKILL.md');
        rmdir($base);
    }
})->skip(fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root reads anything');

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

test('a directory\'s files are opened one at a time as the request reaches them, and can be sent twice', function () {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anthropic-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $files = array_map(fn (int $number): string => $directory.DIRECTORY_SEPARATOR."{$number}.md", range(1, 5));
    array_map(fn (string $file) => file_put_contents($file, 'draft'), $files);
    $open = fn (): int => count(array_filter(get_resources('stream'), fn ($stream): bool => str_starts_with((string) (stream_get_meta_data($stream)['uri'] ?? ''), $directory)));

    try {
        $uploads = Upload::fromDirectory($directory);
        $opened = $open();
        // one written since goes as it is when it's sent
        file_put_contents($files[4], 'final');
        $first = multipartBody(['files' => $uploads]);
        $stream = $uploads[4]->stream;

        expect($opened)->toBe(0)
            ->and($open())->toBe(0)
            ->and(substr_count($first, 'draft'))->toBe(4)
            ->and(substr_count($first, 'final'))->toBe(1)
            ->and(substr_count(multipartBody(['files' => $uploads]), 'draft'))->toBe(4)
            ->and((string) $stream)->toBe('final')
            ->and([$stream->eof(), $stream->read(5), $stream->tell(), $stream->getSize(), $stream->getMetadata('uri')])->toBe([true, '', 5, 5, $files[4]]);

        $stream->seek(1);
        $none = [$stream->read(0), $stream->tell()];
        $read = $stream->read(2);
        $stream->seek(-2, SEEK_CUR);

        expect([$none, $read, $stream->getContents(), $open()])->toBe([['', 1], 'in', 'inal', 0]);

        unlink($files[0]);

        expect(fn () => multipartBody(['files' => $uploads]))->toThrow(RuntimeException::class, 'The file [1.md] can\'t be opened for the upload any more.');
    } finally {
        array_map(fn (string $file): bool => ! file_exists($file) || unlink($file), $files);
        rmdir($directory);
    }
});
