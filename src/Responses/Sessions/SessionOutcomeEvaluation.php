<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

/**
 * Where an outcome a session works toward stands: `result` is `pending`, `running` or `evaluating` until it ends
 * (`completedAt`) as `satisfied`, `max_iterations_reached`, `failed` or `interrupted`, `iteration` the revision it's
 * on, from 0, and `explanation` the grader's words on the last evaluation.
 *
 * @phpstan-type SessionOutcomeEvaluationShape array{type: string, outcome_id: string, description: string, iteration: int, result: string, explanation?: string|null, completed_at?: string|null}
 */
class SessionOutcomeEvaluation
{
    /**
     * @param  SessionOutcomeEvaluationShape  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $outcomeId,
        public readonly string $description,
        public readonly int $iteration,
        public readonly string $result,
        public readonly ?string $explanation,
        public readonly ?string $completedAt,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  SessionOutcomeEvaluationShape  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['outcome_id'],
            $attributes['description'],
            $attributes['iteration'],
            $attributes['result'],
            $attributes['explanation'] ?? null,
            $attributes['completed_at'] ?? null,
            $attributes,
        );
    }

    /**
     * @return SessionOutcomeEvaluationShape
     */
    public function toArray(): array
    {
        $result = [
            'type' => $this->type,
            'outcome_id' => $this->outcomeId,
            'description' => $this->description,
            'iteration' => $this->iteration,
            'result' => $this->result,
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->explanation !== null) {
            $result['explanation'] = $this->explanation;
        }

        if ($this->completedAt !== null) {
            $result['completed_at'] = $this->completedAt;
        }

        return array_replace($this->attributes, $result);
    }
}
