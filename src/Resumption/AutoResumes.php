<?php

declare(strict_types=1);

namespace Anthropic\Resumption;

/**
 * What a client that finishes turns by itself (`Factory::withAutoResume()`) gives a message thread and a tool runner to
 * know it by: its transporter, and the Messages resource over it.
 *
 * @internal
 */
interface AutoResumes
{
    /**
     * Null when the client resumes nothing.
     */
    public function autoResume(): ?AutoResume;
}
