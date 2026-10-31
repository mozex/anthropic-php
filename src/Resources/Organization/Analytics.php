<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\AnalyticsContract;
use Anthropic\Resources\Concerns\Transportable;

class Analytics implements AnalyticsContract
{
    use Transportable;

    /**
     * The beta the Usage and Cost Analytics API is served under: its calls add it to the request's betas.
     */
    public const BETA = 'analytics-usage-cost-2026-08-24';

    /**
     * Lists the organization's token usage, broken out by the dimensions you choose.
     */
    public function usage(): AnalyticsUsage
    {
        return new AnalyticsUsage($this->transporter);
    }

    /**
     * Lists the organization's cost in USD, broken out by the dimensions you choose.
     */
    public function cost(): AnalyticsCost
    {
        return new AnalyticsCost($this->transporter);
    }
}
