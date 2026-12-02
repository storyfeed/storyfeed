<?php

use Storyfeed\Facades\Storyfeed;
use Workbench\App\Models\Delivery;
use Workbench\App\Models\User;

/*
 * Payload v1 as shared fixtures: each scenario's page is compared with a JSON
 * file in tests/Fixtures/payload-v1, which any renderer or port can read as
 * the expected shape. Values that differ per run (ids, times, tokens,
 * cursors) are replaced with placeholders before comparing.
 * Regenerate with STORYFEED_WRITE_FIXTURES=1 only for an additive change.
 */

function payloadV1Normalise(mixed $value, ?string $key = null): mixed
{
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = payloadV1Normalise($v, is_string($k) ? $k : $key);
        }

        return $out;
    }

    if ($value === null || ! is_scalar($value) || $key === null) {
        return $value;
    }

    return match (true) {
        in_array($key, ['id', 'key', 'sync_token', 'next_cursor', 'prev_cursor', 'cursor', 'anchor', 'hash', 'entity_ref', 'media_ref'], true),
        str_ends_with($key, '_id'), str_ends_with($key, '_hash') => '<'.$key.'>',
        str_ends_with($key, '_at'), $key === 'time', $key === 'datetime' => '<time>',
        is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $value) === 1 => '<time>',
        default => $value,
    };
}

function payloadV1Assert(string $name, array $payload): void
{
    $file = __DIR__.'/../Fixtures/payload-v1/'.$name.'.json';
    $actual = payloadV1Normalise($payload);

    if (getenv('STORYFEED_WRITE_FIXTURES')) {
        file_put_contents($file, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    // Key order inside an object isn't contract: MySQL returns JSON columns with sorted keys.
    expect(payloadV1SortKeys($actual))->toBe(payloadV1SortKeys(json_decode((string) file_get_contents($file), true)));
}

function payloadV1SortKeys(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map(payloadV1SortKeys(...), $value);

    if (! array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

it('matches the single activity fixture', function () {
    Storyfeed::activity('create', Delivery::create(['tracking_number' => 'TN-1']))->publish();

    payloadV1Assert('single-activity', Storyfeed::feed()->cursorPaginate()->toArray());
});

it('matches the anonymous activity fixture', function () {
    Storyfeed::activity()->verb('ping')->publish();

    payloadV1Assert('anonymous-activity', Storyfeed::feed()->cursorPaginate()->toArray());
});

it('matches the actor activity fixture', function () {
    $sally = User::create(['name' => 'Sally', 'email' => 'sally@example.com']);
    Storyfeed::activity()->actor($sally)->verb('confirm', Delivery::create(['tracking_number' => 'TN-1']))->publish();

    payloadV1Assert('actor-activity', Storyfeed::feed()->cursorPaginate()->toArray());
});

it('matches the repeat group fixture', function () {
    $sally = User::create(['name' => 'Sally', 'email' => 'sally@example.com']);
    foreach (range(1, 3) as $i) {
        Storyfeed::activity()->actor($sally)->verb('upload', Delivery::create(['tracking_number' => "TN-{$i}"]))->publish();
    }

    payloadV1Assert('repeat-group', Storyfeed::feed()->cursorPaginate()->toArray());
});

it('matches the party actor fixture', function () {
    Storyfeed::parties(['Stripe']);
    Storyfeed::activity()->actor(Storyfeed::party('Stripe'))->verb('ping')->publish();

    payloadV1Assert('party-actor', Storyfeed::feed()->cursorPaginate()->toArray());
});
