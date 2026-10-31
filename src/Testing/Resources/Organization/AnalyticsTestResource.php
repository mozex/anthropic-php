<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\AnalyticsContract;
use Anthropic\Resources\Organization\Analytics;
use Anthropic\Testing\Resources\Concerns\Testable;

class AnalyticsTestResource implements AnalyticsContract
{
    use Testable;

    protected function resource(): string
    {
        return Analytics::class;
    }

    public function usage(): AnalyticsUsageTestResource
    {
        return new AnalyticsUsageTestResource($this->fake);
    }

    public function cost(): AnalyticsCostTestResource
    {
        return new AnalyticsCostTestResource($this->fake);
    }
}
