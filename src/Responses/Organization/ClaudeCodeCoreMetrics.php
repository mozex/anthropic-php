<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * An actor's Claude Code activity for the day: the sessions they started, the lines of code Claude Code changed, and
 * the commits and pull requests it created.
 */
class ClaudeCodeCoreMetrics
{
    /**
     * @param  array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}  $attributes
     */
    private function __construct(
        public readonly int $numSessions,
        public readonly ClaudeCodeLinesOfCode $linesOfCode,
        public readonly int $commitsByClaudeCode,
        public readonly int $pullRequestsByClaudeCode,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['num_sessions'],
            ClaudeCodeLinesOfCode::from($attributes['lines_of_code']),
            $attributes['commits_by_claude_code'],
            $attributes['pull_requests_by_claude_code'],
            $attributes,
        );
    }

    /**
     * @return array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'num_sessions' => $this->numSessions,
            'lines_of_code' => $this->linesOfCode->toArray(),
            'commits_by_claude_code' => $this->commitsByClaudeCode,
            'pull_requests_by_claude_code' => $this->pullRequestsByClaudeCode,
        ]);
    }
}
