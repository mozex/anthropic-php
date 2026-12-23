<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Testing\ClientFake;
use Anthropic\Tools\Memory\FilesystemMemoryTool;
use Anthropic\Tools\Memory\StoredMemoryTool;

// The memory tool page's commands and their example paths and texts; the replies composed in the default fake's
// envelope.

beforeEach(function () {
    $this->base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'memory-test-'.bin2hex(random_bytes(6));
    $this->memory = new FilesystemMemoryTool($this->base);
    $this->root = $this->base.DIRECTORY_SEPARATOR.'memories';
});

afterEach(function () {
    // a link is removed by whichever of the two takes it here
    set_error_handler(fn (): bool => true);

    try {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($items as $item) {
            unlink($item->getPathname()) || rmdir($item->getPathname());
        }

        rmdir($this->base);
    } finally {
        restore_error_handler();
    }
});

/**
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>
 */
function memoryCall(StoredMemoryTool $memory, array $input): array
{
    return $memory->result(['type' => 'tool_use', 'id' => 'toolu_01C4D5E6F7G8H9I0J1K2L3M4', 'name' => 'memory', 'input' => $input]);
}

test('the definition is the docs\' entry, with the other keys given', function () {
    expect((new FilesystemMemoryTool($this->base))->toArray())->toBe(['type' => 'memory_20250818', 'name' => 'memory'])
        ->and((new FilesystemMemoryTool($this->base, ['cache_control' => ['type' => 'ephemeral']]))->toArray())->toBe(['type' => 'memory_20250818', 'name' => 'memory', 'cache_control' => ['type' => 'ephemeral']])
        ->and(fn () => new FilesystemMemoryTool($this->base, ['name' => 'notes']))->toThrow(InvalidArgumentException::class)
        ->and(is_dir($this->root))->toBeTrue()
        ->and($this->memory->handles(['type' => 'tool_use', 'name' => 'memory']))->toBeTrue()
        ->and($this->memory->handles(['type' => 'tool_use', 'name' => 'memory', 'toolset_name' => 'computer']))->toBeFalse();
});

test('view lists a directory two levels deep, hidden items and node_modules left out, each size in the docs\' form', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => "Meeting notes:\n- Discussed project timeline\n- Next steps defined\n"]);
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/customers/acme/preferences.txt', 'file_text' => str_repeat('x', 1536)]);
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/customers/acme/deep/too_deep.txt', 'file_text' => 'x']);
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/.hidden', 'file_text' => 'x']);
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/node_modules/x.js', 'file_text' => 'x']);

    expect(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories']))->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01C4D5E6F7G8H9I0J1K2L3M4', 'content' => implode("\n", [
        'Here\'re the files and directories up to 2 levels deep in /memories, excluding hidden items and node_modules:',
        "1.6K\t/memories",
        "1.5K\t/memories/customers/",
        "1.5K\t/memories/customers/acme/",
        "65B\t/memories/notes.txt",
    ])])
        // an empty store is no error: the header and the directory itself
        ->and(memoryCall(new FilesystemMemoryTool($this->base.DIRECTORY_SEPARATOR.'empty'), ['command' => 'view', 'path' => '/memories'])['content'])
        ->toBe("Here're the files and directories up to 2 levels deep in /memories, excluding hidden items and node_modules:\n0B\t/memories");
});

test('view shows a file\'s lines numbered six wide, a range of them, and refuses a path that does not exist', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => "Meeting notes:\n- Discussed project timeline\n- Next steps defined\n"]);

    expect(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/notes.txt'])['content'])
        ->toBe("Here's the content of /memories/notes.txt with line numbers:\n     1\tMeeting notes:\n     2\t- Discussed project timeline\n     3\t- Next steps defined\n     4\t")
        ->and(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/notes.txt', 'view_range' => [2, 3]])['content'])
        ->toBe("Here's the content of /memories/notes.txt with line numbers:\n     2\t- Discussed project timeline\n     3\t- Next steps defined")
        ->and(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/notes.txt', 'view_range' => [3, -1]])['content'])
        ->toBe("Here's the content of /memories/notes.txt with line numbers:\n     3\t- Next steps defined\n     4\t")
        ->and(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/missing.txt']))
        ->toMatchArray(['content' => 'The path /memories/missing.txt does not exist. Please provide a valid path.', 'is_error' => true]);

    file_put_contents($this->root.DIRECTORY_SEPARATOR.'long.txt', str_repeat("\n", 1000000));

    expect(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/long.txt'])['content'])->toBe('File /memories/long.txt exceeds maximum line limit of 999,999 lines.');
});

test('create never writes over a file, and str_replace replaces the one occurrence, showing the lines around it', function () {
    expect(memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/preferences.txt', 'file_text' => "Name: Ada\nFavorite color: blue\nCity: Paris\n"])['content'])->toBe('File created successfully at: /memories/preferences.txt')
        ->and(memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/preferences.txt', 'file_text' => 'x']))->toMatchArray(['content' => 'Error: File /memories/preferences.txt already exists', 'is_error' => true])
        ->and(memoryCall($this->memory, ['command' => 'str_replace', 'path' => '/memories/preferences.txt', 'old_str' => 'Favorite color: blue', 'new_str' => 'Favorite color: green'])['content'])
        ->toBe("The memory file has been edited. Here is the snippet showing the change (with line numbers):\n     1\tName: Ada\n     2\tFavorite color: green\n     3\tCity: Paris\n     4\t")
        ->and(file_get_contents($this->root.DIRECTORY_SEPARATOR.'preferences.txt'))->toBe("Name: Ada\nFavorite color: green\nCity: Paris\n")
        ->and(memoryCall($this->memory, ['command' => 'str_replace', 'path' => '/memories/preferences.txt', 'old_str' => 'Favorite color: blue', 'new_str' => 'x'])['content'])
        ->toBe('No replacement was performed, old_str `Favorite color: blue` did not appear verbatim in /memories/preferences.txt.')
        ->and(memoryCall($this->memory, ['command' => 'str_replace', 'path' => '/memories/preferences.txt', 'old_str' => 'a', 'new_str' => 'x'])['content'])
        ->toBe('No replacement was performed. Multiple occurrences of old_str `a` in lines: 1, 2, 3. Please ensure it is unique')
        // a directory has no text: the docs' "does not exist"
        ->and(memoryCall($this->memory, ['command' => 'str_replace', 'path' => '/memories', 'old_str' => 'a', 'new_str' => 'x'])['content'])
        ->toBe('Error: The path /memories does not exist. Please provide a valid path.');
});

test('insert adds a line after the one named, 0 for the start, and refuses a line past the end', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/todo.txt', 'file_text' => "- Write the tests\n- Ship the release\n"]);

    expect(memoryCall($this->memory, ['command' => 'insert', 'path' => '/memories/todo.txt', 'insert_line' => 2, 'insert_text' => "- Review memory tool documentation\n"])['content'])->toBe('The file /memories/todo.txt has been edited.')
        ->and(memoryCall($this->memory, ['command' => 'insert', 'path' => '/memories/todo.txt', 'insert_line' => 0, 'insert_text' => 'TODO:'])['content'])->toBe('The file /memories/todo.txt has been edited.')
        ->and(file_get_contents($this->root.DIRECTORY_SEPARATOR.'todo.txt'))->toBe("TODO:\n- Write the tests\n- Ship the release\n- Review memory tool documentation\n")
        ->and(memoryCall($this->memory, ['command' => 'insert', 'path' => '/memories/todo.txt', 'insert_line' => 5, 'insert_text' => 'x']))
        ->toMatchArray(['content' => 'Error: Invalid `insert_line` parameter: 5. It should be within the range of lines of the file: [0, 4]', 'is_error' => true])
        ->and(memoryCall($this->memory, ['command' => 'insert', 'path' => '/memories/missing.txt', 'insert_line' => 0, 'insert_text' => 'x'])['content'])->toBe('Error: The path /memories/missing.txt does not exist');
});

test('delete takes a file or a directory with what is in it, never /memories itself however it is written', function (string $root) {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/old_file.txt', 'file_text' => 'x']);
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/archive/2025/notes.txt', 'file_text' => 'x']);

    expect(memoryCall($this->memory, ['command' => 'delete', 'path' => '/memories/old_file.txt'])['content'])->toBe('Successfully deleted /memories/old_file.txt')
        ->and(memoryCall($this->memory, ['command' => 'delete', 'path' => '/memories/archive'])['content'])->toBe('Successfully deleted /memories/archive')
        ->and(is_dir($this->root.DIRECTORY_SEPARATOR.'archive'))->toBeFalse()
        ->and(memoryCall($this->memory, ['command' => 'delete', 'path' => '/memories/old_file.txt'])['content'])->toBe('Error: The path /memories/old_file.txt does not exist')
        ->and(memoryCall($this->memory, ['command' => 'delete', 'path' => $root]))->toMatchArray(['content' => 'Error: Cannot delete the /memories directory itself', 'is_error' => true])
        ->and(is_dir($this->root))->toBeTrue();
})->with(['/memories', '/memories/', '/memories/.', '/memories/archive/..']);

test('rename moves a file or a directory, never over what is there, never /memories itself, never into itself', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/draft.txt', 'file_text' => 'x']);
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/final.txt', 'file_text' => 'y']);
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/projects/a.txt', 'file_text' => 'z']);

    expect(memoryCall($this->memory, ['command' => 'rename', 'old_path' => '/memories/draft.txt', 'new_path' => '/memories/final.txt'])['content'])->toBe('Error: The destination /memories/final.txt already exists')
        ->and(memoryCall($this->memory, ['command' => 'rename', 'old_path' => '/memories/draft.txt', 'new_path' => '/memories/archive/draft.txt'])['content'])->toBe('Successfully renamed /memories/draft.txt to /memories/archive/draft.txt')
        ->and(file_get_contents($this->root.DIRECTORY_SEPARATOR.'archive'.DIRECTORY_SEPARATOR.'draft.txt'))->toBe('x')
        ->and(memoryCall($this->memory, ['command' => 'rename', 'old_path' => '/memories/draft.txt', 'new_path' => '/memories/x.txt'])['content'])->toBe('Error: The path /memories/draft.txt does not exist')
        ->and(memoryCall($this->memory, ['command' => 'rename', 'old_path' => '/memories/', 'new_path' => '/memories/backup'])['content'])->toBe('Error: Cannot rename the /memories directory itself')
        ->and(memoryCall($this->memory, ['command' => 'rename', 'old_path' => '/memories/projects', 'new_path' => '/memories/projects/old'])['content'])->toBe('Error: Cannot move /memories/projects into itself');
});

test('a path that leaves /memories is refused before anything is touched', function (string $path, string $error) {
    file_put_contents($this->base.DIRECTORY_SEPARATOR.'secret.txt', 'secret');

    expect(memoryCall($this->memory, ['command' => 'view', 'path' => $path]))->toMatchArray(['content' => $error, 'is_error' => true])
        ->and(memoryCall($this->memory, ['command' => 'create', 'path' => $path, 'file_text' => 'x']))->toMatchArray(['content' => $error, 'is_error' => true])
        ->and(file_get_contents($this->base.DIRECTORY_SEPARATOR.'secret.txt'))->toBe('secret');
})->with([
    'a sibling' => ['/memoriesX/secret.txt', 'Error: Path must start with /memories, got: /memoriesX/secret.txt'],
    'no prefix' => ['/etc/passwd', 'Error: Path must start with /memories, got: /etc/passwd'],
    'a climb' => ['/memories/../secret.txt', 'Error: Path /memories/../secret.txt would escape /memories directory'],
    'a deeper climb' => ['/memories/a/../../secret.txt', 'Error: Path /memories/a/../../secret.txt would escape /memories directory'],
    'backslashes' => ['/memories/..\\secret.txt', 'Error: Path /memories/..\\secret.txt would escape /memories directory'],
    'a NUL byte' => ["/memories/notes.txt\0.png", 'Error: The path contains a NUL byte.'],
]);

test('a symlink that leads out of /memories, or a dangling one, is refused', function () {
    mkdir($outside = $this->base.DIRECTORY_SEPARATOR.'outside');
    file_put_contents($outside.DIRECTORY_SEPARATOR.'secret.txt', 'secret');

    // Windows lets only an administrator, or developer mode, make one
    set_error_handler(fn (): bool => true);

    try {
        $linked = symlink($outside, $this->root.DIRECTORY_SEPARATOR.'link') && symlink($this->base.DIRECTORY_SEPARATOR.'gone', $this->root.DIRECTORY_SEPARATOR.'dangling');
    } finally {
        restore_error_handler();
    }

    if (! $linked) {
        $this->markTestSkipped('This system can\'t create symlinks.');
    }

    $refused = ['content' => 'Error: Path would escape /memories directory via symlink', 'is_error' => true];

    expect(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/link/secret.txt']))->toMatchArray($refused)
        ->and(memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/link/new.txt', 'file_text' => 'x']))->toMatchArray($refused)
        ->and(memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/dangling', 'file_text' => 'x']))->toMatchArray($refused)
        ->and(file_exists($outside.DIRECTORY_SEPARATOR.'new.txt'))->toBeFalse()
        // nor listed: the link's target is outside
        ->and(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories'])['content'])->not->toContain('link');
});

test('a Windows junction that leads out of /memories is refused, and never listed', function () {
    if (PHP_OS_FAMILY !== 'Windows') {
        $this->markTestSkipped('Junctions are Windows\' own.');
    }

    mkdir($outside = $this->base.DIRECTORY_SEPARATOR.'outside');
    file_put_contents($outside.DIRECTORY_SEPARATOR.'secret.txt', 'secret');
    exec('cmd /c mklink /J "'.$this->root.DIRECTORY_SEPARATOR.'link" "'.$outside.'"', $output, $code);

    try {
        expect($code)->toBe(0)
            ->and(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/link/secret.txt']))->toMatchArray(['content' => 'Error: Path would escape /memories directory via symlink', 'is_error' => true])
            ->and(memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/link/new.txt', 'file_text' => 'x'])['is_error'])->toBeTrue()
            ->and(file_exists($outside.DIRECTORY_SEPARATOR.'new.txt'))->toBeFalse()
            ->and(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories'])['content'])->not->toContain('link');
    } finally {
        @rmdir($this->root.DIRECTORY_SEPARATOR.'link');
    }
});

test('a directory another process swaps for a link between two commands is refused, its path resolved before', function () {
    mkdir($outside = $this->base.DIRECTORY_SEPARATOR.'outside');
    file_put_contents($outside.DIRECTORY_SEPARATOR.'secret.txt', 'secret');
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/projects/notes.txt', 'file_text' => 'notes']);
    memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/projects/notes.txt']);

    try {
        if (! swapForLink($this->root.DIRECTORY_SEPARATOR.'projects', $outside)) {
            $this->markTestSkipped('This system can\'t link directories.');
        }

        foreach ([['command' => 'view'], ['command' => 'str_replace', 'old_str' => 'secret', 'new_str' => 'changed'], ['command' => 'delete']] as $input) {
            expect(memoryCall($this->memory, [...$input, 'path' => '/memories/projects/secret.txt']))->toMatchArray(['content' => 'Error: Path would escape /memories directory via symlink', 'is_error' => true]);
        }

        expect(file_get_contents($outside.DIRECTORY_SEPARATOR.'secret.txt'))->toBe('secret');
    } finally {
        removeLinks($this->root.DIRECTORY_SEPARATOR.'projects');
    }
});

test('an unknown command or a missing field answers with an error', function () {
    expect(memoryCall($this->memory, ['command' => 'undo', 'path' => '/memories']))->toMatchArray(['content' => 'Error: Unknown memory command: undo', 'is_error' => true])
        ->and(memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/notes.txt']))->toMatchArray(['content' => 'Error: The create command needs a `file_text` string.', 'is_error' => true]);
});

test('the runner runs the memory tool by its name, its refusals going back as errors and never as exceptions', function () {
    $seen = [];
    $fake = new ClientFake([
        // the memory tool page's view of /memories, then a create outside it
        CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'tool_use', 'content' => [
            ['type' => 'tool_use', 'id' => 'toolu_01C4D5E6F7G8H9I0J1K2L3M4', 'name' => 'memory', 'input' => ['command' => 'view', 'path' => '/memories']],
            ['type' => 'tool_use', 'id' => 'toolu_01D5E6F7G8H9I0J1K2L3M4N5', 'name' => 'memory', 'input' => ['command' => 'create', 'path' => '/etc/passwd', 'file_text' => 'x']],
        ]]),
        CreateResponse::fake(),
    ]);

    $fake->messages()->toolRunner(['model' => 'claude-haiku-4-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Help me respond to this customer service ticket.']]], [$this->memory])
        ->onToolCall(function (array $call, array $result, ?Throwable $error) use (&$seen): void {
            $seen[] = $error;
        })
        ->runUntilDone();

    $results = $fake->sent(Messages::class)[1]->args()[0]['messages'][0]['content'];

    expect($fake->sent(Messages::class)[0]->args()[0]['tools'])->toBe([['type' => 'memory_20250818', 'name' => 'memory']])
        ->and($results[0]['content'])->toStartWith('Here\'re the files and directories up to 2 levels deep in /memories')
        ->and($results[1])->toMatchArray(['tool_use_id' => 'toolu_01D5E6F7G8H9I0J1K2L3M4N5', 'content' => 'Error: Path must start with /memories, got: /etc/passwd', 'is_error' => true])
        ->and($seen)->toBe([null, null]);
});

test('deleting a link removes the link, never what it leads to, and a directory holding one leaves the outside alone', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/real/keep.txt', 'file_text' => 'keep']);
    mkdir($outside = $this->base.DIRECTORY_SEPARATOR.'outside');
    file_put_contents($outside.DIRECTORY_SEPARATOR.'secret.txt', 'secret');
    mkdir($this->root.DIRECTORY_SEPARATOR.'box');

    if (! memoryLink($this->root.DIRECTORY_SEPARATOR.'real', $this->root.DIRECTORY_SEPARATOR.'alias')
        || ! memoryLink($this->root, $this->root.DIRECTORY_SEPARATOR.'self')
        || ! memoryLink($outside, $this->root.DIRECTORY_SEPARATOR.'box'.DIRECTORY_SEPARATOR.'out')) {
        $this->markTestSkipped('This system can\'t link directories.');
    }

    expect(memoryCall($this->memory, ['command' => 'delete', 'path' => '/memories/alias'])['content'])->toBe('Successfully deleted /memories/alias')
        ->and(file_get_contents($this->root.DIRECTORY_SEPARATOR.'real'.DIRECTORY_SEPARATOR.'keep.txt'))->toBe('keep')
        ->and(memoryCall($this->memory, ['command' => 'delete', 'path' => '/memories/self'])['content'])->toBe('Successfully deleted /memories/self')
        ->and(is_file($this->root.DIRECTORY_SEPARATOR.'real'.DIRECTORY_SEPARATOR.'keep.txt'))->toBeTrue()
        ->and(memoryCall($this->memory, ['command' => 'delete', 'path' => '/memories/box'])['content'])->toBe('Successfully deleted /memories/box')
        ->and(file_get_contents($outside.DIRECTORY_SEPARATOR.'secret.txt'))->toBe('secret');
});

test('a view with links back up returns, a link to a directory listed but never followed', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => 'abcdef']);

    if (! memoryLink($this->root, $this->root.DIRECTORY_SEPARATOR.'self') || ! memoryLink($this->root, $this->root.DIRECTORY_SEPARATOR.'s2')) {
        $this->markTestSkipped('This system can\'t link directories.');
    }

    expect(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories'])['content'])->toBe(implode("\n", [
        'Here\'re the files and directories up to 2 levels deep in /memories, excluding hidden items and node_modules:',
        "6B\t/memories",
        "6B\t/memories/notes.txt",
        "0B\t/memories/s2/",
        "0B\t/memories/self/",
    ]));
});

test('a path a file above it can\'t hold is Claude\'s mistake, answered as one', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => 'x']);
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/draft.txt', 'file_text' => 'y']);

    expect(memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/notes.txt/todo.txt', 'file_text' => 'x']))
        ->toMatchArray(['content' => 'Error: The path /memories/notes.txt/todo.txt can\'t be created, since /memories/notes.txt is a file', 'is_error' => true])
        ->and(memoryCall($this->memory, ['command' => 'rename', 'old_path' => '/memories/draft.txt', 'new_path' => '/memories/notes.txt/a/draft.txt'])['content'])
        ->toBe('Error: The path /memories/notes.txt/a/draft.txt can\'t be created, since /memories/notes.txt is a file');
});

test('view shows a png or a jpeg as an image block, and text that isn\'t UTF-8 with replacement characters', function () {
    // composed: a PNG's signature
    file_put_contents($this->root.DIRECTORY_SEPARATOR.'logo.png', base64_decode('iVBORw0KGgo='));
    file_put_contents($this->root.DIRECTORY_SEPARATOR.'latin1.txt', "caf\xE9");

    expect(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/logo.png'])['content'])->toBe([['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'iVBORw0KGgo=']]])
        ->and(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/latin1.txt'])['content'])->toBe("Here's the content of /memories/latin1.txt with line numbers:\n     1\tcaf\u{FFFD}")
        ->and(json_encode(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories'])))->not->toBeFalse();
});

test('a missing new_str removes old_str, a size near a unit rounds up to it, and other inputs are checked', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/preferences.txt', 'file_text' => "Favorite color: blue\n"]);
    file_put_contents($this->root.DIRECTORY_SEPARATOR.'big.txt', str_repeat('x', 1048575));

    expect(memoryCall($this->memory, ['command' => 'str_replace', 'path' => '/memories/preferences.txt', 'old_str' => ' blue']))->not->toHaveKey('is_error')
        ->and(file_get_contents($this->root.DIRECTORY_SEPARATOR.'preferences.txt'))->toBe("Favorite color:\n")
        ->and(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories'])['content'])->toContain("1.0M\t/memories/big.txt")
        ->and(memoryCall($this->memory, ['command' => 'insert', 'path' => '/memories/preferences.txt', 'insert_line' => '1', 'insert_text' => 'x']))->toMatchArray(['content' => 'Error: The insert command needs an `insert_line` integer.', 'is_error' => true])
        ->and(memoryCall($this->memory, ['command' => 'rename', 'old_path' => '/memories/.', 'new_path' => '/memories/x'])['content'])->toBe('Error: Cannot rename the /memories directory itself');
});

test('a store lists each directory once a view, and a path whose first part looks like a drive creates as any other', function () {
    // an array for a store, counting what the commands ask of it
    $store = new class extends StoredMemoryTool
    {
        /** @var array<string, string> */
        public array $files = [];

        public int $listed = 0;

        protected function kind(string $path): ?string
        {
            return match (true) {
                $path === '', array_filter(array_keys($this->files), fn (string $file): bool => str_starts_with($file, "{$path}/")) !== [] => 'directory',
                isset($this->files[$path]) => 'file',
                default => null,
            };
        }

        protected function read(string $path): string
        {
            return $this->files[$path];
        }

        protected function write(string $path, string $contents): void
        {
            $this->files[$path] = $contents;
        }

        protected function createFile(string $path, string $contents): bool
        {
            $this->files[$path] = $contents;

            return true;
        }

        protected function remove(string $path): void {}

        protected function move(string $from, string $to): void {}

        protected function children(string $directory): array
        {
            $this->listed++;
            $children = [];

            foreach ($this->files as $file => $contents) {
                $rest = $directory === '' ? $file : (str_starts_with($file, "{$directory}/") ? substr($file, strlen($directory) + 1) : null);

                if ($rest !== null) {
                    $name = explode('/', $rest)[0];
                    $children[$name] = str_contains($rest, '/') ? ['kind' => 'directory', 'size' => 0, 'link' => false] : ['kind' => 'file', 'size' => strlen($contents), 'link' => false];
                }
            }

            return $children;
        }
    };

    foreach (['a/b/c/d.txt', 'a/e.txt', 'f/g.txt', 'h.txt'] as $file) {
        memoryCall($store, ['command' => 'create', 'path' => "/memories/{$file}", 'file_text' => 'x']);
    }

    $store->listed = 0;
    memoryCall($store, ['command' => 'view', 'path' => '/memories']);

    // the root, a, a/b, a/b/c and f: each once
    expect($store->listed)->toBe(5)
        ->and(memoryCall($store, ['command' => 'create', 'path' => '/memories/C:/notes.txt', 'file_text' => 'x'])['content'])->toBe('File created successfully at: /memories/C:/notes.txt');
});

test('a file named as an image that isn\'t one shows as text', function () {
    file_put_contents($this->root.DIRECTORY_SEPARATOR.'notes.png', 'Not an image.');

    expect(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/notes.png'])['content'])->toBe("Here's the content of /memories/notes.png with line numbers:\n     1\tNot an image.");
});

test('a file name that isn\'t UTF-8 is listed with a replacement character', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Windows keeps every file name in UTF-16.');
    }

    file_put_contents($this->root.DIRECTORY_SEPARATOR."caf\xE9.txt", 'x');

    expect(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories'])['content'])->toContain("1B\t/memories/caf\u{FFFD}.txt");
});

test('view stops at 16,000 characters, whole lines, and says where to read on', function () {
    // composed: 400 lines of 99 characters, "é" counting as one, 160 of which with their line breaks are 16,000 but one
    $line = str_repeat('é', 99);
    file_put_contents($this->root.DIRECTORY_SEPARATOR.'long.txt', implode("\n", array_fill(0, 400, $line)));
    file_put_contents($this->root.DIRECTORY_SEPARATOR.'fits.txt', implode("\n", array_fill(0, 160, $line)).'!');
    file_put_contents($this->root.DIRECTORY_SEPARATOR.'one.txt', str_repeat('x', 20000)."\nlast");
    // composed: a file in an old encoding, each byte of which Claude gets as U+FFFD
    file_put_contents($this->root.DIRECTORY_SEPARATOR.'old.txt', implode("\n", array_fill(0, 400, str_repeat("\xA0", 99))));

    $view = fn (string $file, ?array $range = null): string => memoryCall($this->memory, ['command' => 'view', 'path' => "/memories/{$file}", ...($range === null ? [] : ['view_range' => $range])])['content'];

    expect($view('long.txt'))->toEndWith("   160\t{$line}\n\n[Lines 1 to 160 of 400: a view stops at 16,000 characters. Read on with a view_range that starts at 161.]")
        ->and($view('long.txt', [161, -1]))->toStartWith("Here's the content of /memories/long.txt with line numbers:\n   161\t")
        ->toEndWith('[Lines 161 to 320 of 400: a view stops at 16,000 characters. Read on with a view_range that starts at 321.]')
        ->and($view('long.txt', [321, 400]))->toEndWith("   400\t{$line}")
        // 16,000 characters are within the limit, and a longer line is never cut
        ->and($view('fits.txt'))->toEndWith("   160\t{$line}!")
        ->and($view('one.txt'))->toContain("     1\t".str_repeat('x', 20000)."\n\n[Lines 1 to 1 of 2: ")
        ->and($view('one.txt', [2, -1]))->toEndWith("     2\tlast")
        ->and($view('old.txt'))->toContain('[Lines 1 to 160 of 400: ');
});

test('a blank base path is refused, where /memories at the root of the filesystem would take its place', function (string $blank) {
    expect(fn () => new FilesystemMemoryTool($blank))->toThrow(InvalidArgumentException::class, 'The memory tool needs a base path');
})->with(['', ' ']);

test('str_replace puts new_str in as it is, and leaves the rest of the file alone', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/price.txt', 'file_text' => "Price: unknown\r\nCity: Paris\r\n"]);
    memoryCall($this->memory, ['command' => 'str_replace', 'path' => '/memories/price.txt', 'old_str' => 'unknown', 'new_str' => '$0 or \1']);

    expect(file_get_contents($this->root.DIRECTORY_SEPARATOR.'price.txt'))->toBe("Price: \$0 or \\1\r\nCity: Paris\r\n");
});

test('a negative insert_line is refused, and a view_range from 0 starts at the first line', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/todo.txt', 'file_text' => "- Write the tests\n- Ship the release\n"]);

    expect(memoryCall($this->memory, ['command' => 'insert', 'path' => '/memories/todo.txt', 'insert_line' => -1, 'insert_text' => 'x']))
        ->toMatchArray(['content' => 'Error: Invalid `insert_line` parameter: -1. It should be within the range of lines of the file: [0, 2]', 'is_error' => true])
        ->and(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/todo.txt', 'view_range' => [0, 1]])['content'])
        ->toBe("Here's the content of /memories/todo.txt with line numbers:\n     1\t- Write the tests");
});

test('an edit is another file renamed over the old one, and one that fails leaves none behind nor names the real path', function () {
    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => 'draft']);
    $before = fileinode($this->root.DIRECTORY_SEPARATOR.'notes.txt');
    memoryCall($this->memory, ['command' => 'str_replace', 'path' => '/memories/notes.txt', 'old_str' => 'draft', 'new_str' => 'final']);
    clearstatcache();

    expect(fileinode($this->root.DIRECTORY_SEPARATOR.'notes.txt'))->not->toBe($before);

    // the file becomes a directory once it's read, so nothing can be renamed over it
    $swapped = new class($this->base) extends FilesystemMemoryTool
    {
        public string $file = '';

        protected function read(string $path): string
        {
            $contents = parent::read($path);
            unlink($this->file);
            mkdir($this->file);

            return $contents;
        }
    };
    $swapped->file = $this->root.DIRECTORY_SEPARATOR.'notes.txt';
    // PHPUnit reports a failed rename()'s warning though it's silenced
    set_error_handler(fn (): bool => true);

    try {
        $failure = null;
        memoryCall($swapped, ['command' => 'str_replace', 'path' => '/memories/notes.txt', 'old_str' => 'final', 'new_str' => 'x']);
    } catch (RuntimeException $failure) {
        // checked below
    } finally {
        restore_error_handler();
    }

    expect($failure?->getMessage())->toBe("The memory tool couldn't write /memories/notes.txt.")
        ->and(array_values(array_diff((array) scandir($this->root), ['.', '..'])))->toBe(['notes.txt']);
});

test('a link to a directory whose name only starts as the store\'s does is refused', function () {
    mkdir($backup = $this->base.DIRECTORY_SEPARATOR.'memories_backup');
    file_put_contents($backup.DIRECTORY_SEPARATOR.'secret.txt', 'secret');

    if (! memoryLink($backup, $this->root.DIRECTORY_SEPARATOR.'backup')) {
        $this->markTestSkipped('This system can\'t link directories.');
    }

    try {
        expect(memoryCall($this->memory, ['command' => 'view', 'path' => '/memories/backup/secret.txt']))
            ->toMatchArray(['content' => 'Error: Path would escape /memories directory via symlink', 'is_error' => true]);
    } finally {
        removeLinks($this->root.DIRECTORY_SEPARATOR.'backup');
    }
});

test('on Windows, a path with a colon, which would name a hidden stream of a file, is refused', function () {
    if (PHP_OS_FAMILY !== 'Windows') {
        $this->markTestSkipped('Hidden streams are Windows\' own.');
    }

    memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => 'x']);

    expect(memoryCall($this->memory, ['command' => 'create', 'path' => '/memories/notes.txt:s', 'file_text' => 'hidden']))
        ->toMatchArray(['content' => "Error: The path /memories/notes.txt:s can't contain `:` on this system.", 'is_error' => true]);
});
