<?php

namespace Storyfeed\Sources;

use Closure;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Storyfeed\Contracts\MomentSource;
use Storyfeed\Models\Activity;
use Storyfeed\Support\Chronology;

/**
 * One page's moments, read from the feed's moment sources: each source
 * called once with the page's time range and now, its entries checked, and
 * those outside their window or refused by the feed's filters dropped.
 * Nothing is cached, and nothing is written.
 *
 * @internal
 */
final class MomentRead
{
    /**
     * @param  list<Closure|MomentSource>  $sources
     * @param  Closure(Activity): bool  $admits  the feed's filters, for a moment
     */
    public function __construct(
        protected array $sources,
        protected Closure $admits,
        protected Carbon $now,
    ) {}

    /**
     * The pinned moments in the order the sources gave them, and the rest
     * newest first, each with its anchor stamp, ties broken by moment id.
     *
     * @return array{list<Activity>, list<array{string, Activity}>}
     */
    public function read(Carbon $from, Carbon $until): array
    {
        $pinned = [];
        $anchored = [];
        $ids = [];
        $position = 0;

        foreach ($this->sources as $source) {
            $items = $source instanceof MomentSource
                ? $source->moments($from->copy(), $until->copy(), $this->now->copy())
                : $source($from->copy(), $until->copy(), $this->now->copy());

            if (! is_iterable($items)) {
                throw new InvalidArgumentException(sprintf('A moment source returns entries, %s given.', get_debug_type($items)));
            }

            foreach ($items as $item) {
                $entry = self::entry($item);
                $id = $entry->identity();

                // Cursors, polling and a renderer's morph all treat one id as one row.
                if (isset($ids[$id])) {
                    throw new InvalidArgumentException("Two moments have the id [{$id}]. Give each moment its own id(), such as \"booking:{\$booking->id}\".");
                }

                $ids[$id] = true;

                if (! $entry->currentAt($this->now)) {
                    continue;
                }

                $isPinned = $entry->pinnedAt($this->now);
                $activity = $entry->toActivity(++$position, $id);
                $activity->setAttribute(Entry::MOMENT, [
                    'pinned' => $isPinned,
                    'pinned_until' => $isPinned ? Chronology::iso($entry->pinUntil) : null,
                ]);

                if (! ($this->admits)($activity)) {
                    continue;
                }

                if ($isPinned) {
                    $pinned[] = $activity;

                    continue;
                }

                // A dateless moment is true now, so it stands at now.
                $anchor = ($entry->publishedAt ?? $this->now)->copy()->setTimezone((string) config('app.timezone', 'UTC'));
                $anchored[] = [Chronology::stamp($anchor), $id, $activity];
            }
        }

        usort($anchored, fn (array $a, array $b): int => strcmp($b[0], $a[0]) ?: strcmp($a[1], $b[1]));

        return [$pinned, array_map(fn (array $moment): array => [$moment[0], $moment[2]], $anchored)];
    }

    /** What a source returned, as an entry, checked: a source is app code. */
    protected static function entry(mixed $item): Entry
    {
        if (! is_array($item) && ! $item instanceof Entry) {
            throw new InvalidArgumentException(sprintf(
                'A moment must be an array or a %s, %s given.', Entry::class, get_debug_type($item),
            ));
        }

        $entry = Entry::from($item);

        if ($entry->objects !== []) {
            throw new InvalidArgumentException('A moment is one row, so it takes object(), not objects().');
        }

        return $entry;
    }
}
