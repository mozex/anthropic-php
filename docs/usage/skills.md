---
title: Skills
weight: 10
---

A skill is a folder of instructions, scripts and resources that Claude loads in the code execution container when a task calls for it. `$client->skills()` uploads your own skills and manages their versions; Anthropic's (`pptx`, `xlsx`, `docx` and `pdf`) are listed beside them. The Skills API is generally available, so no beta header is needed. If you send `skills-2025-10-02` on your requests, take it out: with it, the API answers in the beta's shapes, which these responses don't read.

## Creating a skill

A skill is a directory with a `SKILL.md` at its top, whose YAML frontmatter has a `name` and a `description`. `Upload::fromDirectory()` turns the directory into the files the API takes, each named with the directory's name and its path inside it (`financial_skill/SKILL.md`, `financial_skill/analyze.py`):

```php
use Anthropic\ValueObjects\Upload;

$skill = $client->skills()->create([
    'files' => Upload::fromDirectory('/path/to/financial_skill'),
]);

$skill->id;              // 'skill_01AbCdEfGhIjKlMnOpQrStUv'
$skill->displayName;     // 'financial-skill', from the SKILL.md name
$skill->latestVersionId; // 'skver_01AbCdEfGhIjKlMnOpQrStUv'
$skill->source->type;    // 'custom'
$skill->createdAt;       // '2024-10-30T23:58:27.427722Z'
```

Pass `display_name` to label it otherwise (up to 255 characters; it doesn't need to be unique). `fromDirectory()` walks every file below the directory in name order and leaves out a link to another directory. Dot files go too, a `.env` or a `.git` directory included, so point it at a directory that holds only the skill. Each file is opened as the request is built, one at a time.

You can also build the list yourself, or send one zip archive of the directory:

```php
$skill = $client->skills()->create([
    'files' => [
        Upload::fromPath('financial_skill/SKILL.md', 'financial_skill/SKILL.md'),
        Upload::fromPath('financial_skill/analyze.py', 'financial_skill/analyze.py'),
    ],
]);

$skill = $client->skills()->create([
    'files' => Upload::fromPath('/path/to/financial_skill.zip'),
]);
```

The upload must stay under 30 MB in all. The `name` in `SKILL.md` is at most 64 characters of lowercase letters, numbers and hyphens, and can't contain `anthropic` or `claude`; the `description` is at most 1,024 characters.

## Using a skill in a message

Skills run in the code execution container, so a request names them in `container.skills` and turns on the code execution tool:

```php
$response = $client->messages()->create([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 4096,
    'container' => [
        'skills' => [
            ['type' => 'custom', 'skill_id' => $skill->id, 'version' => 'latest'],
            ['type' => 'anthropic', 'skill_id' => 'xlsx', 'version' => 'latest'],
        ],
    ],
    'messages' => [
        ['role' => 'user', 'content' => 'Use the financial skill on this quarter\'s numbers.'],
    ],
    'tools' => [
        ['type' => 'code_execution_20250825', 'name' => 'code_execution'],
    ],
]);
```

`version` takes `latest`, a version ID, or for Anthropic's skills a date such as `20251013`. A request can name up to 20 skills. Files a skill writes come back as `file_id`s you download through [Files](./files.md).

## Listing, retrieving and deleting skills

```php
$page = $client->skills()->list(['source' => 'custom', 'limit' => 20]);

foreach ($page->data as $skill) {
    $skill->id;
    $skill->displayName;
}

$page->nextPage; // the next page's `page`, or null on the last one
```

`source` filters by `custom` or `anthropic`. `iterate()` walks every page for you, one `SkillResponse` at a time:

```php
foreach ($client->skills()->iterate(['source' => 'custom']) as $skill) {
    // ...
}
```

```php
$skill = $client->skills()->retrieve('skill_01AbCdEfGhIjKlMnOpQrStUv');

$response = $client->skills()->delete('skill_01AbCdEfGhIjKlMnOpQrStUv');
$response->type;    // 'skill_deleted'
$response->skillId; // 'skill_01AbCdEfGhIjKlMnOpQrStUv'
```

Deleting a skill deletes every version of it.

## Versions

A new version is a whole snapshot: upload the skill's full file set again, with the same `name` in `SKILL.md`. A file you leave out isn't carried over.

```php
$versions = $client->skills()->versions();

$version = $versions->create('skill_01AbCdEfGhIjKlMnOpQrStUv', [
    'files' => Upload::fromDirectory('/path/to/financial_skill'),
]);

$version->id;          // 'skver_01AbCdEfGhIjKlMnOpQrStUv'
$version->skillId;     // 'skill_01AbCdEfGhIjKlMnOpQrStUv'
$version->name;        // 'financial-skill'
$version->description; // 'Docs example skill.'
```

`list()` and `iterate()` give a skill's versions newest first. `retrieve()` takes a version ID, or `latest`, its default:

```php
$latest = $versions->retrieve('skill_01AbCdEfGhIjKlMnOpQrStUv');

foreach ($versions->iterate('skill_01AbCdEfGhIjKlMnOpQrStUv') as $version) {
    // ...
}

$versions->delete('skill_01AbCdEfGhIjKlMnOpQrStUv', 'skver_01AbCdEfGhIjKlMnOpQrStUv');
```

A skill's only version can't be deleted: upload a replacement first, or delete the skill.

`download()` returns a version's files as a zip archive, and `downloadStream()` the same as a PSR-7 stream, which throws a `TransporterException` if the download is cut off partway. Both take the version's ID, never `latest` (read the skill's `latestVersionId`), and download your own skills only, since a workspace key can't download Anthropic's:

```php
$zip = $versions->download('skill_01AbCdEfGhIjKlMnOpQrStUv', 'skver_01AbCdEfGhIjKlMnOpQrStUv');

file_put_contents('financial_skill.zip', $zip);
```

## Testing

Under `ClientFake`, skills calls are recorded under `Anthropic\Resources\Skills` and version calls under `Anthropic\Resources\SkillVersions`. The fakes answer with the reference's examples:

```php
use Anthropic\Resources\SkillVersions;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\Responses\Skills\SkillVersionResponse;
use Anthropic\Testing\ClientFake;
use Anthropic\ValueObjects\Upload;

$client = new ClientFake([
    SkillResponse::fake(['display_name' => 'Financial skill']),
    SkillVersionResponse::fake(),
]);

$skill = $client->skills()->create(['files' => [Upload::fromString("---\nname: financial-skill\n---\n", 'financial_skill/SKILL.md')]]);

$client->skills()->versions()->retrieve($skill->id);

$client->assertSent(SkillVersions::class, fn (string $method, string $skillId) => $method === 'retrieve' && $skillId === $skill->id);
```

`downloadStream()` answers from `download()`'s queued responses and records a `download` call.

---

For the full API reference, see the [Skills guide](https://platform.claude.com/docs/en/build-with-claude/skills-guide) and the [Skills endpoint reference](https://platform.claude.com/docs/en/api/skills/create) on the Anthropic docs.
