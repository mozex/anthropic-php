<?php

declare(strict_types=1);

namespace Anthropic\Resources\Concerns;

use Anthropic\Contracts\ResponseContract;
use Anthropic\ValueObjects\Transporter\Payload;
use Closure;
use Generator;
use RuntimeException;
use Stringable;

trait Paginates
{
    /**
     * Yields every item of a list, calling it page by page: a page's `next_page` becomes the next call's `page`, and a
     * page that has the key ends the walk without it, unless it's null beside a true `has_more` (a fake built the old
     * way on a GA fixture); otherwise, and always for a walk that started with `after_id` or `before_id` (which the API
     * takes beside `page` on no list), while `has_more` is true, its `last_id` becomes `after_id`, or its `first_id`
     * becomes `before_id` when the first call paged backwards. A page without items doesn't end the walk, and one that
     * says more follow but gives no new cursor to ask for them with throws, since the items still missing would go
     * unnoticed. The other parameters carry over, and nothing is requested until the caller loops.
     *
     * @template TPage of ResponseContract
     * @template TItem
     *
     * @param  array<string, mixed>  $parameters
     * @param  Closure(array<string, mixed>): TPage  $list
     * @param  Closure(TPage): array<int, TItem>  $items
     * @return Generator<int, TItem, mixed, void>
     */
    private function paginate(array $parameters, Closure $list, Closure $items): Generator
    {
        $parameters = Payload::withArrays($parameters);

        // A cursor as the text it goes out as, to tell the walk's direction and a cursor that comes back.
        foreach (['page', 'after_id', 'before_id'] as $name) {
            if (($parameters[$name] ?? null) instanceof Stringable) {
                $parameters[$name] = (string) $parameters[$name];
            }
        }

        $backwards = is_string($parameters['before_id'] ?? null) && $parameters['before_id'] !== '';
        [$cursor, $nextIdKey] = $backwards ? ['before_id', 'first_id'] : ['after_id', 'last_id'];
        // a null one isn't sent
        $byId = isset($parameters['after_id']) || isset($parameters['before_id']);

        while (true) {
            $page = $list($parameters);

            // One item at a time, so the keys run on across pages.
            foreach ($items($page) as $item) {
                yield $item;
            }

            $attributes = $page->toArray();
            $hasMore = $attributes['has_more'] ?? null;
            $nextPage = $byId ? null : $attributes['next_page'] ?? null;

            if (is_string($nextPage) && $nextPage !== '') {
                if ($nextPage !== ($parameters['page'] ?? null)) {
                    $parameters['page'] = $nextPage;

                    continue;
                }

                // The cursor the last call already sent would fetch the same page forever.
                if ($hasMore !== false) {
                    throw self::stuck();
                }
            }

            if ($hasMore !== true) {
                return;
            }

            $nextId = $attributes[$nextIdKey] ?? null;

            if (! is_string($nextId) || $nextId === '' || $nextId === ($parameters[$cursor] ?? null)) {
                throw self::stuck();
            }

            $parameters[$cursor] = $nextId;
        }
    }

    private static function stuck(): RuntimeException
    {
        return new RuntimeException('The list says more items follow, but gives no new cursor to ask for them with, so the walk ends with items missing.');
    }
}
