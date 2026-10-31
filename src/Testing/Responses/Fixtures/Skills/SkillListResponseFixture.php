<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Skills;

class SkillListResponseFixture
{
    public const ATTRIBUTES = [
        'data' => [
            SkillResponseFixture::ATTRIBUTES,
        ],
        // composed: the last page, so a fake list ends where it starts
        'next_page' => null,
    ];
}
