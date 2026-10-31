<?php

declare(strict_types=1);

use Anthropic\Resources\Skills;
use Anthropic\Resources\SkillVersions;
use Anthropic\Responses\Skills\DeletedSkillResponse;
use Anthropic\Responses\Skills\DeletedSkillVersionResponse;
use Anthropic\Responses\Skills\SkillListResponse;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\Responses\Skills\SkillVersionListResponse;
use Anthropic\Responses\Skills\SkillVersionResponse;
use Anthropic\Testing\ClientFake;
use Anthropic\ValueObjects\Upload;
use GuzzleHttp\Psr7\Response;

test('a skill is created from its files, each under its path inside the skill, on the GA API', function () {
    $history = [];
    $client = historyClient($history, skillsDocsExamples()['skill']);
    $files = array_map(fn (string $name): Upload => Upload::fromString(skillsGuideFiles()[$name], $name), array_keys(skillsGuideFiles()));

    $skill = $client->skills()->create(['files' => $files, 'display_name' => 'Financial skill']);
    $request = sentRequest($history);

    expect($request->getMethod())->toBe('POST')
        ->and($request->getUri()->getPath())->toBe('/v1/skills')
        ->and($request->hasHeader('anthropic-beta'))->toBeFalse()
        ->and((string) $request->getBody())->toContain('name="files[]"; filename="financial_skill/SKILL.md"')
        ->toContain('name="files[]"; filename="financial_skill/analyze.py"')
        ->toContain("name: financial-skill\n")
        ->toContain('Content-Disposition: form-data; name="display_name"')
        ->toContain("\r\n\r\nFinancial skill\r\n")
        ->and($skill)->toBeInstanceOf(SkillResponse::class)
        ->id->toBe('skill_01JAbcdefghijklmnopqrstuvw')
        ->type->toBe('skill')
        ->displayName->toBe('display_name')
        ->latestVersionId->toBe('latest_version_id')
        ->createdAt->toBe('2024-10-30T23:58:27.427722Z')
        ->updatedAt->toBe('2024-10-30T23:58:27.427722Z')
        ->and($skill->source->type)->toBe('custom');
});

test('a field left null goes out as no part at all', function () {
    $history = [];
    $client = historyClient($history, skillsDocsExamples()['skill']);

    $client->skills()->create(['files' => [Upload::fromString(skillsGuideFiles()['financial_skill/SKILL.md'], 'financial_skill/SKILL.md')], 'display_name' => null]);

    expect((string) sentRequest($history)->getBody())->toContain('name="files[]"; filename="financial_skill/SKILL.md"')
        ->not->toContain('display_name');
});

test('one zip archive goes out as a files[] part too', function () {
    $history = [];
    $client = historyClient($history, skillsDocsExamples()['skill'], skillsDocsExamples()['version']);
    // composed: the guide's zip, by its name
    $zip = Upload::fromString('PK', 'example_skill.zip');

    $client->skills()->create(['files' => $zip]);
    $client->skills()->versions()->create('skill_01JAbcdefghijklmnopqrstuvw', ['files' => $zip]);

    expect((string) sentRequest($history)->getBody())->toContain('name="files[]"; filename="example_skill.zip"')
        ->and((string) sentRequest($history, 1)->getBody())->toContain('name="files[]"; filename="example_skill.zip"')
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe('/v1/skills/skill_01JAbcdefghijklmnopqrstuvw/versions');
});

test('skills are listed, walked by next_page, retrieved and deleted', function () {
    $history = [];
    // composed: the docs' last page has no next one
    $last = json_encode([...skillsListDocsExample(), 'next_page' => null]);
    $client = historyClient($history, skillsDocsExamples()['skill list'], skillsDocsExamples()['skill list'], $last, skillsDocsExamples()['skill'], skillsDocsExamples()['deleted skill']);

    $page = $client->skills()->list(['source' => 'custom', 'limit' => 1]);
    $walked = iterator_to_array($client->skills()->iterate(['source' => 'custom']), false);
    $skill = $client->skills()->retrieve('skill_01JAbcdefghijklmnopqrstuvw');
    $deleted = $client->skills()->delete('skill_01JAbcdefghijklmnopqrstuvw');

    expect($page)->toBeInstanceOf(SkillListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0])->toBeInstanceOf(SkillResponse::class)
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('source=custom&limit=1')
        ->and($walked)->toHaveCount(2)
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('source=custom&page=next_page')
        ->and($skill->id)->toBe('skill_01JAbcdefghijklmnopqrstuvw')
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe('/v1/skills/skill_01JAbcdefghijklmnopqrstuvw')
        ->and($deleted)->toBeInstanceOf(DeletedSkillResponse::class)
        ->type->toBe('skill_deleted')
        ->and(sentRequest($history, 4)->getMethod())->toBe('DELETE');
});

test('a skill\'s versions are created, listed, walked, retrieved, downloaded and deleted', function () {
    $history = [];
    // composed: the docs' last page has no next one, and a zip's first bytes
    $last = json_encode([...json_decode(skillsDocsExamples()['version list'], true), 'next_page' => null]);
    $client = historyClient($history, skillsDocsExamples()['version'], skillsDocsExamples()['version list'], $last, skillsDocsExamples()['version'], skillsDocsExamples()['deleted version']);
    $versions = $client->skills()->versions();

    $version = $versions->create('skill_01JAbcdefghijklmnopqrstuvw', ['files' => [Upload::fromString(skillsGuideFiles()['financial_skill/SKILL.md'], 'financial_skill/SKILL.md')]]);
    $walked = iterator_to_array($versions->iterate('skill_01JAbcdefghijklmnopqrstuvw', ['limit' => 1]), false);
    $latest = $versions->retrieve('skill_01JAbcdefghijklmnopqrstuvw');
    $deleted = $versions->delete('skill_01JAbcdefghijklmnopqrstuvw', 'id');

    expect($version)->toBeInstanceOf(SkillVersionResponse::class)
        ->id->toBe('id')
        ->skillId->toBe('skill_01JAbcdefghijklmnopqrstuvw')
        ->name->toBe('name')
        ->description->toBe('description')
        ->createdAt->toBe('2024-10-30T23:58:27.427722Z')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/skills/skill_01JAbcdefghijklmnopqrstuvw/versions')
        ->and($walked)->toHaveCount(2)
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('limit=1')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('limit=1&page=next_page')
        ->and($latest->id)->toBe('id')
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe('/v1/skills/skill_01JAbcdefghijklmnopqrstuvw/versions/latest')
        ->and($deleted)->toBeInstanceOf(DeletedSkillVersionResponse::class)
        ->type->toBe('skill_version_deleted')
        ->and(sentRequest($history, 4)->getUri()->getPath())->toBe('/v1/skills/skill_01JAbcdefghijklmnopqrstuvw/versions/id');

    $client = mockContentClient('GET', 'skills/skill_01JAbcdefghijklmnopqrstuvw/versions/id/content', [], 'PK');
    expect($client->skills()->versions()->download('skill_01JAbcdefghijklmnopqrstuvw', 'id'))->toBe('PK');
});

test('a version downloads as a stream, and the fake answers it from download()', function () {
    $client = mockStreamClient('GET', 'skills/skill_01JAbcdefghijklmnopqrstuvw/versions/id/content', [], new Response(200, ['Content-Type' => 'application/zip'], 'PK'));
    // composed: a zip's first bytes
    $fake = new ClientFake(['PK']);

    expect((string) $client->skills()->versions()->downloadStream('skill_01JAbcdefghijklmnopqrstuvw', 'id'))->toBe('PK')
        ->and((string) $fake->skills()->versions()->downloadStream('skill_01JAbcdefghijklmnopqrstuvw', 'id'))->toBe('PK');

    $fake->assertSent(SkillVersions::class, fn (string $method, string $skillId, string $version): bool => $method === 'download' && $version === 'id');
});

test('the fake records skills and versions under their own resources, answering with the docs\' shapes', function () {
    $fake = new ClientFake;

    $skill = $fake->skills()->create(['files' => [Upload::fromString('---', 'financial_skill/SKILL.md')]]);
    $page = $fake->skills()->list();
    $latest = $fake->skills()->versions()->retrieve('skill_01JAbcdefghijklmnopqrstuvw');
    $versions = $fake->skills()->versions()->list('skill_01JAbcdefghijklmnopqrstuvw');

    expect($skill->id)->toBe('skill_01JAbcdefghijklmnopqrstuvw')
        ->and($page->nextPage)->toBeNull()
        ->and($latest->name)->toBe('name')
        ->and($versions->data)->toHaveCount(1)
        ->and(SkillResponse::fake(['display_name' => 'Refunds'])->displayName)->toBe('Refunds')
        ->and(DeletedSkillResponse::fake()->id)->toBe('skill_01JAbcdefghijklmnopqrstuvw')
        ->and(DeletedSkillVersionResponse::fake()->type)->toBe('skill_version_deleted')
        ->and(SkillVersionListResponse::fake()->data[0]->skillId)->toBe('skill_01JAbcdefghijklmnopqrstuvw');

    $fake->assertSent(Skills::class, 2);
    $fake->assertSent(SkillVersions::class, fn (string $method, string $skillId, mixed $version = null): bool => $method === 'retrieve' && $version === 'latest');
});
