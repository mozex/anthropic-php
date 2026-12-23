<?php

declare(strict_types=1);

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\ToolsetException;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\ClientFake;
use Anthropic\Tools\Toolsets\BrowserState;
use Anthropic\Tools\Toolsets\BrowserToolset;
use Anthropic\Tools\Toolsets\ComputerToolset;
use Anthropic\Tools\Toolsets\FilePolicy;
use Anthropic\Tools\Toolsets\LocalFilePolicy;
use Anthropic\Tools\Toolsets\Navigation;
use Anthropic\Tools\Toolsets\Screenshot;
use Anthropic\Tools\Toolsets\Tab;
use Anthropic\Tools\Toolsets\ToolsetCall;

// The computer and browser pages' calls and results; the drivers are composed, the screenshot a PNG's signature.

class DocsComputer extends ComputerToolset
{
    /** @var list<string> */
    public array $ran = [];

    public ?ToolError $failScreenshot = null;

    protected function screenshot(ToolsetCall $call, array $input): Screenshot
    {
        $this->ran[] = 'screenshot';

        return $this->failScreenshot === null ? new Screenshot('iVBORw0KGgo=') : throw $this->failScreenshot;
    }

    protected function leftClick(ToolsetCall $call, array $input): ?string
    {
        $this->ran[] = 'left_click';

        return null;
    }

    protected function type(ToolsetCall $call, array $input): ?string
    {
        $this->ran[] = 'type';

        return null;
    }
}

class DocsBrowser extends BrowserToolset
{
    /** @var list<array<string, mixed>> */
    public array $changes = [];

    public bool $broken = false;

    /** @var list<Tab> */
    public array $tabs = [];

    protected function browserState(ToolsetCall $call): BrowserState
    {
        if ($this->broken) {
            throw new RuntimeException('the browser went away');
        }

        [$changes, $this->changes] = [$this->changes, []];

        return new BrowserState($this->tabs === [] ? [new Tab('tab-1', 'https://example.com/docs', 'Documentation', true)] : $this->tabs, $changes);
    }

    protected function navigate(ToolsetCall $call, array $input): Navigation
    {
        return new Navigation($input['url']);
    }

    protected function readPage(ToolsetCall $call, array $input): string
    {
        return "link \"Documentation\" [ref_1]\nlink \"Getting started\" [ref_2]\ntextbox \"Search docs\" [ref_3]\nbutton \"Search\" [ref_4]\nlink \"Pricing\" [ref_5]";
    }

    protected function scrollTo(ToolsetCall $call, array $input): ?string
    {
        return null;
    }

    protected function newTab(ToolsetCall $call, array $input): Tab
    {
        $this->tabs = [new Tab('tab-1', 'https://example.com/docs', 'Documentation'), $tab = new Tab('tab-2', 'https://example.com/pricing', 'Pricing', true)];

        return $tab;
    }

    protected function javascriptExec(ToolsetCall $call, array $input): string
    {
        return 'Documentation';
    }

    protected function fileUpload(ToolsetCall $call, array $input): ?string
    {
        return 'Uploaded '.count($input['paths'] ?? []).' file.';
    }
}

/**
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>
 */
function toolsetCall(string $toolset, string $name, array $input = [], string $id = 'toolu_01WkoTUvSHDzTBu2xnGk8Ep8'): array
{
    return ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'toolset_name' => $toolset, 'input' => $input];
}

function allowsUpload(LocalFilePolicy $policy, string $path): bool
{
    try {
        return $policy->uploadPaths([$path]) !== [];
    } catch (ToolError) {
        return false;
    }
}

test('a computer toolset is one nameless entry, the members its driver doesn\'t serve sent as off, and type needs confirm', function () {
    $computer = new DocsComputer(confirm: fn (): bool => true);
    $configs = $computer->toArray()['configs'];

    expect($computer->toArray()['type'])->toBe('computer_toolset_20260801')
        ->and($computer->toArray())->not->toHaveKey('name')
        ->and($configs)->not->toHaveKeys(['screenshot', 'left_click', 'type'])
        ->and($configs['zoom'])->toBe(['enabled' => false])
        ->and($configs)->toHaveCount(14)
        ->and(fn () => new DocsComputer)->toThrow(ToolsetException::class, '["type"] requires a confirm callable: pass confirm: <callable>, or disable it in configs')
        ->and((new DocsComputer(['type' => ['enabled' => false]]))->toArray()['configs']['type'])->toBe(['enabled' => false])
        ->and(fn () => new DocsComputer(['zoom' => ['enabled' => true]], fn (): bool => true))->toThrow(ToolsetException::class, "configs enable 'zoom', which this toolset doesn't implement.")
        ->and(fn () => new DocsComputer(['teleport' => ['enabled' => true]], fn (): bool => true))->toThrow(ToolsetException::class, "configs names 'teleport'");
});

test('a member\'s answer is its line or its image, toolset_name echoed, and every refusal Claude\'s to read', function () {
    $asked = [];
    $computer = new DocsComputer(confirm: function (ToolsetCall $call) use (&$asked): bool {
        $asked[] = $call->member;

        return $call->member !== 'type';
    });

    expect($computer->result(toolsetCall('computer', 'left_click', ['coordinate' => [512, 742]])))->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01WkoTUvSHDzTBu2xnGk8Ep8', 'toolset_name' => 'computer', 'content' => [['type' => 'text', 'text' => 'Clicked.']]])
        ->and($computer->result(toolsetCall('computer', 'screenshot', [], 'toolu_017nJn3RgSCkTMwuZDb4uUov'))['content'])->toBe([['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'iVBORw0KGgo=']]])
        ->and($computer->result(toolsetCall('computer', 'type', ['text' => 'cat pictures'])))->toMatchArray(['content' => [['type' => 'text', 'text' => "The user did not grant permission to run 'type'. Do not retry it unless the user asks you to."]], 'is_error' => true])
        ->and($computer->result(toolsetCall('computer', 'zoom', ['region' => [0, 0, 10, 10]]))['content'][0]['text'])->toBe("The computer toolset member 'zoom' is not available in this environment.")
        ->and($computer->result(toolsetCall('computer', "teleport'\ninjected"))['content'][0]['text'])->toBe("Error: unknown computer toolset member 'teleport injected'")
        ->and($asked)->toBe(['left_click', 'screenshot', 'type'])
        ->and($computer->ran)->toBe(['left_click', 'screenshot']);

    $failing = new DocsComputer(confirm: fn (): bool => throw new RuntimeException('the prompt crashed'));

    expect($failing->result(toolsetCall('computer', 'left_click'))['content'][0]['text'])->toBe("Permission to run 'left_click' could not be obtained (the confirmation prompt failed). Do not retry it unless the user asks you to.");
});

test('the runner stops a toolset\'s calls at its first failure in the turn, the others\' and other toolsets\' running on', function () {
    $computer = new DocsComputer(confirm: fn (): bool => true);
    $computer->failScreenshot = new ToolError('Error: Failed to capture screenshot. Display may be locked or unavailable.');
    $fake = new ClientFake([
        // composed: the computer page's screenshot, then a click and a browser call in the same turn
        CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [
            toolsetCall('computer', 'screenshot', [], 'toolu_017nJn3RgSCkTMwuZDb4uUov'),
            toolsetCall('computer', 'left_click', ['coordinate' => [512, 742]]),
            toolsetCall('browser', 'read_page', ['filter' => 'interactive'], 'toolu_01UvHU5cDyTZ2vXKf5wCkPqR'),
        ]]),
        CreateResponse::fake(),
    ]);

    $fake->messages()->toolRunner(runnerParameters(), [$computer, new DocsBrowser], thread: false)->runUntilDone();
    $results = $fake->sent(Messages::class)[1]->args()[0]['messages'][2]['content'];

    expect(array_column($results, 'content'))->toBe([
        [['type' => 'text', 'text' => 'Error: Failed to capture screenshot. Display may be locked or unavailable.']],
        'Not executed: an earlier computer action in this turn failed.',
        $results[2]['content'],
    ])
        ->and($results[1])->toMatchArray(['is_error' => true, 'toolset_name' => 'computer'])
        ->and($results[2]['content'][0]['text'])->toStartWith('link "Documentation" [ref_1]')
        ->and($computer->ran)->toBe(['screenshot']);
});

test('a browser answer ends with its browser_state block, as the docs show it', function () {
    $browser = new DocsBrowser;

    expect($browser->result(toolsetCall('browser', 'navigate', ['url' => 'https://example.com/docs'], 'toolu_01NRLabsLyVHZPKxbKvkfSMn')))->toBe([
        'type' => 'tool_result',
        'tool_use_id' => 'toolu_01NRLabsLyVHZPKxbKvkfSMn',
        'toolset_name' => 'browser',
        'content' => [
            ['type' => 'text', 'text' => 'Navigated to https://example.com/docs'],
            ['type' => 'browser_state', 'tabs' => [['tab_id' => 'tab-1', 'title' => 'Documentation', 'url' => 'https://example.com/docs', 'active' => true]]],
        ],
    ])
        // a model value holding a template's key stays as it is
        ->and($browser->result(toolsetCall('browser', 'scroll_to', ['target' => ['type' => 'ref', 'ref' => '{ref}']]))['content'][0]['text'])->toBe('Scrolled to {ref}.')
        ->and($browser->result(toolsetCall('browser', 'new_tab', ['url' => 'https://example.com/pricing']))['content'])->toBe([[
            'type' => 'browser_state',
            'tabs' => [['tab_id' => 'tab-1', 'title' => 'Documentation', 'url' => 'https://example.com/docs'], ['tab_id' => 'tab-2', 'title' => 'Pricing', 'url' => 'https://example.com/pricing', 'active' => true]],
            'state_changes' => [['type' => 'tab_opened', 'tab_id' => 'tab-2']],
        ]]);
});

test('an error answer carries no browser_state, its changes held for the next answer, and the SDKs\' own changes read as lines', function () {
    $browser = new DocsBrowser(urlPolicy: fn (ToolsetCall $call, string $url) => str_starts_with($url, 'https://') ? null : throw new ToolError('Error: Navigation refused. Only http and https URLs are allowed.'));
    $browser->changes = [['type' => 'download_started', 'download_id' => 'dl-1', 'url' => 'https://example.com/report.pdf'], ['type' => 'navigation_refused']];

    $refused = $browser->result(toolsetCall('browser', 'navigate', ['url' => 'file:///etc/passwd']));
    $next = $browser->result(toolsetCall('browser', 'read_page'));

    expect($refused)->toMatchArray(['is_error' => true, 'content' => [['type' => 'text', 'text' => 'Error: Navigation refused. Only http and https URLs are allowed.'], ['type' => 'text', 'text' => 'A navigation was refused.']]])
        ->and(end($next['content']))->toBe(['type' => 'browser_state', 'tabs' => [['tab_id' => 'tab-1', 'title' => 'Documentation', 'url' => 'https://example.com/docs', 'active' => true]], 'state_changes' => [['type' => 'download_started', 'download_id' => 'dl-1', 'url' => 'https://example.com/report.pdf']]])
        ->and($browser->result(toolsetCall('browser', 'navigate', ['url' => 'BACK']))['content'][0]['text'])->toBe('Navigated to back');
});

test('a URL policy that fails refuses without its message, one that returns a value or a browserState() that throws stops the run', function () {
    $throwing = new DocsBrowser(urlPolicy: fn (ToolsetCall $call, string $url) => throw new RuntimeException("can't reach {$url}"));
    $predicate = new DocsBrowser(urlPolicy: fn (ToolsetCall $call, string $url): bool => false);
    $broken = new DocsBrowser;
    $broken->broken = true;

    expect($throwing->result(toolsetCall('browser', 'navigate', ['url' => 'https://example.com/secret-token']))['content'][0]['text'])->toBe('refused by the URL policy')
        ->and(fn () => $predicate->result(toolsetCall('browser', 'navigate', ['url' => 'https://example.com'])))->toThrow(ToolsetException::class, 'The URL policy must return nothing')
        ->and(fn () => (new ClientFake([CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [toolsetCall('browser', 'read_page')]])]))->messages()->toolRunner(runnerParameters(), [$broken], thread: false)->runUntilDone())
        ->toThrow(ToolsetException::class, 'browserState() failed');
});

test('file_upload refuses every upload without a file policy, and the local policy sends only resolved paths under its roots', function () {
    $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'uploads-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($file = $root.DIRECTORY_SEPARATOR.'report.pdf', 'x');
    $on = ['file_upload' => ['enabled' => true]];

    try {
        $unpoliced = new DocsBrowser($on, fn (): bool => true);
        $policed = new DocsBrowser($on, fn (): bool => true, filePolicy: new LocalFilePolicy([$root]));

        expect($unpoliced->result(toolsetCall('browser', 'file_upload', ['paths' => [$file]]))['content'][0]['text'])->toBe('file_upload has no configured upload roots')
            ->and($policed->result(toolsetCall('browser', 'file_upload', ['paths' => [$file]]))['content'][1]['text'])->toBe('Uploaded 1 file.')
            ->and($policed->result(toolsetCall('browser', 'file_upload', ['paths' => [__FILE__]]))['content'][0]['text'])->toBe('file_upload path is outside the configured upload roots')
            ->and($policed->result(toolsetCall('browser', 'file_upload', ['paths' => [$root.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'x']]))['content'][0]['text'])->toBe("file_upload path must not contain a '..' component")
            ->and($policed->result(toolsetCall('browser', 'file_upload', ['paths' => 'report.pdf']))['content'][0]['text'])->toBe("invalid input for browser member 'file_upload': paths: expected a list of strings")
            ->and(fn () => new DocsBrowser($on))->toThrow(ToolsetException::class, '["file_upload"] requires a confirm callable');
    } finally {
        unlink($file);
        rmdir($root);
    }
});

test('a streamed reply starts a toolset\'s call early only while none of its earlier calls is held or failed', function (bool $hold, array $early) {
    $computer = new DocsComputer(confirm: fn (): bool => true);
    $fake = new ClientFake([
        CreateStreamedResponse::fake(CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [
            toolsetCall('computer', 'left_click', ['coordinate' => [512, 742]]),
            toolsetCall('computer', 'screenshot', [], 'toolu_017nJn3RgSCkTMwuZDb4uUov'),
        ]])),
        CreateStreamedResponse::fake(CreateResponse::fake()),
    ]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$computer], thread: false, stream: true, runToolsEagerly: true);
    $ranWhileStreaming = null;

    foreach ($runner as $stream) {
        $stream->onContentBlock(fn ($block) => $hold && $block->name === 'left_click' ? $runner->deferToolCall($block) : null);

        foreach ($stream as $event) {
            //
        }

        $ranWhileStreaming ??= $computer->ran;
    }

    // held, the click keeps the screenshot after it from starting early; either way both run once, in order
    expect($ranWhileStreaming)->toBe($early)
        ->and($computer->ran)->toBe(['left_click', 'screenshot']);
})->with(['none held' => [false, ['left_click', 'screenshot']], 'the first held' => [true, []]]);

test('a toolset\'s later calls wait after one that failed, though the hook that heard of it threw', function () {
    $computer = new class(confirm: fn (): bool => true) extends ComputerToolset
    {
        /** @var list<string> */
        public array $ran = [];

        protected function leftClick(ToolsetCall $call, array $input): ?string
        {
            $this->ran[] = 'left_click';

            return (fn (int $x): string => "{$x}")(...$input['coordinate_names'] ?? ['left']);
        }

        protected function type(ToolsetCall $call, array $input): ?string
        {
            $this->ran[] = 'type';

            return null;
        }
    };
    $fake = new ClientFake([
        CreateStreamedResponse::fake(CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [
            toolsetCall('computer', 'left_click', ['coordinate' => [512, 742]]),
            toolsetCall('computer', 'type', ['text' => 'hello'], 'toolu_017nJn3RgSCkTMwuZDb4uUov'),
            Blocks::text('Done.'),
        ]])),
        CreateStreamedResponse::fake(CreateResponse::fake()),
    ]);
    $throws = true;
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$computer], thread: false, stream: true, runToolsEagerly: true)
        ->onToolCall(function () use (&$throws): void {
            if ($throws) {
                $throws = false;

                throw new RuntimeException('the audit log is down');
            }
        });

    foreach ($runner as $stream) {
        try {
            iterator_to_array($stream);
        } catch (RuntimeException) {
            iterator_to_array($stream);
        }
    }

    $answers = end(runnerSent($fake)[1]['messages'])['content'];

    expect($computer->ran)->toBe(['left_click'])
        // an engine error's text, without where PHP says it was called
        ->and($answers[0]['content'][0]['text'])->toContain('must be of type int, string given')->not->toContain('.php')
        ->and($answers[1]['content'])->toBe('Not executed: an earlier computer action in this turn failed.');
});

test('a toolset driven wrong ends the run though the caller caught it, its call never made twice', function (bool $eager) {
    // composed: the browser page's browser_state, which a driver couldn't give after the call ran
    $browser = new class extends DocsBrowser
    {
        public int $visits = 0;

        protected function navigate(ToolsetCall $call, array $input): Navigation
        {
            $this->visits++;
            $this->broken = true;

            return parent::navigate($call, $input);
        }
    };
    $fake = new ClientFake([
        CreateStreamedResponse::fake(CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [toolsetCall('browser', 'navigate', ['url' => 'https://example.com']), Blocks::text('Done.')]])),
        CreateStreamedResponse::fake(CreateResponse::fake()),
    ]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$browser], stream: true, runToolsEagerly: $eager);

    expect(function () use ($runner, $eager): void {
        foreach ($runner as $stream) {
            try {
                $eager ? iterator_to_array($stream) : $runner->generateToolResponse();
            } catch (ToolsetException) {
                iterator_to_array($stream);
            }
        }
    })->toThrow(ToolsetException::class, 'browserState() failed')
        ->and($browser->visits)->toBe(1)
        ->and(runnerSent($fake))->toHaveCount(1);
})->with(['eager' => true, 'after the reply' => false]);

test('a member gets plain arrays, an empty object nested in its input too', function () {
    $computer = new class(confirm: fn (): bool => true) extends ComputerToolset
    {
        public mixed $got = null;

        protected function leftClick(ToolsetCall $call, array $input): ?string
        {
            $this->got = $input;

            return null;
        }
    };
    $computer->result(toolsetCall('computer', 'left_click', ['coordinate' => [512, 742], 'options' => new ArrayObject]));

    expect($computer->got)->toBe(['coordinate' => [512, 742], 'options' => []]);
});

test('confirm and the URL policy see the tab the call names, and a ToolsetException from confirm stops the run', function () {
    $seen = [];
    $browser = new DocsBrowser(
        ['javascript_exec' => ['enabled' => true]],
        function (ToolsetCall $call) use (&$seen): bool {
            $seen[] = [$call->member, $call->tabId, $call->tabUrl];

            return false;
        },
        urlPolicy: function (ToolsetCall $call, string $url) use (&$seen): void {
            $seen[] = ['policy', $call->tabId, $call->tabUrl];
        },
    );
    $browser->tabs = [new Tab('tab-1', 'https://app.example.com/', 'App', true), new Tab('tab-2', 'https://evil.example.net/', 'Other')];
    // the first report, which the next calls' tabs come from
    $browser->result(toolsetCall('browser', 'read_page'));
    $seen = [];

    $browser->result(toolsetCall('browser', 'javascript_exec', ['text' => 'document.title', 'tab_id' => 'tab-2']));
    $browser->result(toolsetCall('browser', 'navigate', ['url' => 'https://example.com', 'tab_id' => 'tab-2']));
    $browser->result(toolsetCall('browser', 'read_page'));

    expect($seen)->toBe([
        ['javascript_exec', 'tab-2', 'https://evil.example.net/'],
        ['policy', 'tab-2', 'https://evil.example.net/'],
        ['navigate', 'tab-2', 'https://evil.example.net/'],
        ['read_page', 'tab-1', 'https://app.example.com/'],
    ]);

    $stopping = new DocsComputer(confirm: fn (): bool => throw new ToolsetException('the approvals service is misconfigured'));

    expect(fn () => $stopping->result(toolsetCall('computer', 'left_click')))->toThrow(ToolsetException::class, 'misconfigured');
});

test('a tab member answers one browser_state block, its lines and other tabs\' openings held for the next answer', function () {
    $browser = new DocsBrowser;
    $browser->changes = [['type' => 'tab_opened', 'tab_id' => 'tab-1'], ['type' => 'dialog_dismissed', 'kind' => 'alert', 'message' => 'say "hi"']];

    $tab = $browser->result(toolsetCall('browser', 'new_tab'));
    $next = $browser->result(toolsetCall('browser', 'read_page'));

    expect($tab['content'])->toHaveCount(1)
        ->and($tab['content'][0]['state_changes'])->toBe([['type' => 'tab_opened', 'tab_id' => 'tab-2']])
        ->and($next['content'][1])->toBe(['type' => 'text', 'text' => 'An alert dialog "say \"hi\"" was dismissed.'])
        ->and(end($next['content'])['state_changes'])->toBe([['type' => 'tab_opened', 'tab_id' => 'tab-1']]);
});

test('a download\'s path reaches Claude only on a finished one the file policy shows, and a failing policy hides it', function () {
    $downloads = sys_get_temp_dir().DIRECTORY_SEPARATOR.'downloads-'.bin2hex(random_bytes(4));
    mkdir($downloads);
    file_put_contents($file = $downloads.DIRECTORY_SEPARATOR.'report.pdf', 'x');
    $failing = new class implements FilePolicy
    {
        public function uploadPaths(array $paths): array
        {
            return $paths;
        }

        public function allowsDocument(string $documentId): bool
        {
            return false;
        }

        public function showsDownload(string $path): bool
        {
            throw new RuntimeException("stat failed for {$path}");
        }
    };

    try {
        $shown = new DocsBrowser(filePolicy: new LocalFilePolicy([], $downloads, exposeDownloadPaths: true));
        $hidden = new DocsBrowser(filePolicy: $failing);

        foreach ([$shown, $hidden] as $browser) {
            $browser->changes = [
                ['type' => 'download_completed', 'download_id' => 'dl-1', 'url' => 'https://example.com/report.pdf', 'path' => $file],
                ['type' => 'download_failed', 'download_id' => 'dl-2', 'url' => "https://example.com/\nx", 'path' => '/tmp/f.crdownload', 'error' => "net\nerror"],
            ];
        }

        expect(end($shown->result(toolsetCall('browser', 'read_page'))['content'])['state_changes'])->toBe([
            ['type' => 'download_completed', 'download_id' => 'dl-1', 'url' => 'https://example.com/report.pdf', 'path' => $file],
            ['type' => 'download_failed', 'download_id' => 'dl-2', 'url' => 'https://example.com/ x', 'error' => 'net error'],
        ])
            ->and(end($hidden->result(toolsetCall('browser', 'read_page'))['content'])['state_changes'][0])->not->toHaveKey('path');
    } finally {
        unlink($file);
        rmdir($downloads);
    }
});

test('the local file policy refuses a link out of a root, a UNC path, and a download directory among the uploads', function () {
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'policy-'.bin2hex(random_bytes(4));
    mkdir($uploads = $base.DIRECTORY_SEPARATOR.'uploads', 0700, true);
    mkdir($outside = $base.DIRECTORY_SEPARATOR.'outside');
    file_put_contents($outside.DIRECTORY_SEPARATOR.'secret.txt', 'secret');
    $policy = new LocalFilePolicy([$uploads]);

    try {
        expect(fn () => $policy->uploadPaths(['\\\\attacker\\share\\x']))->toThrow(ToolError::class, 'outside the configured upload roots')
            ->and(fn () => new LocalFilePolicy([$uploads], $uploads.DIRECTORY_SEPARATOR.'downloads'))->toThrow(ToolsetException::class, 'download directory');

        if (! memoryLink($outside, $uploads.DIRECTORY_SEPARATOR.'link')) {
            $this->markTestSkipped('This system can\'t link directories.');
        }

        expect(fn () => $policy->uploadPaths([$uploads.DIRECTORY_SEPARATOR.'link'.DIRECTORY_SEPARATOR.'secret.txt']))->toThrow(ToolError::class, 'outside the configured upload roots');
    } finally {
        set_error_handler(fn (): bool => true);
        @rmdir($uploads.DIRECTORY_SEPARATOR.'link') || @unlink($uploads.DIRECTORY_SEPARATOR.'link');
        restore_error_handler();
        unlink($outside.DIRECTORY_SEPARATOR.'secret.txt');
        rmdir($outside);
        rmdir($uploads);
        rmdir($base);
    }
});

test('the local file policy judges a directory another process swaps for a link where it leads now', function (Closure $allowed) {
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'policy-'.bin2hex(random_bytes(4));
    [$uploads, $downloads, $outside] = array_map(fn (string $name): string => $base.DIRECTORY_SEPARATOR.$name, ['uploads', 'downloads', 'outside']);
    $directories = [$uploads.DIRECTORY_SEPARATOR.'reports', $downloads.DIRECTORY_SEPARATOR.'reports'];

    foreach ([...$directories, $outside] as $directory) {
        mkdir($directory, 0700, true);
        file_put_contents($directory.DIRECTORY_SEPARATOR.'q3.pdf', 'q3');
    }

    $policy = new LocalFilePolicy([$uploads], $downloads, exposeDownloadPaths: true);

    try {
        expect($allowed($policy, $uploads, $downloads))->toBeTrue();

        foreach ($directories as $directory) {
            if (! swapForLink($directory, $outside)) {
                $this->markTestSkipped('This system can\'t link directories.');
            }
        }

        expect($allowed($policy, $uploads, $downloads))->toBeFalse();
    } finally {
        set_error_handler(fn (): bool => true);

        foreach ($directories as $directory) {
            // the link first, never what it leads to
            $moved = is_dir($directory.'-moved');
            ! $moved || rmdir($directory) || unlink($directory);
            $kept = $moved ? $directory.'-moved' : $directory;
            unlink($kept.DIRECTORY_SEPARATOR.'q3.pdf');
            rmdir($kept);
            rmdir(dirname($directory));
        }

        restore_error_handler();
        unlink($outside.DIRECTORY_SEPARATOR.'q3.pdf');
        rmdir($outside);
        rmdir($base);
    }
})->with([
    'an upload' => fn (LocalFilePolicy $policy, string $uploads): bool => allowsUpload($policy, implode(DIRECTORY_SEPARATOR, [$uploads, 'reports', 'q3.pdf'])),
    'a download\'s path' => fn (LocalFilePolicy $policy, string $uploads, string $downloads): bool => $policy->showsDownload(implode(DIRECTORY_SEPARATOR, [$downloads, 'reports', 'q3.pdf'])),
]);

test('a file policy whose upload root is reached through a link that moves takes the files where it leads now', function () {
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'policy-'.bin2hex(random_bytes(4));
    [$first, $second, $current] = array_map(fn (string $name): string => $base.DIRECTORY_SEPARATOR.$name, ['v1', 'v2', 'current']);

    foreach ([$first, $second] as $release) {
        mkdir($release.DIRECTORY_SEPARATOR.'uploads', 0700, true);
        file_put_contents(implode(DIRECTORY_SEPARATOR, [$release, 'uploads', 'q3.pdf']), 'q3');
    }

    $root = $current.DIRECTORY_SEPARATOR.'uploads';
    $sent = fn (): array => (new LocalFilePolicy([$root]))->uploadPaths([$root.DIRECTORY_SEPARATOR.'q3.pdf']);

    try {
        if (! memoryLink($first, $current)) {
            $this->markTestSkipped('This system can\'t link directories.');
        }

        expect($sent())->toBe([realpath(implode(DIRECTORY_SEPARATOR, [$first, 'uploads', 'q3.pdf']))])
            ->and(swapForLink($current, $second))->toBeTrue()
            ->and($sent())->toBe([realpath(implode(DIRECTORY_SEPARATOR, [$second, 'uploads', 'q3.pdf']))]);
    } finally {
        removeLinks($current, $current.'-moved');

        foreach ([$first, $second] as $release) {
            unlink(implode(DIRECTORY_SEPARATOR, [$release, 'uploads', 'q3.pdf']));
            rmdir($release.DIRECTORY_SEPARATOR.'uploads');
            rmdir($release);
        }

        rmdir($base);
    }
});

test('a tab_id that isn\'t a string is refused, where confirm would be shown the active tab and the driver given the other', function (mixed $tabId) {
    $asked = 0;
    $browser = new DocsBrowser(['javascript_exec' => ['enabled' => true]], function () use (&$asked): bool {
        $asked++;

        return true;
    });
    $browser->tabs = [new Tab('tab-1', 'https://app.example.com/', 'App', true), new Tab('tab-2', 'https://evil.example.net/', 'Other')];
    $browser->result(toolsetCall('browser', 'read_page'));
    $asked = 0;

    $result = $browser->result(toolsetCall('browser', 'javascript_exec', ['text' => 'document.cookie', 'tab_id' => $tabId]));

    expect($result['is_error'])->toBeTrue()
        ->and($result['content'][0]['text'])->toBe("invalid input for browser member 'javascript_exec': tab_id: expected a string")
        ->and($asked)->toBe(0);
})->with(['a list' => [['tab-2']], 'an object' => [['id' => 'tab-2']]]);

test('an execute() override serves every member and still runs confirm first; a member configs turns off is not permitted', function () {
    $asked = [];
    $all = new class(confirm: function (ToolsetCall $call) use (&$asked): bool {
        $asked[] = $call->member;

        return true;
    }) extends ComputerToolset
    {
        protected function execute(ToolsetCall $call): mixed
        {
            return in_array($call->member, ['screenshot', 'zoom'], true) ? new Screenshot('iVBORw0KGgo=') : null;
        }
    };
    $off = new DocsComputer(['left_click' => ['enabled' => false]], fn (): bool => true, ['cache_control' => ['type' => 'ephemeral']]);

    expect($all->toArray())->toBe(['type' => 'computer_toolset_20260801'])
        ->and($all->result(toolsetCall('computer', 'mouse_move', ['coordinate' => [1, 2]]))['content'])->toBe([['type' => 'text', 'text' => 'Moved the mouse.']])
        ->and($all->result(toolsetCall('computer', 'zoom', ['region' => [0, 0, 1, 1]]))['content'][0]['type'])->toBe('image')
        ->and($asked)->toBe(['mouse_move', 'zoom'])
        ->and($off->result(toolsetCall('computer', 'left_click'))['content'][0]['text'])->toBe("The 'left_click' action is not permitted by this application's permissions and cannot be used in this session.")
        ->and($off->toArray()['cache_control'])->toBe(['type' => 'ephemeral']);
});

test('a handler of your own gets plain arrays each time the runner asks it, after a failed call too', function () {
    $handler = new class implements ToolContract
    {
        /** @var list<mixed> */
        public array $seen = [];

        public function toArray(): array
        {
            return ['type' => 'computer_toolset_20260801'];
        }

        public function handles(CreateResponseContent|array $toolUse): bool
        {
            $this->seen[] = $toolUse['input']['options'];

            return true;
        }

        public function result(CreateResponseContent|array $toolUse): array
        {
            $this->seen[] = $toolUse['input']['options'];

            return ['type' => 'tool_result', 'tool_use_id' => $toolUse['id'], 'toolset_name' => 'computer', 'content' => 'Error: no display.', 'is_error' => true];
        }
    };
    $fake = new ClientFake([CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [toolsetCall('computer', 'left_click', ['options' => new ArrayObject])]]), CreateResponse::fake()]);
    $fake->messages()->toolRunner(runnerParameters(), [$handler], thread: false)->runUntilDone();

    expect($handler->seen)->toBe([[], [], []]);
});

test('a toolset nobody handles halts nothing, and a browser\'s skipped call reads the browser\'s text and reaches onToolCall()', function () {
    $seen = [];
    $browser = new class extends DocsBrowser
    {
        protected function readPage(ToolsetCall $call, array $input): string
        {
            throw new ToolError('Error: ref_3 is stale or not found on the current page. Re-read the page to get fresh references.');
        }
    };
    $fake = new ClientFake([
        CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [
            toolsetCall('computer', 'screenshot', [], 'toolu_017nJn3RgSCkTMwuZDb4uUov'),
            toolsetCall('computer', 'left_click'),
            toolsetCall('browser', 'read_page', [], 'toolu_01UvHU5cDyTZ2vXKf5wCkPqR'),
            toolsetCall('browser', 'scroll_to', ['target' => ['type' => 'ref', 'ref' => 'ref_2']], 'toolu_01NRLabsLyVHZPKxbKvkfSMn'),
        ]]),
        CreateResponse::fake(),
    ]);

    $fake->messages()->toolRunner(runnerParameters(), [$browser], thread: false)
        ->onToolCall(function (array $call, array $result) use (&$seen): void {
            $seen[] = is_string($result['content']) ? $result['content'] : $result['content'][0]['text'];
        })
        ->runUntilDone();

    expect($seen)->toBe([
        "Error: Toolset 'computer' member 'screenshot' not found",
        "Error: Toolset 'computer' member 'left_click' not found",
        'Error: ref_3 is stale or not found on the current page. Re-read the page to get fresh references.',
        'Not executed: an earlier action in this turn failed.',
    ]);
});

test('a toolset\'s call that fails while the reply streams keeps the rest of its calls from starting, and they answer Not executed', function () {
    $computer = new DocsComputer(confirm: fn (): bool => true);
    $computer->failScreenshot = new ToolError('Error: Failed to capture screenshot. Display may be locked or unavailable.');
    $fake = new ClientFake([
        CreateStreamedResponse::fake(CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [
            toolsetCall('computer', 'screenshot', [], 'toolu_017nJn3RgSCkTMwuZDb4uUov'),
            toolsetCall('computer', 'left_click', ['coordinate' => [512, 742]]),
        ]])),
        CreateStreamedResponse::fake(CreateResponse::fake()),
    ]);
    $ranWhileStreaming = null;
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$computer], thread: false, stream: true, runToolsEagerly: true);

    foreach ($runner as $stream) {
        foreach ($stream as $event) {
            //
        }

        $ranWhileStreaming ??= $computer->ran;
    }

    expect($ranWhileStreaming)->toBe(['screenshot'])
        ->and($computer->ran)->toBe(['screenshot'])
        ->and($fake->sent(Messages::class)[1]->args()[0]['messages'][2]['content'][1]['content'])->toBe('Not executed: an earlier computer action in this turn failed.');
});

test('the local file policy takes a relative path, and one with . parts or doubled separators, that is under a root', function () {
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'relative-'.bin2hex(random_bytes(4));
    mkdir($base.DIRECTORY_SEPARATOR.'uploads', 0700, true);
    file_put_contents($file = $base.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'r.pdf', 'x');
    $working = (string) getcwd();
    chdir($base);

    try {
        $policy = new LocalFilePolicy(['uploads']);

        expect($policy->uploadPaths(['./uploads/r.pdf', $base.'/./uploads/r.pdf', $base.'//uploads/r.pdf', 'uploads/r.pdf']))->toBe([realpath($file), realpath($file), realpath($file), realpath($file)]);
    } finally {
        chdir($working);
        unlink($file);
        rmdir($base.DIRECTORY_SEPARATOR.'uploads');
        rmdir($base);
    }
});

test('only true from confirm lets a call run, and only true in configs turns a member on', function () {
    $computer = new DocsComputer(confirm: fn (): int => 1);
    $off = new DocsComputer(['left_click' => ['enabled' => 'false']], fn (): bool => true);

    expect($computer->result(toolsetCall('computer', 'left_click'))['content'][0]['text'])->toStartWith('The user did not grant permission')
        ->and($computer->ran)->toBe([])
        ->and($off->toArray()['configs']['left_click'])->toBe(['enabled' => false])
        ->and($off->result(toolsetCall('computer', 'left_click'))['is_error'])->toBeTrue();
});

test('key and hold_key need confirm as type does, and toolConfigs can\'t replace what the toolset sets', function () {
    $keys = new class(confirm: fn (): bool => true) extends ComputerToolset
    {
        protected function key(ToolsetCall $call, array $input): ?string
        {
            return null;
        }

        protected function holdKey(ToolsetCall $call, array $input): ?string
        {
            return null;
        }
    };

    expect(fn () => new $keys)->toThrow(ToolsetException::class, '["hold_key","key"] requires a confirm callable')
        ->and(fn () => new DocsComputer(confirm: fn (): bool => true, toolConfigs: ['type' => 'computer_20251124']))->toThrow(ToolsetException::class, "toolConfigs can't set `type`");
});

test('an error answer holds text alone, cut to 4,096 characters, never empty, and all text is UTF-8', function () {
    $computer = new DocsComputer(confirm: fn (): bool => true);
    $answer = function (string|array $content) use ($computer): array {
        $computer->failScreenshot = new ToolError($content);

        return $computer->result(toolsetCall('computer', 'screenshot'))['content'];
    };
    $image = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'iVBORw0KGgo=']];
    $browser = new class extends DocsBrowser
    {
        protected function readPage(ToolsetCall $call, array $input): string
        {
            return "caf\xE9";
        }
    };

    expect($answer([['type' => 'text', 'text' => 'Error: Failed to capture screenshot.'], $image]))->toBe([['type' => 'text', 'text' => 'Error: Failed to capture screenshot.']])
        ->and($answer(str_repeat('é', 5000)))->toBe([['type' => 'text', 'text' => str_repeat('é', 4096)]])
        ->and($answer([$image]))->toBe([['type' => 'text', 'text' => 'The tool call failed with an empty error message.']])
        ->and($browser->result(toolsetCall('browser', 'read_page'))['content'][0]['text'])->toBe("caf\u{FFFD}")
        ->and(fn () => $computer->result(toolsetCall('browser', 'screenshot')))->toThrow(ToolsetException::class, 'was handed a call of another');
});

test('an upload\'s paths reach the driver resolved, its documents only from the allowlist, and a policy that fails refuses it', function () {
    $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'uploads-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($file = $root.DIRECTORY_SEPARATOR.'report.pdf', 'x');
    $browser = fn (?FilePolicy $policy): BrowserToolset => new class(['file_upload' => ['enabled' => true]], fn (): bool => true, filePolicy: $policy) extends DocsBrowser
    {
        protected function fileUpload(ToolsetCall $call, array $input): ?string
        {
            return implode(',', [...$input['paths'] ?? [], ...$input['document_ids'] ?? []]);
        }
    };
    $text = fn (BrowserToolset $browser, array $input): string => (fn (array $content): string => $content[1]['text'] ?? $content[0]['text'])($browser->result(toolsetCall('browser', 'file_upload', $input))['content']);
    $failing = new class implements FilePolicy
    {
        public function uploadPaths(array $paths): array
        {
            throw new RuntimeException('the scanner is down');
        }

        public function allowsDocument(string $documentId): bool
        {
            return true;
        }

        public function showsDownload(string $path): bool
        {
            return false;
        }
    };

    try {
        $local = $browser(new LocalFilePolicy([$root], uploadDocumentIds: ['doc-1']));

        expect($text($local, ['paths' => [$root.DIRECTORY_SEPARATOR.'.'.DIRECTORY_SEPARATOR.'report.pdf']]))->toBe(realpath($file))
            ->and($text($local, ['document_ids' => ['doc-1']]))->toBe('doc-1')
            ->and($local->result(toolsetCall('browser', 'file_upload', ['document_ids' => ['doc-1', 'doc-2']]))['content'])->toBe([['type' => 'text', 'text' => 'document not in the upload allowlist']])
            ->and($browser(null)->result(toolsetCall('browser', 'file_upload', ['document_ids' => ['doc-1']]))['content'])->toBe([['type' => 'text', 'text' => 'file_upload has no configured document allowlist']])
            ->and($browser($failing)->result(toolsetCall('browser', 'file_upload', ['paths' => [$file]]))['content'])->toBe([['type' => 'text', 'text' => 'the file policy could not vet the upload']]);
    } finally {
        unlink($file);
        rmdir($root);
    }
});

test('the local file policy tells a directory from one whose name starts the same, and a path from a link into a root', function () {
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'policy-'.bin2hex(random_bytes(4));
    mkdir($uploads = $base.DIRECTORY_SEPARATOR.'uploads', 0700, true);
    mkdir($sibling = $base.DIRECTORY_SEPARATOR.'uploads2');
    file_put_contents($uploads.DIRECTORY_SEPARATOR.'q3.pdf', 'q3');
    file_put_contents($sibling.DIRECTORY_SEPARATOR.'q3.pdf', 'q3');
    $policy = new LocalFilePolicy([$uploads]);

    try {
        expect(allowsUpload($policy, $uploads.DIRECTORY_SEPARATOR.'q3.pdf'))->toBeTrue()
            ->and(allowsUpload($policy, $sibling.DIRECTORY_SEPARATOR.'q3.pdf'))->toBeFalse()
            ->and(fn () => $policy->uploadPaths([$uploads.str_repeat('/a', 2048)]))->toThrow(ToolError::class, 'file_upload path is too long')
            ->and(fn () => new LocalFilePolicy([$uploads], $base))->toThrow(ToolsetException::class, 'or hold one')
            // composed: a setting left blank, which reads as the working directory
            ->and(fn () => new LocalFilePolicy([], '', exposeDownloadPaths: true))->toThrow(ToolsetException::class, 'The download directory is blank')
            ->and(fn () => new LocalFilePolicy([' ']))->toThrow(ToolsetException::class, 'Every upload root must be a directory that exists.');

        if (memoryLink($uploads, $base.DIRECTORY_SEPARATOR.'link')) {
            // resolved, it's under a root, but Claude's words must be too, or it would have any path looked up
            expect(allowsUpload($policy, implode(DIRECTORY_SEPARATOR, [$base, 'link', 'q3.pdf'])))->toBeFalse();
        }
    } finally {
        file_exists($base.DIRECTORY_SEPARATOR.'link') && removeLinks($base.DIRECTORY_SEPARATOR.'link');
        unlink($uploads.DIRECTORY_SEPARATOR.'q3.pdf');
        unlink($sibling.DIRECTORY_SEPARATOR.'q3.pdf');
        rmdir($uploads);
        rmdir($sibling);
        rmdir($base);
    }
});

test('history moves skip the URL policy, and a URL that isn\'t a string never reaches it', function () {
    $asked = [];
    $browser = new DocsBrowser(urlPolicy: function (ToolsetCall $call, string $url) use (&$asked): void {
        $asked[] = $url;
    });

    foreach (['back', 'Forward', ' reload '] as $keyword) {
        $browser->result(toolsetCall('browser', 'navigate', ['url' => $keyword]));
    }

    expect($browser->result(toolsetCall('browser', 'navigate', ['url' => ['https://example.com']]))['content'][0]['text'])->toBe("invalid input for browser member 'navigate': url: expected a string")
        ->and($asked)->toBe([]);
});

test('new_tab fails when the browser doesn\'t show its tab as the active one, and a tab gone since isn\'t reported opened', function () {
    $browser = new class extends DocsBrowser
    {
        protected function newTab(ToolsetCall $call, array $input): Tab
        {
            return new Tab('tab-9', 'about:blank', '', true);
        }
    };
    $browser->changes = [['type' => 'tab_opened', 'tab_id' => 'tab-9'], ['type' => 'tab_opened', 'tab_id' => 'tab-1']];
    $refused = $browser->result(toolsetCall('browser', 'new_tab'));

    expect($refused['is_error'])->toBeTrue()
        ->and($refused['content'][0]['text'])->toStartWith('new_tab opened a tab, but the browser does not report it as the only active tab.')
        ->and(end($browser->result(toolsetCall('browser', 'read_page'))['content'])['state_changes'])->toBe([['type' => 'tab_opened', 'tab_id' => 'tab-1']]);
});

test('dialogs past the third are counted', function () {
    $browser = new DocsBrowser;
    $browser->changes = array_fill(0, 5, ['type' => 'dialog_dismissed', 'kind' => 'confirm']);
    $content = $browser->result(toolsetCall('browser', 'read_page'))['content'];

    expect(array_column(array_slice($content, 1, -1), 'text'))->toBe([...array_fill(0, 3, 'A confirm dialog was dismissed.'), '2 more dialogs were dismissed.']);
});

test('a browser_state block lists at most 100 tabs, the active one among them, and 200 changes, the rest with the next answer', function () {
    $browser = new class extends DocsBrowser
    {
        protected function newTab(ToolsetCall $call, array $input): Tab
        {
            return $this->tabs[] = new Tab('tab-151', 'about:blank', '', true);
        }
    };
    $browser->tabs = array_map(fn (int $number): Tab => new Tab("tab-{$number}", "https://example.com/{$number}", "Page {$number}"), range(1, 150));
    $download = fn (int $number): array => ['type' => 'download_started', 'download_id' => "dl-{$number}", 'url' => "https://example.com/{$number}.pdf"];
    $browser->changes = [['type' => 'tab_opened', 'tab_id' => 'tab-150'], ...array_map($download, range(1, 250))];

    $first = $browser->result(toolsetCall('browser', 'new_tab'))['content'][0];
    $second = end($browser->result(toolsetCall('browser', 'read_page'))['content']);

    expect($first['tabs'])->toHaveCount(100)
        ->and($first['tabs'][98]['tab_id'])->toBe('tab-99')
        ->and($first['tabs'][99])->toMatchArray(['tab_id' => 'tab-151', 'active' => true])
        ->and($first['state_changes'])->toHaveCount(200)
        ->and($first['state_changes'][0])->toBe(['type' => 'tab_opened', 'tab_id' => 'tab-151'])
        ->and($first['state_changes'][199])->toBe($download(199))
        // the tab the block doesn't list isn't reported opened, which the API refuses
        ->and($second['state_changes'])->toBe(array_map($download, range(200, 250)))
        ->and(end($browser->result(toolsetCall('browser', 'read_page'))['content']))->not->toHaveKey('state_changes');

    // tabs close, and the one opened past the hundredth is listed, so it's reported, once
    $browser->tabs = array_slice($browser->tabs, 100);
    $third = end($browser->result(toolsetCall('browser', 'read_page'))['content']);

    expect($third['state_changes'])->toBe([['type' => 'tab_opened', 'tab_id' => 'tab-150']])
        ->and(end($browser->result(toolsetCall('browser', 'read_page'))['content']))->not->toHaveKey('state_changes');
});
