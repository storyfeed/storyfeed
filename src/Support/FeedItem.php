<?php

namespace Storyfeed\Support;

use ArrayAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\Support\Traits\Conditionable;
use Illuminate\Support\Traits\Dumpable;
use Illuminate\Support\Traits\Macroable;
use Illuminate\Support\Traits\Tappable;
use JsonSerializable;
use Storyfeed\Concerns\ReadsPayloadArray;
use Storyfeed\StoryfeedManager;

/**
 * One item of a feed page, an activity or a group, read fluently. `get()`
 * and the paginators yield them, so a Blade loop over the page reads
 * `{{ $item->headline() }}` and `$item->actor()->label()`.
 *
 * The Laravel analogue is `Illuminate\Support\Uri`: it wraps one value,
 * answers a named accessor per part, and hands structured parts back as
 * readers of their own (`headline()`, `actor()`, `children()`).
 *
 * A reader, never a writer. It wraps the item exactly as the payload has it
 * (docs/payload.md), reads it as array access too (`$item['verb']`), and
 * `toArray()` / JSON hand the same array back. Nothing here changes the
 * contract; a key the reader has no accessor for is still `get('key')`.
 *
 * @implements ArrayAccess<string, mixed>
 * @implements Arrayable<string, mixed>
 */
final class FeedItem implements Arrayable, ArrayAccess, JsonSerializable
{
    use Conditionable, Dumpable, Macroable, ReadsPayloadArray, Tappable;

    /**
     * @param  array<string, mixed>  $payload  an item of a feed page
     */
    public function __construct(protected array $payload) {}

    /**
     * Read an item of a feed page.
     *
     * @param  array<string, mixed>|FeedItem  $item
     */
    public static function of(array|FeedItem $item): self
    {
        return new self($item instanceof FeedItem ? $item->toArray() : $item);
    }

    /** `activity`, `group` or `moment`; null for malformed/incomplete input. */
    public function kind(): ?string
    {
        return $this->string('kind');
    }

    public function isActivity(): bool
    {
        return $this->kind() === 'activity';
    }

    public function isGroup(): bool
    {
        return $this->kind() === 'group';
    }

    /** Whether the item is a moment: unstored, true for the reader now. */
    public function isMoment(): bool
    {
        return $this->kind() === 'moment';
    }

    /** Whether the item is a moment pinned at the top of the first page. */
    public function isPinned(): bool
    {
        return $this->get('pinned') === true;
    }

    /** When a pinned moment stops being pinned; null when it is not pinned or has no end. */
    public function pinnedUntil(): ?CarbonImmutable
    {
        $at = $this->string('pinned_until');

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    /** The item's public id. */
    public function id(): ?string
    {
        return $this->string('id');
    }

    /** The verb, or null for incomplete input. */
    public function verb(): ?string
    {
        return $this->string('verb');
    }

    /** When it happened; for a group, its newest member. */
    public function publishedAt(): ?CarbonImmutable
    {
        $at = $this->string('published_at');

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    /** When what the activity describes began or begins, if it has a range. */
    public function startsAt(): ?CarbonImmutable
    {
        $at = $this->string('starts_at');

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    /** When what the activity describes ended or ends, if it has a range. */
    public function endsAt(): ?CarbonImmutable
    {
        $at = $this->string('ends_at');

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    /** The sentence, read from `headline_template` or `headline`. */
    public function headline(): Headline
    {
        return new Headline($this, $this->string('headline_template'), $this->string('headline'));
    }

    /**
     * The verb's own reading once the activity is redundant, or null when
     * it is not redundant or the verb declares none.
     */
    public function missingHeadline(): ?Headline
    {
        $template = $this->string('missing_headline_template');
        $text = $this->string('missing_headline');

        return $template === null && $text === null ? null : new Headline($this, $template, $text);
    }

    /** The verb's glyph token, such as `bi-truck`. */
    public function glyph(): ?string
    {
        return $this->string('glyph');
    }

    /**
     * The headline's literal values, name => text, as recorded with
     * `->bind()`. Draw each as plain text; never read tokens from it.
     *
     * @return array<string, string>
     */
    public function bindings(): array
    {
        $bindings = $this->get('bindings');

        return is_array($bindings)
            ? array_filter($bindings, fn (mixed $value, mixed $name): bool => is_string($name) && is_string($value), ARRAY_FILTER_USE_BOTH)
            : [];
    }

    /** The glyph's intent, your app's word, such as `success`. */
    public function intent(): ?string
    {
        return $this->string('glyph_intent');
    }

    /** Which fact the row leads with on the rail: `actor`, `activity`, or null for the feed's own. */
    public function rail(): ?string
    {
        return $this->string('rail');
    }

    public function actor(): ?Entity
    {
        return $this->entity('actor');
    }

    public function object(): ?Entity
    {
        return $this->entity('object');
    }

    public function target(): ?Entity
    {
        return $this->entity('target');
    }

    public function context(): ?Entity
    {
        return $this->entity('context');
    }

    public function origin(): ?Entity
    {
        return $this->entity('origin');
    }

    public function result(): ?Entity
    {
        return $this->entity('result');
    }

    public function instrument(): ?Entity
    {
        return $this->entity('instrument');
    }

    public function location(): ?Entity
    {
        return $this->entity('location');
    }

    public function generator(): ?Entity
    {
        return $this->entity('generator');
    }

    /**
     * The entity in one role. On a group it is set only when the group's
     * axis pins the role; otherwise read the plural (`actors()`).
     */
    public function entity(string $role): ?Entity
    {
        $role = self::singular($role);
        $entity = $this->payload[$role] ?? null;

        return is_array($entity) ? new Entity($entity, $role) : null;
    }

    /** @return Collection<int, Entity> */
    public function actors(): Collection
    {
        return $this->entities('actor');
    }

    /** @return Collection<int, Entity> */
    public function objects(): Collection
    {
        return $this->entities('object');
    }

    /** @return Collection<int, Entity> */
    public function targets(): Collection
    {
        return $this->entities('target');
    }

    /** @return Collection<int, Entity> */
    public function contexts(): Collection
    {
        return $this->entities('context');
    }

    /** @return Collection<int, Entity> */
    public function origins(): Collection
    {
        return $this->entities('origin');
    }

    /** @return Collection<int, Entity> */
    public function results(): Collection
    {
        return $this->entities('result');
    }

    /** @return Collection<int, Entity> */
    public function instruments(): Collection
    {
        return $this->entities('instrument');
    }

    /** @return Collection<int, Entity> */
    public function locations(): Collection
    {
        return $this->entities('location');
    }

    /** @return Collection<int, Entity> */
    public function generators(): Collection
    {
        return $this->entities('generator');
    }

    /**
     * The entities in one role. A group's are its `sample`, up to a few of
     * `distinct()`; an activity's is its one entity, or none.
     *
     * @return Collection<int, Entity>
     */
    public function entities(string $role): Collection
    {
        $role = self::singular($role);

        if (! array_key_exists('sample', $this->payload)) {
            return collect([$this->entity($role)])->filter()->values();
        }

        $sample = $this->payload['sample'][$role.'s'] ?? [];

        return collect(is_array($sample) ? $sample : [])
            ->filter(fn (mixed $value): bool => is_array($value))
            ->map(fn (array $entity): Entity => new Entity($entity, $role))
            ->values();
    }

    /**
     * How many distinct entities hold a role: a group's true total, of
     * which `entities()` names a few. An activity's is 1 or 0.
     */
    public function distinct(string $role): int
    {
        $role = self::singular($role);

        if (! array_key_exists('distinct', $this->payload)) {
            return $this->entity($role) === null ? 0 : 1;
        }

        $count = $this->payload['distinct'][$role.'s'] ?? 0;

        return is_int($count) ? $count : 0;
    }

    /**
     * The activity-level data, read through the verb's Eloquent casts.
     *
     * @return Fluent<string, mixed>
     */
    public function data(): Fluent
    {
        $data = is_array($this->payload['data'] ?? null) ? $this->payload['data'] : [];
        $verb = $this->verb();

        if ($data === [] || $verb === null) {
            return new Fluent($data);
        }

        $object = $this->object();
        $casts = app(StoryfeedManager::class)->dataCasts($object?->formerType() ?? $object?->type(), $verb);

        foreach (array_intersect_key($casts, $data) as $key => $cast) {
            $data[$key] = DataCasts::get($this->payload['data'], $casts, $key);
        }

        return new Fluent($data);
    }

    /**
     * The roles holding a tombstone, in role order.
     *
     * @return list<string>
     */
    public function tombstoned(): array
    {
        return array_values(array_filter((array) ($this->payload['tombstoned'] ?? []), is_string(...)));
    }

    /** Whether what the activity is about has since been deleted. */
    public function isRedundant(): bool
    {
        return ($this->payload['redundant'] ?? false) === true;
    }

    /** How many activities: a group's members, and 1 for an activity. */
    public function count(): int
    {
        $count = $this->payload['count'] ?? 1;

        return is_int($count) ? $count : 1;
    }

    /**
     * A group's member activities, newest first; possibly fewer than `count()`.
     *
     * @return Collection<int, FeedItem>
     */
    public function children(): Collection
    {
        return $this->items('children');
    }

    /** Whether the group has more members than `children()` holds. */
    public function childrenTruncated(): bool
    {
        return ($this->payload['children_truncated'] ?? false) === true;
    }

    /** A group's winning axis: `repeat`, `actors`, `targets`, `object`, `composite`, … */
    public function axis(): ?string
    {
        return $this->string('axis');
    }

    /** @return Collection<int, FeedItem> */
    protected function items(string $key): Collection
    {
        return collect(is_array($this->payload[$key] ?? null) ? $this->payload[$key] : [])
            ->filter(fn (mixed $value): bool => is_array($value))
            ->map(fn (array $item): FeedItem => new self($item))
            ->values();
    }

    protected function string(string $key): ?string
    {
        $value = $this->payload[$key] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /** `actors` → `actor`; a singular role unchanged. */
    protected static function singular(string $role): string
    {
        $singular = str_ends_with($role, 's') ? substr($role, 0, -1) : $role;

        return in_array($singular, ActivityRoles::PAYLOAD, true) ? $singular : $role;
    }
}
