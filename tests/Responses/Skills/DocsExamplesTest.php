<?php

declare(strict_types=1);

use Anthropic\Responses\Skills\DeletedSkillResponse;
use Anthropic\Responses\Skills\DeletedSkillVersionResponse;
use Anthropic\Responses\Skills\SkillListResponse;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\Responses\Skills\SkillVersionListResponse;
use Anthropic\Responses\Skills\SkillVersionResponse;

test('docs examples round-trip through toArray()', function (string $class, string $example) {
    $response = $class::from(json_decode(skillsDocsExamples()[$example], true), meta());

    expect(docsExampleJson($response->toArray()))->toBe(docsExampleJson(skillsDocsExamples()[$example]));
})->with([
    'skill' => [SkillResponse::class, 'skill'],
    'skill list' => [SkillListResponse::class, 'skill list'],
    'deleted skill' => [DeletedSkillResponse::class, 'deleted skill'],
    'version' => [SkillVersionResponse::class, 'version'],
    'version list' => [SkillVersionListResponse::class, 'version list'],
    'deleted version' => [DeletedSkillVersionResponse::class, 'deleted version'],
]);

test('a fake round-trips through from()', function () {
    $skill = SkillResponse::fake();

    expect(SkillResponse::from($skill->toArray(), meta())->toArray())->toBe($skill->toArray())
        ->and($skill['source'])->toBe(['type' => 'custom'])
        ->and(SkillVersionResponse::fake()['skill_id'])->toBe('skill_01JAbcdefghijklmnopqrstuvw');
});
