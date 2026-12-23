<?php

declare(strict_types=1);

namespace Anthropic\Threads;

/**
 * The tool calls that run on after their first result (async tools), and what has come of them since. Which calls run is
 * read from the messages each time, so a replay, a fork or a history given by hand can't disagree with it: only what no
 * request has taken yet is kept here.
 *
 * @internal for a message thread, and the tool runner without one
 */
class RunningCalls
{
    /**
     * What a wait is answered with, in the docs' words.
     */
    private const ARRIVED = 'A result arrived.';

    private const NONE_RUNS = 'No call is running.';

    private const REPLY_NOW = 'If a message from the user follows that you have not answered and it needs a tool call, make that call now. Otherwise write your reply in a response with no call, even if you can only say that the work is still running. Do not call wait in that response.';

    /**
     * The later result of each call that no request has taken, by `tool_use` id, and whether one that did was refused.
     *
     * @var array<string, array{result: array<string, mixed>, refused?: true}>
     */
    private array $late = [];

    /**
     * The calls a runner has started whose results aren't in the history yet, by `tool_use` id.
     *
     * @var array<string, true>
     */
    private array $started = [];

    /**
     * When the reply that called the wait tool came.
     */
    private ?int $since = null;

    /**
     * The calls these messages leave running, by `tool_use` id: those whose latest result is a running one.
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return array<string, array<array-key, mixed>> their `tool_use` blocks
     */
    public static function openIn(array $messages): array
    {
        $calls = $open = [];

        foreach ($messages as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (! is_array($block)) {
                    continue;
                }

                $id = self::id($block, 'id');
                $answers = self::id($block, 'tool_use_id');

                if (($block['type'] ?? null) === 'tool_use' && $id !== '') {
                    $calls[$id] = $block;
                } elseif (($block['type'] ?? null) === 'tool_result' && isset($calls[$answers])) {
                    if (($block['status'] ?? null) === 'running') {
                        $open[$answers] = $calls[$answers];
                    } else {
                        unset($open[$answers]);
                    }
                }
            }
        }

        return $open;
    }

    /**
     * Whether a tool call ran on somewhere in these messages, ended since or not.
     *
     * @param  list<array<array-key, mixed>>  $messages
     */
    public static function everIn(array $messages): bool
    {
        foreach ($messages as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_result' && ($block['status'] ?? null) === 'running') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a request's `tools` have the wait tool.
     */
    public static function canWait(mixed $tools): bool
    {
        foreach (is_array($tools) ? $tools : [] as $tool) {
            if (is_array($tool) && is_string($tool['type'] ?? null) && preg_match('/^wait_\d+$/D', $tool['type']) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $call
     */
    public static function isWait(array $call): bool
    {
        return ($call['type'] ?? null) === 'tool_use' && ($call['name'] ?? null) === 'wait' && ($call['toolset_name'] ?? null) === null;
    }

    /**
     * Whether a later result waits for a request.
     */
    public function hasLate(): bool
    {
        return $this->late !== [];
    }

    /**
     * Whether one of these results ends its call.
     *
     * @param  array<string, array{result: array<string, mixed>, refused?: true}>  $results
     */
    public static function haveOutcome(array $results): bool
    {
        return array_filter($results, fn (array $late): bool => ($late['result']['status'] ?? null) !== 'running') !== [];
    }

    /**
     * Whether a later result of this call waits for a request.
     */
    public function has(string $toolUseId): bool
    {
        return isset($this->late[$toolUseId]);
    }

    /**
     * A call a runner starts, before its reply is in the history: it can end before that.
     */
    public function started(string $toolUseId): void
    {
        $this->started[$toolUseId] = true;
    }

    public function forgetStarted(): void
    {
        $this->started = [];
    }

    /**
     * The last reply came just now, with a wait to answer or none.
     */
    public function replied(bool $waits): void
    {
        $this->since = $waits ? time() : null;
    }

    /**
     * The outcome that waits for a call, taken out: a call that can have one result alone gets it as that.
     *
     * @return array<string, mixed>|null
     */
    public function takeOutcome(string $toolUseId): ?array
    {
        $outcome = $this->hasEnded($toolUseId) ? $this->late[$toolUseId]['result'] : null;
        unset($this->late[$toolUseId]);

        return $outcome;
    }

    /**
     * The calls still running after these messages and what waits to be sent.
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return array<string, array<array-key, mixed>>
     */
    public function running(array $messages): array
    {
        return array_filter(self::openIn($messages), fn (int|string $id): bool => ! $this->hasEnded((string) $id), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Takes a later result of a call that runs, or that waits for its first one.
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return bool whether the call could take one
     */
    public function add(string $toolUseId, mixed $output, bool $ends, array $messages): bool
    {
        // one that has just started can end before its reply is in the history, never after its result is
        $starts = isset($this->started[$toolUseId]) && ! isset(self::resultsIn($messages)[$toolUseId]);

        if ($this->hasEnded($toolUseId) || (! $starts && ! self::takes($toolUseId, $messages))) {
            return false;
        }

        $result = ToolOutput::later($toolUseId, $output, $ends);

        if ($result !== null) {
            $this->put($toolUseId, ['result' => $result]);
        }

        return true;
    }

    /**
     * Drops what waits for a call these messages no longer hold open.
     *
     * @param  list<array<array-key, mixed>>  $messages
     */
    public function keepOnly(array $messages): void
    {
        $this->late = array_filter($this->late, fn (int|string $id): bool => self::takes((string) $id, $messages), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The next request's messages with what it brings of the running calls, by the rules of "Send a late result", "Answer a
     * wait call" and "After a response that you leave out": the later results first, joined to a call's update that no reply
     * followed, or in place of its first result; then an answer for each wait.
     *
     * @param  list<array<array-key, mixed>>  $before  the messages up to the last reply that goes out
     * @param  list<array<array-key, mixed>>  $next  those after it
     * @param  list<string>  $waits  the calls of the wait tool to answer
     * @param  bool  $held  whether nothing but the waits kept that reply from being answered
     * @return array{messages: list<array<array-key, mixed>>, sent: array<string, array{result: array<string, mixed>, refused?: true}>, added: bool} `added` when they
     *                                                                                                                                               start with a message of their own
     */
    public function compose(array $before, array $next, array $waits, bool $held): array
    {
        $ranBefore = self::openIn($before);
        $places = self::resultsIn($next);
        $sent = $results = [];
        $arrived = false;

        foreach ($this->late as $id => $late) {
            $place = $places[$id] ?? null;

            if ($place === null) {
                $results[] = $late['result'];
            } else {
                [$message, $block] = $place;
                /** @var array{content: array<array-key, array<string, mixed>>} $holder */
                $holder = $next[$message];
                $there = $holder['content'][$block];

                // output has no place in a first running result, and only an outcome takes its place
                if (! isset($ranBefore[$id]) && ($late['result']['status'] ?? null) === 'running') {
                    continue;
                }

                $holder['content'][$block] = [
                    ...(isset($ranBefore[$id]) ? ToolOutput::joined($there, $late['result']) : $late['result']),
                    ...array_intersect_key($there, ['cache_control' => true]),
                ];
                $next[$message] = $holder;
            }

            $sent[$id] = $late;
            $arrived = $arrived || isset($ranBefore[$id]);
        }

        // what a turn sent again brought already
        $arrived = $arrived || array_intersect_key($ranBefore, $places) !== [];
        $runs = self::openIn([...$before, ...$next, ['role' => 'user', 'content' => $results]]) !== [];
        $answer = match (true) {
            $arrived => self::ARRIVED,
            $runs => 'No news. The wait ended after '.($held && $this->since !== null ? max(0, time() - $this->since) : 0).' seconds.',
            default => self::NONE_RUNS,
        }.($runs && self::holdsWords($next) ? ' '.self::REPLY_NOW : '');

        $answers = array_map(fn (string $id): array => ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $answer], $waits);

        return [...self::withResults($next, [...$answers, ...$results]), 'sent' => $sent];
    }

    /**
     * What went with a request leaves the store, until the request is known to have failed.
     *
     * @param  array<string, array{result: array<string, mixed>, refused?: true}>  $sent
     */
    public function take(array $sent): void
    {
        $this->late = array_diff_key($this->late, $sent);
    }

    /**
     * Results a request took come back, ahead of what came since.
     *
     * @param  array<string, array{result: array<string, mixed>, refused?: true}>  $sent
     */
    public function putBack(array $sent): void
    {
        foreach ($sent as $id => $late) {
            $since = $this->late[$id] ?? null;
            $this->late[$id] = $late;

            if ($since !== null) {
                $this->put((string) $id, $since);
            }
        }
    }

    /**
     * Results a refused request took: one that went beside a user's own words goes again once, since the words may be what
     * was refused; any other would have every later turn refused, so its call ends without its output, or goes on without
     * the update.
     *
     * @param  array<string, array{result: array<string, mixed>, refused?: true}>  $sent
     * @param  list<array<array-key, mixed>>  $messages  what holds the calls
     */
    public function refused(array $sent, bool $besideWords, array $messages): void
    {
        $names = [];

        foreach ($sent === [] ? [] : $messages as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_use' && is_string($block['name'] ?? null)) {
                    $names[self::id($block, 'id')] = $block['name'];
                }
            }
        }

        foreach ($sent as $id => $late) {
            // PHP makes a number of a key that reads as one
            $id = (string) $id;

            if ($besideWords && ! isset($late['refused'])) {
                $this->putBack([$id => [...$late, 'refused' => true]]);
            } elseif (($late['result']['status'] ?? null) !== 'running') {
                $this->late[$id] = ['result' => ToolOutput::withheld($id, $names[$id] ?? '')];
            }
        }
    }

    /**
     * Goes on from another place of a conversation, an earlier one say: a call that runs there gets again what it had been
     * given since.
     *
     * @param  self|null  $then  what waited there, when that is known: a result refused already isn't tried again, and one
     *                           that was to be a call's first waits there again
     * @param  array<string, array{result: array<string, mixed>, pushed: list<array<array-key, mixed>>}>  $ran  the first results kept there for calls that wait for one
     * @param  list<array<array-key, mixed>>  $kept
     * @param  list<array<array-key, mixed>>  $history  the messages until now
     */
    public function goBack(array $kept, array $history, bool $refused, ?self $then = null, array $ran = []): void
    {
        $open = self::openIn($kept);
        $sent = [];

        if ($open !== []) {
            $had = self::resultsByCall($kept);

            foreach (array_intersect_key(self::resultsByCall($history), $open) as $id => $results) {
                $alike = 0;

                while (isset($had[$id][$alike], $results[$alike]) && $had[$id][$alike] == $results[$alike]) {
                    $alike++;
                }

                foreach (array_slice($results, $alike) as $result) {
                    $sent[$id] = [...(isset($then->late[$id]['refused']) ? ['refused' => true] : []), 'result' => isset($sent[$id]) ? ToolOutput::joined($sent[$id]['result'], $result) : $result];
                }
            }
        }

        // a run that is taken back can have answered a call that waits there for its first result again: what came after that
        // one. A fork's caller answers such a call anew, with another job perhaps
        foreach ($then === null ? [] : self::resultsByCall($history) as $id => $results) {
            $since = array_slice($results, ($results[0]['status'] ?? null) === 'running' ? 1 : 0);
            // an outcome can have gone in the place of the running result that is kept there
            $ranOn = count($since) < count($results) || ($ran[$id]['result']['status'] ?? null) === 'running';

            if ($since !== [] && $ranOn && ! isset($open[$id]) && self::takes((string) $id, $kept)) {
                $sent[$id] = [...(isset($then->late[$id]['refused']) ? ['refused' => true] : []), 'result' => array_reduce(array_slice($since, 1), ToolOutput::joined(...), $since[0])];
            }
        }

        foreach ($then->late ?? [] as $id => $late) {
            if (! isset($open[$id]) && ! isset($this->late[$id]) && ! isset($sent[$id]) && self::takes((string) $id, $kept)) {
                $sent[$id] = $late;
            }
        }

        for ($alike = 0; isset($kept[$alike], $history[$alike]) && $kept[$alike] == $history[$alike];) {
            $alike++;
        }

        $gone = array_slice($history, $alike);

        if ($refused) {
            $this->refused($sent, self::holdsWords($gone), $kept);
        } else {
            $this->putBack($sent);
        }

        $this->keepOnly($kept);
    }

    /**
     * Drops what waits for a call that these messages leave without a result though the history has one: a fork's caller
     * answers it anew.
     *
     * @param  list<array<array-key, mixed>>  $kept
     * @param  list<array<array-key, mixed>>  $history
     */
    public function answeredAnew(array $kept, array $history): void
    {
        $this->late = array_diff_key($this->late, array_diff_key(self::resultsIn($history), self::resultsIn($kept)));
    }

    /**
     * Goes on from messages the caller has edited: a call that still runs in them gets its outcome again when that is gone from
     * them. A result that is there still counts as sent, whatever is left of it, and an update they leave out stays out.
     *
     * @param  list<array<array-key, mixed>>  $edited
     * @param  list<array<array-key, mixed>>  $history  the messages until now
     */
    public function goOnFrom(array $edited, array $history): void
    {
        $open = self::openIn($edited);
        $had = self::resultsByCall($history);

        foreach ($open === [] ? [] : array_intersect_key(self::resultsByCall($edited), $open) as $id => $results) {
            $last = isset($had[$id]) ? $had[$id][count($had[$id]) - 1] : ['status' => 'running'];

            if (($last['status'] ?? null) !== 'running') {
                $this->putBack([$id => ['result' => $last]]);
            } elseif (isset($this->late[$id]) && ! $this->hasEnded((string) $id) && count($results) > count($had[$id] ?? []) && ToolOutput::endsWith($results[count($results) - 1], $this->late[$id]['result'])) {
                // the caller's copy has the update that waited
                unset($this->late[$id]);
            }
        }
    }

    /**
     * What `toArray()` of a thread keeps of it.
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return array{late?: array<string, array{result: array<string, mixed>, refused?: true}>, waiting_since?: int}
     */
    public function state(array $messages): array
    {
        $kept = clone $this;
        $kept->started = [];
        $kept->keepOnly($messages);

        return [...($kept->late === [] ? [] : ['late' => $kept->late]), ...($this->since === null ? [] : ['waiting_since' => $this->since])];
    }

    public static function restored(mixed $late, mixed $since): self
    {
        $calls = new self;
        $calls->since = is_int($since) ? $since : null;

        foreach (is_array($late) ? $late : [] as $id => $kept) {
            if (is_array($kept) && is_array($kept['result'] ?? null)) {
                $calls->late[(string) $id] = ['result' => array_combine(array_map(strval(...), array_keys($kept['result'])), $kept['result']), ...(($kept['refused'] ?? false) === true ? ['refused' => true] : [])];
            }
        }

        return $calls;
    }

    /**
     * The calls of the wait tool an assistant turn leaves to answer, none before its last `fallback` block, and whether they
     * are its only calls.
     *
     * @param  array<array-key, mixed>  $content
     * @param  list<array<array-key, mixed>>  $after  the messages after it
     * @return array{ids: list<string>, alone: bool}
     */
    public static function waitsOf(array $content, array $after): array
    {
        $ids = [];
        $alone = true;

        foreach ($content as $block) {
            $type = is_array($block) ? $block['type'] ?? null : null;

            if ($type === 'fallback') {
                [$ids, $alone] = [[], true];
            } elseif (is_array($block) && self::isWait($block)) {
                $ids[] = self::id($block, 'id');
            } elseif ($type === 'tool_use') {
                $alone = false;
            }
        }

        return ['ids' => array_values(array_diff($ids, array_map(strval(...), array_keys(self::resultsIn($after))))), 'alone' => $alone];
    }

    private function hasEnded(string $id): bool
    {
        return isset($this->late[$id]) && ($this->late[$id]['result']['status'] ?? null) !== 'running';
    }

    /**
     * Whether a call can take a later result: it runs, or it's one of the last turn's that has no result yet.
     *
     * @param  list<array<array-key, mixed>>  $messages
     */
    private static function takes(string $id, array $messages): bool
    {
        if (isset(self::openIn($messages)[$id])) {
            return true;
        }

        $answered = [];

        for ($index = count($messages) - 1; $index >= 0; $index--) {
            $content = is_array($messages[$index]['content'] ?? null) ? $messages[$index]['content'] : [];

            if (($messages[$index]['role'] ?? null) !== 'assistant') {
                $answered += self::resultsIn([$messages[$index]]);

                continue;
            }

            // every part of the last turn
            foreach ($content as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_use' && self::id($block, 'id') === $id) {
                    return ! self::isWait($block) && ! isset($answered[$id]);
                }
            }

            if ($index > 0 && ($messages[$index - 1]['role'] ?? null) !== 'assistant') {
                return false;
            }
        }

        return false;
    }

    /**
     * @param  array{result: array<string, mixed>, refused?: true}  $newer
     */
    private function put(string $id, array $newer): void
    {
        $older = $this->late[$id] ?? null;
        $this->late[$id] = $older === null ? $newer : [...$older, ...$newer, 'result' => ToolOutput::joined($older['result'], $newer['result'])];
    }

    /**
     * Each call's results, in order.
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return array<string, list<array<string, mixed>>>
     */
    private static function resultsByCall(array $messages): array
    {
        $results = [];

        foreach ($messages as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_result' && self::id($block, 'tool_use_id') !== '') {
                    $results[self::id($block, 'tool_use_id')][] = array_combine(array_map(strval(...), array_keys($block)), $block);
                }
            }
        }

        return $results;
    }

    /**
     * Where these messages hold the last result of each call: the message's index and the block's.
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return array<string, array{int, array-key}>
     */
    private static function resultsIn(array $messages): array
    {
        $places = [];

        foreach ($messages as $index => $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $key => $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_result' && self::id($block, 'tool_use_id') !== '') {
                    $places[self::id($block, 'tool_use_id')] = [$index, $key];
                }
            }
        }

        return $places;
    }

    /**
     * The messages with these results first: in the first message when it starts with results itself, whose last keeps its
     * cache breakpoint, else in one of their own. The API takes results before anything else, a thread in its request's first
     * message.
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @param  list<array<string, mixed>>  $results
     * @return array{messages: list<array<array-key, mixed>>, added: bool}
     */
    private static function withResults(array $messages, array $results): array
    {
        if ($results === []) {
            return ['messages' => $messages, 'added' => false];
        }

        $first = $messages[0] ?? [];
        $content = ($first['role'] ?? null) === 'user' && is_array($first['content'] ?? null) ? array_values($first['content']) : [];

        if (! is_array($content[0] ?? null) || ($content[0]['type'] ?? null) !== 'tool_result') {
            return ['messages' => [['role' => 'user', 'content' => $results], ...$messages], 'added' => true];
        }

        $messages[0] = [...$first, 'content' => [...$results, ...$content]];

        return ['messages' => $messages, 'added' => false];
    }

    /**
     * Whether a user says something in these messages, besides the results of calls.
     *
     * @param  list<array<array-key, mixed>>  $messages
     */
    public static function holdsWords(array $messages): bool
    {
        foreach ($messages as $message) {
            $content = $message['content'] ?? null;

            if (($message['role'] ?? null) === 'user' && (is_string($content) ? $content !== '' : array_filter(is_array($content) ? $content : [], fn (mixed $block): bool => ! is_array($block) || ($block['type'] ?? null) !== 'tool_result') !== [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $block
     */
    private static function id(array $block, string $key): string
    {
        return is_string($block[$key] ?? null) ? $block[$key] : '';
    }
}
