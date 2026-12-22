<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\ValueObjects\ResourceUri;

test('an ID the API gives goes into the path as it is', function (string $id) {
    expect(ResourceUri::path('files', $id))->toBe("files/{$id}");
})->with(['file_011CNha8iCJcU1wXNR6q4V8w', 'msgbatch_013Zva2CMHLNnXjNJJKqJ2EF', 'claude-opus-5-6', '1759178010641129', 'latest', 'v1.2~x']);

test('an ID stays one segment whatever it holds', function () {
    expect(ResourceUri::path('organizations/workspaces', '../users/user_1?a=b#c d', 'members'))
        ->toBe('organizations/workspaces/..%2Fusers%2Fuser_1%3Fa%3Db%23c%20d/members')
        ->and(ResourceUri::retrieve('messages/batches', 'a/b', '/results')->toString())->toBe('messages/batches/a%2Fb/results')
        ->and(ResourceUri::modify('organizations/users', 'a/b')->toString())->toBe('organizations/users/a%2Fb')
        ->and(ResourceUri::retrieveContent('files', 'a/b')->toString())->toBe('files/a%2Fb/content')
        ->and(ResourceUri::cancel('messages/batches', 'a/b')->toString())->toBe('messages/batches/a%2Fb/cancel')
        ->and(ResourceUri::delete('files', 'a/b')->toString())->toBe('files/a%2Fb');
});

test('an ID that names another path throws', function (string $id) {
    expect(fn () => ResourceUri::path('organizations/users', $id))
        ->toThrow(InvalidArgumentException::class, "An ID can't be [{$id}]: the request would go to another endpoint than [organizations/users/...].");
})->with(['', '.', '..']);
