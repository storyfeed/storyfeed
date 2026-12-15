<?php

namespace Storyfeed\Contracts;

use Illuminate\Support\Carbon;
use Storyfeed\Sources\Entry;

/**
 * Where a feed's moments come from: items true for the reader now, such as
 * a booking starting soon, rebuilt from the app's own records on every read
 * and never stored. Added with `FeedBuilder::moments()`, which also takes a
 * closure with the same arguments.
 *
 * Core calls it once per page whose time range overlaps the feed's
 * `horizon()`, with that range clipped to the horizon, and keeps what it
 * returns only when it belongs on the page. Return every moment anchored
 * (`publishedAt()`) between `$from` and `$until`, plus every moment pinned
 * at `$now`, wherever its anchor is. Returning more is safe; core drops the
 * rest. Nothing is cached: a source that calls a slow API caches inside
 * itself.
 */
interface MomentSource
{
    /**
     * @return iterable<Entry|array<string, mixed>>
     */
    public function moments(Carbon $from, Carbon $until, Carbon $now): iterable;
}
