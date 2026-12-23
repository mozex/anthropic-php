<?php

declare(strict_types=1);

namespace Anthropic\ValueObjects\Transporter;

use Anthropic\Contracts\Request;
use Anthropic\Enums\Transporter\ContentType;
use Anthropic\Enums\Transporter\Method;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Upload;
use BackedEnum;
use DateTimeInterface;
use Http\Discovery\Psr17Factory;
use Http\Message\MultipartStream\MultipartStreamBuilder;
use JsonException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use SensitiveParameter;
use stdClass;
use Stringable;
use Traversable;
use UnitEnum;

/**
 * @internal
 */
class Payload
{
    /**
     * Creates a new Request value object.
     *
     * @param  array<string, mixed>  $parameters
     * @param  list<string>  $betas
     */
    private function __construct(
        private readonly ContentType $contentType,
        private readonly Method $method,
        private readonly ResourceUri $uri,
        private readonly array $parameters = [],
        private readonly array $betas = [],
    ) {
        // ..
    }

    /**
     * Creates a new Payload value object from the given parameters.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function list(string $resource, array $parameters = []): self
    {
        [$parameters, $betas] = self::splitBetas($parameters);

        return new self(ContentType::JSON, Method::GET, ResourceUri::list($resource), $parameters, $betas);
    }

    /**
     * Creates a new Payload value object from the given parameters.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function retrieve(string $resource, string $id, string $suffix = '', array $parameters = []): self
    {
        [$parameters, $betas] = self::splitBetas($parameters);

        return new self(ContentType::JSON, Method::GET, ResourceUri::retrieve($resource, $id, $suffix), $parameters, $betas);
    }

    /**
     * Creates a new Payload value object from the given parameters.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function modify(string $resource, string $id, array $parameters = []): self
    {
        [$parameters, $betas] = self::splitBetas($parameters);

        return new self(ContentType::JSON, Method::POST, ResourceUri::modify($resource, $id), $parameters, $betas);
    }

    /**
     * Creates a new Payload value object from the given parameters.
     */
    public static function retrieveContent(string $resource, string $id): self
    {
        return new self(ContentType::JSON, Method::GET, ResourceUri::retrieveContent($resource, $id));
    }

    /**
     * Creates a new Payload value object from the given parameters.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function create(string $resource, array $parameters): self
    {
        [$parameters, $betas] = self::splitBetas($parameters);

        return new self(ContentType::JSON, Method::POST, ResourceUri::create($resource), $parameters, $betas);
    }

    /**
     * Creates a new Payload value object from the given parameters.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function upload(string $resource, array $parameters): self
    {
        [$parameters, $betas] = self::splitBetas($parameters);

        return new self(ContentType::MULTIPART, Method::POST, ResourceUri::upload($resource), $parameters, $betas);
    }

    /**
     * Creates a new Payload value object from the given parameters.
     */
    public static function cancel(string $resource, string $id): self
    {
        return new self(ContentType::JSON, Method::POST, ResourceUri::cancel($resource, $id));
    }

    /**
     * Creates a new Payload value object from the given parameters.
     */
    public static function delete(string $resource, string $id): self
    {
        return new self(ContentType::JSON, Method::DELETE, ResourceUri::delete($resource, $id));
    }

    /**
     * Creates a new Payload value object for any path: the parameters go in the query for GET and DELETE, and in a
     * JSON body for POST and PUT. A `betas` parameter becomes the request's `anthropic-beta` header, as elsewhere.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function raw(string $method, string $path, array $parameters = []): self
    {
        $httpMethod = Method::tryFrom(strtoupper(trim($method)));

        if ($httpMethod === null) {
            throw new InvalidArgumentException("The method [{$method}] isn't one of GET, POST, PUT or DELETE.");
        }

        [$parameters, $betas] = self::splitBetas($parameters);

        return new self(ContentType::JSON, $httpMethod, ResourceUri::raw($path), $parameters, $betas);
    }

    /**
     * Returns a new Payload with the given betas merged into this one.
     *
     * Resources use this to auto-inject the beta header they need (e.g. `files-api-2025-04-14`) while keeping any betas the user already passed via the `betas` parameter.
     *
     * @param  list<string>  $betas
     */
    public function withBetas(array $betas): self
    {
        return new self(
            $this->contentType,
            $this->method,
            $this->uri,
            $this->parameters,
            self::dedupeBetas([...$this->betas, ...$betas]),
        );
    }

    /**
     * Creates a new Psr 7 Request instance.
     */
    public function toRequest(BaseUri $baseUri, Headers $headers, QueryParams $queryParams): RequestInterface
    {
        $psr17Factory = new Psr17Factory;

        $body = null;

        $uri = $baseUri->toString().$this->uri->toString();

        $queryParams = $queryParams->toArray();
        if ($this->method === Method::GET || $this->method === Method::DELETE) {
            $queryParams = [...$queryParams, ...$this->parameters];
        }

        $query = self::buildQuery($queryParams);

        if ($query !== '') {
            // A raw request's path may carry a query of its own.
            $uri .= (str_contains($uri, '?') ? '&' : '?').$query;
        }

        $headers = $headers->withContentType($this->contentType);

        if ($this->method === Method::POST || $this->method === Method::PUT) {
            if ($this->contentType === ContentType::MULTIPART) {
                $streamBuilder = new MultipartStreamBuilder($psr17Factory);

                /** @var array<string, Upload|StreamInterface|resource|string|int|float|bool|array<int, Upload|string>|null> $parameters */
                $parameters = $this->parameters;

                foreach ($parameters as $key => $value) {
                    // a form has no null: a field left null is left out, as the API reads an optional one not sent
                    if ($value === null) {
                        continue;
                    }

                    if (is_int($value) || is_float($value) || is_bool($value)) {
                        $value = (string) $value;
                    }

                    // a list goes as `key[]` parts, one an upload each when it holds files (a skill's, with their paths)
                    $name = is_array($value) ? $key.'[]' : $key;

                    foreach (is_array($value) ? $value : [$value] as $part) {
                        // an upload goes with its own headers only: addResource() would guess a type from the stream's path
                        if ($part instanceof Upload) {
                            $streamBuilder->addData($part->stream, $part->headers($name));
                        } else {
                            $streamBuilder->addResource($name, $part);
                        }
                    }
                }

                $body = $streamBuilder->build();

                $headers = $headers->withContentType($this->contentType, '; boundary='.$streamBuilder->getBoundary());
            } else {
                $body = $psr17Factory->createStream(self::json($this->parameters));
            }
        }

        $request = $psr17Factory->createRequest($this->method->value, $uri);

        if ($body instanceof StreamInterface) {
            $request = $request->withBody($body);
        }

        foreach ($headers->toArray() as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($this->betas !== []) {
            $request = $request->withHeader('anthropic-beta', self::mergeBetaHeader($request->getHeaderLine('anthropic-beta'), $this->betas));
        }

        return $request;
    }

    /**
     * The parameters with each collection, at any depth, as the array it holds, and each object with public properties
     * as the map it is. A walk over pages does this first, since some collections can be read only once.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $parameters
     * @return array<TKey, mixed>
     */
    public static function withArrays(array $parameters): array
    {
        return array_map(self::plain(...), $parameters);
    }

    /**
     * @param  array<int, true>  $inside  the objects this value was found in, by their IDs
     */
    private static function plain(mixed $value, array $inside = []): mixed
    {
        if (is_object($value)) {
            $items = match (true) {
                $value instanceof Traversable => self::collected($value),
                // these have a text or a value of their own, which `queryValue()` gives
                $value instanceof DateTimeInterface, $value instanceof UnitEnum, $value instanceof Stringable => null,
                default => get_object_vars($value),
            };

            if ($items === null || ($items === [] && ! $value instanceof Traversable && ! $value instanceof stdClass)) {
                return $value;
            }

            $id = spl_object_id($value);

            // an object that holds itself is left out, as `http_build_query()` leaves it
            if (isset($inside[$id])) {
                return null;
            }

            [$value, $inside] = [$items, $inside + [$id => true]];
        }

        return is_array($value) ? array_map(fn (mixed $item): mixed => self::plain($item, $inside), $value) : $value;
    }

    /**
     * What a collection holds, under its own keys; one that repeats a number (two generators joined by `yield from`
     * count alike) goes on after the last.
     *
     * @param  Traversable<mixed, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function collected(Traversable $values): array
    {
        $items = [];

        foreach ($values as $key => $value) {
            is_string($key) || (is_int($key) && ! array_key_exists($key, $items)) ? $items[$key] = $value : $items[] = $value;
        }

        return $items;
    }

    /**
     * Builds the query string, sending a list as `key[]=` once per value, at any depth
     * (`tags[claude_project][cost_code][]=CC4410`): the API ignores the indexed `key[0]=` that `http_build_query()`
     * writes for one. A top-level list may carry the API reference's name for it, `roles[]`.
     *
     * @param  array<array-key, mixed>  $parameters
     */
    private static function buildQuery(array $parameters): string
    {
        $pairs = [];

        foreach (self::withArrays($parameters) as $key => $value) {
            array_push($pairs, ...self::queryPairs((string) $key, $value));
        }

        return implode('&', array_filter($pairs, fn (string $pair): bool => $pair !== ''));
    }

    /**
     * A parameter's `name=value` pairs. An array is a list when its keys count up from 0, or when they're numbers with
     * gaps, as `array_filter()` leaves them; inside another array, only when no value of such a one is an array itself (a
     * tag's key can be a number: `2026`). A list of maps in there keeps its indexes, which hold each map's fields together.
     *
     * @return list<string>
     */
    private static function queryPairs(string $name, mixed $value, bool $nested = false): array
    {
        if (! is_array($value)) {
            return [http_build_query([$name => self::queryValue($name, $value)])];
        }

        $holdsArrays = array_filter($value, is_array(...)) !== [];
        $isList = array_is_list($value) || (! ($nested && $holdsArrays) && array_filter(array_keys($value), is_string(...)) === []);
        $listName = ! $nested && str_ends_with($name, '[]') ? $name : $name.'[]';
        $pairs = [];

        foreach ($value as $key => $item) {
            array_push($pairs, ...self::queryPairs($isList && ! ($nested && $holdsArrays) ? $listName : "{$name}[{$key}]", $item, true));
        }

        return $pairs;
    }

    /**
     * A value as the query takes it: a boolean as `true` or `false` (`include_archived=false`), as the official SDKs
     * send it, where `http_build_query()` writes `1` or `0`; a date in RFC 3339, with its fraction of a second when it
     * has one, an enum's value and a `Stringable`'s text. PHP leaves any other object without public properties out of a
     * query, and a list whose filter went missing answers with everything, so such an object throws.
     */
    private static function queryValue(string $name, mixed $value): mixed
    {
        $value = match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof DateTimeInterface => $value->format((int) $value->format('u') === 0 ? DATE_RFC3339 : 'Y-m-d\TH:i:s.uP'),
            $value instanceof BackedEnum => $value->value,
            $value instanceof Stringable => (string) $value,
            default => $value,
        };

        if (is_object($value) && ($value instanceof UnitEnum || http_build_query([$name => $value]) === '')) {
            throw new InvalidArgumentException("The query parameter [{$name}] can't be sent as a ".get_debug_type($value).': pass its text or number.');
        }

        return $value;
    }

    /**
     * Splits out the `betas` parameter from the request body, turning it into a per-request header.
     *
     * @param  array<string, mixed>  $parameters
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function splitBetas(array $parameters): array
    {
        if (! isset($parameters['betas']) || ! is_array($parameters['betas'])) {
            return [$parameters, []];
        }

        /** @var array<array-key, mixed> $rawBetas */
        $rawBetas = $parameters['betas'];
        unset($parameters['betas']);

        $betas = [];
        foreach ($rawBetas as $beta) {
            if (is_string($beta) && trim($beta) !== '') {
                $betas[] = trim($beta);
            }
        }

        return [$parameters, self::dedupeBetas($betas)];
    }

    /**
     * Merges a comma-separated beta header string with additional betas, de-duplicating in order of appearance.
     *
     * @param  list<string>  $betas
     */
    private static function mergeBetaHeader(string $existing, array $betas): string
    {
        $existingList = [];
        if ($existing !== '') {
            foreach (explode(',', $existing) as $item) {
                $trimmed = trim($item);
                if ($trimmed !== '') {
                    $existingList[] = $trimmed;
                }
            }
        }

        return implode(',', self::dedupeBetas([...$existingList, ...$betas]));
    }

    /**
     * @param  list<string>  $betas
     * @return list<string>
     */
    private static function dedupeBetas(array $betas): array
    {
        return array_values(array_unique($betas));
    }

    /**
     * A request's parameters as a JSON object: no parameters is an empty one, since the API refuses a body that is a list
     * ("got list"). A float in `messages` stays one (`1.0`, never `1`), so a tool input goes back as Claude wrote it;
     * anywhere else a whole one goes out as an integer, which is all the API takes for `max_tokens` (PHP's `ceil()` gives
     * a float).
     *
     * @param  array<array-key, mixed>  $parameters
     *
     * @throws JsonException
     */
    public static function json(#[SensitiveParameter] array $parameters): string
    {
        if ($parameters === []) {
            return '{}';
        }

        if (! isset($parameters['messages'])) {
            return self::encode($parameters);
        }

        $fields = [];

        foreach ($parameters as $name => $value) {
            $fields[] = self::encode((string) $name).':'.self::encode($value, $name === 'messages' ? JSON_PRESERVE_ZERO_FRACTION : 0);
        }

        return '{'.implode(',', $fields).'}';
    }

    /**
     * A value as JSON. The exception is made here, since `json_encode()`'s own has the value among its trace's arguments,
     * and a body can hold a credential (a repository's token, an MCP server's).
     *
     * @throws JsonException
     */
    private static function encode(#[SensitiveParameter] mixed $value, int $flags = 0): string
    {
        $json = json_encode($value, $flags | JSON_UNESCAPED_UNICODE);

        return $json === false ? throw new JsonException(json_last_error_msg(), json_last_error()) : $json;
    }
}
