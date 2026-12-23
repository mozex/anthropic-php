<?php

declare(strict_types=1);

use Anthropic\Client;

/**
 * Reads the transporter inside a client built by the factory.
 */
function transporterOf(Client $client): object
{
    return (fn () => $this->transporter)->call($client);
}

/**
 * Reads the HTTP client inside a client built by the factory.
 */
function httpClientOf(Client $client): object
{
    return (fn () => $this->client)->call(transporterOf($client));
}

/**
 * Reads the headers a client built by the factory sends on every request.
 *
 * @return array<string, string>
 */
function headersOf(Client $client): array
{
    return (fn () => $this->headers->toArray())->call(transporterOf($client));
}

/**
 * Whether the value, or any array inside it, holds the text.
 */
function traceHolds(mixed $value, string $text): bool
{
    if (is_string($value)) {
        return str_contains($value, $text);
    }

    return is_array($value) && array_filter($value, fn (mixed $item): bool => traceHolds($item, $text)) !== [];
}
