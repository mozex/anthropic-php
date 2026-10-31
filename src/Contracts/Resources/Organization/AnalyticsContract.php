<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

interface AnalyticsContract
{
    /**
     * Lists the organization's token usage, broken out by the dimensions you choose.
     */
    public function usage(): AnalyticsUsageContract;

    /**
     * Lists the organization's cost in USD, broken out by the dimensions you choose.
     */
    public function cost(): AnalyticsCostContract;
}
