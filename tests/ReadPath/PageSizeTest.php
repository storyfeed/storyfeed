<?php

use Storyfeed\Facades\Storyfeed;
use Storyfeed\Sources\ArraySource;
use Workbench\App\Models\Delivery;
use Workbench\App\Models\User;

/*
 * Every read fetches one row past the page to learn whether another page
 * follows. The paginators pass a page through whole (it may carry moments),
 * so each read must drop that row itself: a page without moments holds
 * exactly the items its position in get() holds, never one more.
 */

beforeEach(function () {
    $sally = User::create(['name' => 'Sally', 'email' => 's@example.com']);

    // Five uploads Live folds into one group, between solo visits.
    foreach (range(9, 1) as $i) {
        $verb = in_array($i, [3, 4, 5, 6, 7], true) ? 'upload' : "visit-{$i}";
        Storyfeed::activity($verb, Delivery::create(['tracking_number' => "TN-{$i}"]))
            ->actor($sally)
            ->publishedAt(now()->subMinutes(10 * $i))
            ->publish();
    }
});

function pageSizeIds(iterable $items): array
{
    return collect($items)->map(fn ($item) => $item['id'])->all();
}

/** Each page's ids, forward and then back from the last page, against get()'s order. */
function assertPagesMatch(Closure $feed, array $all, int $perPage = 2): void
{
    $pages = [];
    $cursor = null;

    do {
        $page = $feed()->cursorPaginate($perPage, cursor: $cursor);
        expect(pageSizeIds($page->items()))->toBe(array_slice($all, count($pages) * $perPage, $perPage));
        $pages[] = $page;
        $cursor = $page->nextCursor();
    } while ($cursor !== null);

    expect(count($pages))->toBe((int) ceil(count($all) / $perPage));

    for ($n = count($pages) - 1; $n > 0; $n--) {
        $back = $feed()->cursorPaginate($perPage, cursor: $pages[$n]->previousCursor());
        expect(pageSizeIds($back->items()))->toBe(array_slice($all, ($n - 1) * $perPage, $perPage));
    }
}

it('never puts the lookahead row on a cursor page, forward or back', function (string $mode) {
    $feed = fn () => Storyfeed::feed()->{$mode}();
    $all = pageSizeIds($feed()->limit(100)->get());

    expect(count($all))->toBe($mode === 'log' ? 9 : 5);

    assertPagesMatch($feed, $all);
})->with(['log', 'live']);

it('never puts the lookahead row on a group members page', function () {
    $group = Storyfeed::feed()->live()->get()->firstWhere('kind', 'group');
    $all = pageSizeIds(Storyfeed::feed()->members($group['id'], 100)->items());

    expect($all)->toHaveCount(5);

    $first = Storyfeed::feed()->members($group['id'], 2);
    $second = Storyfeed::feed()->members($group['id'], 2, cursor: $first->nextCursor());

    expect(pageSizeIds($first->items()))->toBe(array_slice($all, 0, 2))
        ->and(pageSizeIds($second->items()))->toBe(array_slice($all, 2, 2));
});

it('never puts the lookahead item on a source page', function () {
    $source = new ArraySource(array_map(fn (int $i) => ['id' => "e{$i}", 'headline' => "Entry {$i}", 'published_at' => now()->subMinutes($i)], range(1, 5)));
    $feed = fn () => Storyfeed::feed()->source($source)->log();

    assertPagesMatch($feed, ['e1', 'e2', 'e3', 'e4', 'e5']);
});
