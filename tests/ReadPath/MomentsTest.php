<?php

use Illuminate\Support\Carbon;
use Storyfeed\Contracts\MomentSource;
use Storyfeed\Exceptions\FeedMisconfigured;
use Storyfeed\Facades\Storyfeed;
use Storyfeed\Feed;
use Storyfeed\FeedBuilder;
use Storyfeed\Sources\Entry;
use Workbench\App\Models\User;

/*
 * Moments: unstored items merged into a stored feed's pages on every read.
 * The clock stands at 12:00; stored rows are published at the given times.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 12:00:00');
    $this->ines = User::create(['name' => 'Ines', 'email' => 'ines@example.com']);
});

afterEach(fn () => Carbon::setTestNow());

/** Stored rows at these times today, each its own verb so live() keeps them solo; returns uid by time. */
function momentHistory(User $actor, array $times): array
{
    $uids = [];

    foreach ($times as $i => $time) {
        $uids[$time] = Storyfeed::activity()->actor($actor)->action("act{$i}")->publishedAt("2026-12-15 {$time}")->publish()->uid;
    }

    return $uids;
}

function booking(string $id, string $at, array $extra = []): Entry
{
    return Entry::from(['id' => $id, 'headline' => "Booking {$id} starts soon", 'published_at' => "2026-12-15 {$at}", ...$extra]);
}

function momentIds(iterable $items): array
{
    return collect($items)->map(fn ($item) => $item['id'])->all();
}

it('interleaves moments with stored rows by anchor time, in log and live', function () {
    $rows = momentHistory($this->ines, ['11:00', '09:00']);
    $feed = fn () => Storyfeed::feed()->moments(fn () => [booking('b:10', '10:00'), booking('b:08', '08:00'), booking('b:1130', '11:30')]);

    $expected = ['b:1130', $rows['11:00'], 'b:10', $rows['09:00'], 'b:08'];

    expect(momentIds($feed()->log()->get()))->toBe($expected)
        ->and(momentIds($feed()->live()->get()))->toBe($expected);

    $node = $feed()->log()->get()->firstWhere('id', 'b:10');

    expect($node['kind'])->toBe('moment')
        ->and($node->isMoment())->toBeTrue()
        ->and($node['verb'])->toBeNull()
        ->and($node['headline_template'])->toBe('Booking b:10 starts soon')
        ->and($node['pinned'])->toBeFalse()
        ->and($node['pinned_until'])->toBeNull()
        // Stored nodes gain nothing.
        ->and($feed()->log()->get()->firstWhere('id', $rows['09:00'])->toArray())->not->toHaveKey('pinned');
});

it('pins moments above the first page, outside the limit, and only on the first page', function () {
    $rows = momentHistory($this->ines, ['11:00', '10:00', '09:00']);
    $feed = Storyfeed::feed()->log()->moments(fn () => [
        booking('soon', '12:10', ['pin_until' => '2026-12-15 12:25']),
        booking('desk', '07:00', ['pin_from' => '2026-12-15 11:00']),
        booking('later', '12:40', ['pin_from' => '2026-12-15 12:30']),
    ]);

    $first = $feed->cursorPaginate(2);

    expect(momentIds($first->items()))->toBe(['soon', 'desk', 'later', $rows['11:00'], $rows['10:00']])
        ->and($first->items()[0]['pinned'])->toBeTrue()
        ->and($first->items()[0]->pinnedUntil()->equalTo('2026-12-15 12:25'))->toBeTrue()
        ->and($first->items()[1]['pinned_until'])->toBeNull()
        ->and($first->items()[2]['pinned'])->toBeFalse();

    $second = $feed->cursorPaginate(2, cursor: $first->nextCursor());

    expect(momentIds($second->items()))->toBe([$rows['09:00']]);

    // Once its pin ends, a moment stands at its anchor; a pin with no end holds.
    Carbon::setTestNow('2026-12-15 12:30:00');

    $later = $feed->cursorPaginate(2)->items();

    expect(momentIds($later))->toBe(['desk', 'later', 'soon', $rows['11:00'], $rows['10:00']])
        ->and($later[2]['pinned'])->toBeFalse()
        ->and($later[1]['pinned'])->toBeTrue();
});

it('leaves out a moment outside its window', function () {
    $feed = fn () => Storyfeed::feed()->moments(fn () => [
        booking('due', '12:15', ['starts_at' => '2026-12-15 12:00', 'ends_at' => '2026-12-15 13:00']),
        booking('early', '12:30', ['starts_at' => '2026-12-15 12:15']),
        booking('over', '09:00', ['ends_at' => '2026-12-15 12:00']),
    ])->get();

    expect(momentIds($feed()))->toBe(['due']);

    Carbon::setTestNow('2026-12-15 12:15:00');

    expect(momentIds($feed()))->toBe(['early', 'due']);
});

it('puts every moment on exactly one page, forward, backward and numbered', function () {
    $rows = momentHistory($this->ines, ['11:00', '10:00', '09:00', '08:00', '07:00']);
    $moments = [booking('a', '11:30'), booking('b', '10:00'), booking('c', '09:30'), booking('d', '08:00'), booking('e', '06:00'), booking('f', '07:00')];
    $all = ['a', $rows['11:00'], 'b', $rows['10:00'], 'c', $rows['09:00'], 'd', $rows['08:00'], 'f', $rows['07:00'], 'e'];

    foreach (['log', 'live'] as $mode) {
        $feed = Storyfeed::feed()->{$mode}()->moments(fn () => $moments);

        $forward = [];
        $cursor = null;
        $pages = [];

        do {
            $page = $feed->cursorPaginate(2, cursor: $cursor);
            $pages[] = $page;
            $forward = [...$forward, ...momentIds($page->items())];
            $cursor = $page->nextCursor();
        } while ($cursor !== null);

        expect($forward)->toBe($all, $mode);

        // Back up from the last page: each page reads as it did forward.
        $back = [];
        $cursor = end($pages)->previousCursor();

        while ($cursor !== null) {
            $page = $feed->cursorPaginate(2, cursor: $cursor);
            $back = [...momentIds($page->items()), ...$back];
            $cursor = $page->previousCursor();
        }

        expect([...$back, ...momentIds(end($pages)->items())])->toBe($all, $mode);

        $numbered = [];

        foreach (range(1, 3) as $n) {
            $numbered = [...$numbered, ...momentIds($feed->simplePaginate(2, page: $n)->items())];
        }

        expect($numbered)->toBe($all, $mode);
    }
});

it('shows moments on a feed with nothing stored', function () {
    expect(momentIds(Storyfeed::feed()->moments(fn () => [booking('a', '09:00'), booking('b', '11:00')])->get()))->toBe(['b', 'a']);
});

it('calls sources with the page range clipped to the horizon, and not at all for older pages', function () {
    $rows = momentHistory($this->ines, ['11:00', '10:00']);
    Storyfeed::activity()->actor($this->ines)->action('old')->publishedAt('2026-12-14 09:00')->publish();
    Storyfeed::activity()->actor($this->ines)->action('older')->publishedAt('2026-12-14 08:00')->publish();

    $source = new class implements MomentSource
    {
        public array $calls = [];

        public function moments(Carbon $from, Carbon $until, Carbon $now): iterable
        {
            $this->calls[] = [$from->toDateTimeString(), $until->toDateTimeString(), $now->toDateTimeString()];

            return [Entry::make(id: 'yesterday')->headline('Left over')->publishedAt('2026-12-14 10:00')];
        }
    };
    $feed = Storyfeed::feed()->log()->moments($source);

    $pages = [$feed->cursorPaginate(1)];

    while (($cursor = end($pages)->nextCursor()) !== null) {
        $pages[] = $feed->cursorPaginate(1, cursor: $cursor);
    }

    expect($source->calls)->toBe([
        ['2026-12-15 11:00:00', '2026-12-16 00:00:00', '2026-12-15 12:00:00'],
        ['2026-12-15 10:00:00', '2026-12-15 11:00:00', '2026-12-15 12:00:00'],
        // The page from yesterday 09:00 to today 10:00 overlaps today; the next does not.
        ['2026-12-15 00:00:00', '2026-12-15 10:00:00', '2026-12-15 12:00:00'],
    ])
        ->and($pages)->toHaveCount(4)
        // A moment anchored before the horizon is left out.
        ->and(collect($pages)->flatMap(fn ($page) => momentIds($page->items())))->not->toContain('yesterday')
        ->and(momentIds($pages[1]->items()))->toBe([$rows['10:00']]);

    $source->calls = [];
    $feed->horizon('2026-12-15 10:30', '2026-12-15 13:00')->cursorPaginate(1, cursor: $pages[1]->nextCursor());

    expect($source->calls)->toBe([]);
});

it('reads history alone withoutMoments()', function () {
    $rows = momentHistory($this->ines, ['11:00']);
    $called = false;

    $items = Storyfeed::feed()->moments(function () use (&$called) {
        $called = true;

        return [booking('a', '11:30')];
    })->withoutMoments()->get();

    expect(momentIds($items))->toBe([$rows['11:00']])->and($called)->toBeFalse();
});

it('applies the verb filters to moments with a verb only', function () {
    $items = Storyfeed::feed()->only(['arrive'])->moments(fn () => [
        booking('bare', '11:00'),
        booking('arrived', '10:00', ['verb' => 'arrive', 'object' => ['type' => 'guest', 'label' => 'Guest Ana']]),
        booking('paged', '09:00', ['verb' => 'page', 'object' => ['type' => 'guest', 'label' => 'Guest Bo']]),
    ])->get();

    expect(momentIds($items))->toBe(['bare', 'arrived']);
});

it('refuses two moments with one id, and moments on a composed feed', function () {
    expect(fn () => Storyfeed::feed()->moments(fn () => [booking('a', '10:00')])->moments(fn () => [booking('a', '11:00')])->get())
        ->toThrow(InvalidArgumentException::class, 'Two moments have the id [a]');

    expect(fn () => Storyfeed::compose()->add(fn (Entry $entry) => $entry->headline('Hi'))->moments(fn () => [])->get())
        ->toThrow(FeedMisconfigured::class, 'cannot read moments()');

    expect(fn () => booking('a', '10:00', ['pin_from' => '2026-12-15 12:00', 'pin_until' => '2026-12-15 11:00']))
        ->toThrow(InvalidArgumentException::class, 'unpinned');
});

it('takes moments from a feed class definition', function () {
    $feed = new class extends Feed
    {
        public function define(FeedBuilder $feed): void
        {
            $feed->moments(fn (Carbon $from, Carbon $until, Carbon $now) => [
                Entry::make(id: 'shift:ends')->headline('Your shift ends soon')->publishedAt($now)->pinUntil($now->copy()->addMinutes(30)),
            ]);
        }
    };

    $items = $feed->build()->get();

    expect(momentIds($items))->toBe(['shift:ends'])
        ->and($items[0]->isPinned())->toBeTrue();
});
