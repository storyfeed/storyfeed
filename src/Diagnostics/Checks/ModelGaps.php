<?php

namespace Storyfeed\Diagnostics\Checks;

use Illuminate\Support\Collection;
use Storyfeed\Contracts\FeedBody;
use Storyfeed\Diagnostics\Finding;
use Storyfeed\Models\Activity;
use Storyfeed\Payload\GroupSlice;
use Storyfeed\Payload\NodePresenter;
use Storyfeed\StoryfeedManager;
use Storyfeed\Support\ActivityRoles;
use Throwable;

/**
 * Model gaps: facts a row needs that the app never stored where it owns
 * them. Storyfeed broadcasts what the app records; it never becomes the
 * record (guide rule 13).
 *
 * `gaps.data_only`: a key in an activity's `data()` that no headline and no
 * body shows. A key is shown when the row reads differently without it (a
 * headline closure reads it), or when its value is a body a renderer draws.
 * Read from the newest rows, as `body` reads them. Keys named `id` or ending
 * in `_id` are left out: an id the renderer reads to build a link or scope a
 * feed tells no reader anything new.
 *
 * `gaps.change_unrecorded`: a recorded row of a verb that declared
 * `recordsChange()` with an empty result role. The row can't show what
 * changed until the app records the change.
 */
class ModelGaps extends Check
{
    /** Rows read, newest first, as `body` reads them. */
    protected const SAMPLE = 200;

    /** The node fields a data key can change by being shown. */
    protected const SHOWN = ['headline_template', 'headline', 'bindings', 'missing_headline_template', 'missing_headline'];

    public function name(): string
    {
        return 'gaps';
    }

    public function run(StoryfeedManager $storyfeed): iterable
    {
        if (! $this->hasTable('activities')) {
            return;
        }

        yield from $this->dataOnly();
        yield from $this->changesUnrecorded($storyfeed);
    }

    /** @return iterable<Finding> */
    protected function dataOnly(): iterable
    {
        $rows = $this->activities()
            ->whereNotNull('data')
            ->orderByDesc('published_at')
            ->limit(self::SAMPLE)
            ->with(ActivityRoles::cachedRelations())
            ->get();

        /** @var array<string, array{keys: array<string, true>, shown: array<string, true>, rows: int}> $pairs */
        $pairs = [];
        $presenter = app(NodePresenter::class);

        foreach ($rows as $activity) {
            $data = $activity->data;

            if (! is_array($data) || $data === []) {
                continue;
            }

            $pair = ($activity->object_type ?? '(no object)').'.'.$activity->verb;
            $pairs[$pair] ??= ['keys' => [], 'shown' => [], 'rows' => 0];
            $pairs[$pair]['rows']++;
            $baseline = null;

            foreach ($data as $key => $value) {
                $key = (string) $key;

                if ($key === 'id' || str_ends_with($key, '_id') || isset($pairs[$pair]['shown'][$key])) {
                    continue;
                }

                $pairs[$pair]['keys'][$key] = true;

                if ((is_array($value) && array_key_exists(FeedBody::KEY, $value))
                    || $this->shown($presenter, $activity, $key, $baseline ??= $this->rendered($presenter, $activity))) {
                    $pairs[$pair]['shown'][$key] = true;
                }
            }
        }

        $capped = $rows->count() >= self::SAMPLE
            ? ' Read from the '.self::SAMPLE.' most recent rows with data, so this is what is arriving, not a total.'
            : '';

        ksort($pairs);

        foreach ($pairs as $pair => $entry) {
            $keys = array_keys(array_diff_key($entry['keys'], $entry['shown']));

            if ($keys === []) {
                continue;
            }

            sort($keys);
            $list = implode(', ', array_map(fn (string $key) => "`{$key}`", $keys));
            $one = count($keys) === 1;

            yield Finding::warning(
                'gaps.data_only',
                "`{$pair}` stores {$list} only on the activity: no headline or body shows ".($one ? 'it' : 'them')
                .', so '.($one ? 'it reaches' : 'they reach').' every reader of the payload and '.($one ? 'helps' : 'help').' none. '
                .'Store '.($one ? 'it' : 'each').' on a record the app owns and feature that record, whose body shows '
                .($one ? 'it' : 'them').', or drop '.($one ? 'it' : 'them').' from `data()`. Keys named `id` or ending in `_id` '
                .'are left out, as ids read to build a link or scope a feed.'.$capped,
                ['pair' => $pair, 'keys' => implode(', ', $keys), 'rows' => $entry['rows']],
            );
        }
    }

    /**
     * Whether the row reads differently without the key: a headline closure
     * read it. A row that can't render without it shows it too.
     *
     * @param  array<string, mixed>  $baseline
     */
    protected function shown(NodePresenter $presenter, Activity $activity, string $key, array $baseline): bool
    {
        $without = clone $activity;
        $data = $activity->data;
        unset($data[$key]);
        $without->setAttribute('data', $data === [] ? null : $data);

        try {
            return $this->rendered($presenter, $without) !== $baseline;
        } catch (Throwable) {
            return true;
        }
    }

    /** @return array<string, mixed> */
    protected function rendered(NodePresenter $presenter, Activity $activity): array
    {
        $node = $presenter->forPage(Collection::make([GroupSlice::solo($activity)]))->activityNode($activity);

        return array_intersect_key($node, array_flip(self::SHOWN));
    }

    /** @return iterable<Finding> */
    protected function changesUnrecorded(StoryfeedManager $storyfeed): iterable
    {
        if (! in_array(true, $storyfeed->storyRecordsChange(), true)) {
            return;
        }

        $query = $this->activities()->toBase();
        $type = $this->objectTypeOf($query);

        $rows = $query
            ->whereNull($this->activities()->getModel()->getTable().'.result_type')
            ->selectRaw("{$type} as type, verb, count(*) as total")
            ->groupByRaw("{$type}, verb")
            ->get();

        foreach ($rows as $row) {
            $objectType = $row->type === null ? null : (string) $row->type;
            $verb = (string) $row->verb;

            if (! $storyfeed->recordsChange($objectType, $verb)) {
                continue;
            }

            $total = (int) $row->total;
            $pair = ($objectType ?? '(no object)').'.'.$verb;
            $featured = $storyfeed->featured($objectType, $verb) ?? 'object';

            $instead = match ($featured) {
                '' => 'They feature no role, so they draw no body.',
                'result' => 'They feature the result, which is empty, so they draw no body.',
                default => "They feature the {$featured} instead, whose body is the record as it is now, not the change.",
            };

            yield Finding::warning(
                'gaps.change_unrecorded',
                "{$total} ".str('activity')->plural($total)." of `{$pair}` ".($total === 1 ? 'has' : 'have')
                .' an empty result, but the verb declares `recordsChange()`. '.($total === 1 ? 'That row' : 'Those rows')
                ." can't show what changed until the app records the change (a `Reschedule`, a `Transition`) and passes it "
                ."with `->resulting(\$change)`. {$instead}",
                ['pair' => $pair, 'activities' => $total, 'featured' => $featured === '' ? 'none' : $featured],
            );
        }
    }
}
