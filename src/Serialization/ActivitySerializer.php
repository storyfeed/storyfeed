<?php

namespace Storyfeed\Serialization;

use Closure;
use Illuminate\Support\Collection;
use Storyfeed\ActivityStreams\ActivityType;
use Storyfeed\ActivityStreams\Context;
use Storyfeed\ActivityStreams\CoreType;
use Storyfeed\ActivityStreams\ObjectType;
use Storyfeed\ActivityStreams\Property;
use Storyfeed\FeedContext;
use Storyfeed\FeedHeadline;
use Storyfeed\FeedImage;
use Storyfeed\FeedResource;
use Storyfeed\Models\Activity;
use Storyfeed\Models\FeedTombstone;
use Storyfeed\Models\Grouping;
use Storyfeed\Models\Snapshot;
use Storyfeed\Sources\Entry;
use Storyfeed\StoryfeedManager;
use Storyfeed\Support\ActivityContextFactory;
use Storyfeed\Support\ActivityRoles;
use Storyfeed\Support\Bindings;
use Storyfeed\Support\Chronology;
use Storyfeed\Support\LinkResolver;
use Storyfeed\Support\ModelHydrator;
use Throwable;

/**
 * Serializes an Activity as an AS2.0 JSON-LD document
 * (docs/activity-streams.md). Storage stays Laravel-native; conformance
 * lives entirely here, at the boundary.
 *
 * Reader::activity() faithfully recovers a defined subset: `uid` from `id`,
 * `verb` from `sf:verb`, the emitted `type`, and `published_at` from
 * `published` at whole-second precision, and `starts_at` / `ends_at` from
 * `startTime` / `endTime` the same way (`duration` is derived from the two, so
 * it is not read back). Serialized `actor`, `object`,
 * `target`, `context`, `origin`, `result`, `instrument`, `location` and
 * `generator` pass through
 * unchanged, with absent roles returned as null. Top-level `summary` and
 * `replies` are dropped; this is not whole-document or storage reconstruction.
 *
 * Rules that keep the documents spec-valid:
 *  - The AS2 `type` is DERIVED from the verb registry, never stored; the
 *    app verb always rides along as `sf:verb`; foreign consumers degrade
 *    to the mapped (or base) type.
 *  - A verb mapped to an intransitive type (Arrive/Travel/Question) on an
 *    activity that carries an object emits base `Activity` and KEEPS the
 *    object — degrade, never drop.
 *  - Entities embed from snapshots; entities without snapshots serialize
 *    as bare references. Presentation extras (glyph, glyph_intent, rail,
 *    component, templates) never appear — they are meaningless to a
 *    federation peer, and AS2 has no term for a glyph's intent. The
 *    SENTENCE the template produces is not an extra: it is AS2's own
 *    `summary`, and travels flattened (see summary()).
 */
class ActivitySerializer
{
    /**
     * Was a hand-copied duplicate of Context::DEFAULT — which nothing used,
     * so the two could have drifted silently. One source now.
     */
    public const CONTEXT = Context::DEFAULT;

    public function __construct(
        protected StoryfeedManager $storyfeed,
    ) {}

    /**
     * @param  LinkResolver|null  $links  the scope a throwing resolver is
     *                                    reported once within — one document
     *                                    unless a caller passes its own
     * @return array<string, mixed>
     */
    public function activity(Activity $activity, bool $root = true, ?LinkResolver $links = null): array
    {
        $document = $root ? ['@context' => self::CONTEXT] : [];

        // THE SCOPE IS THE DOCUMENT, AND IT IS AN ARGUMENT (issue #9). A
        // resolver that throws for its whole class is reported once here
        // rather than once per role, and CollectionSerializer passes one
        // scope across the page of documents it builds — a page of a
        // hundred activities about one broken class writes one report, not
        // four hundred. It is threaded rather than held on `$this` because
        // this serializer is resolved from the container: a memo stored on
        // a singleton would outlive the document that filled it and silence
        // the next one, which is a different bug from the one being fixed.
        $links ??= new LinkResolver;

        return [
            ...$document,
            'id' => $this->iri($activity),
            'type' => $this->type($activity),
            'sf:verb' => $activity->verb,
            ...array_filter([
                Property::Summary->value => $this->summary($activity),
                ...$this->roles($activity, $links),
            ], fn (mixed $value) => $value !== null),
            'published' => $activity->published_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            ...$this->timeRange($activity),
        ];
    }

    /**
     * AS2's `startTime` and `endTime`, each only when recorded, and
     * `duration` only when both are: a range open at one end has no length.
     *
     * The duration is days and time (`P20DT4H30M`), never months or years,
     * whose length depends on the calendar: xsd:duration allows both, and
     * only one reading of `P1M` survives a peer that does not know where the
     * month began.
     *
     * @return array<string, string>
     */
    private function timeRange(Activity $activity): array
    {
        $starts = $activity->starts_at?->utc()->startOfSecond();
        $ends = $activity->ends_at?->utc()->startOfSecond();

        return array_filter([
            Property::StartTime->value => $starts?->format('Y-m-d\TH:i:s\Z'),
            Property::EndTime->value => $ends?->format('Y-m-d\TH:i:s\Z'),
            Property::Duration->value => $starts !== null && $ends !== null
                ? self::duration((int) $starts->diffInSeconds($ends, true))
                : null,
        ], fn (?string $value) => $value !== null);
    }

    /** Whole seconds as an xsd:duration in days and time: `PT0S`, `P1DT2H`. */
    private static function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $time = array_filter([
            'H' => intdiv($seconds % 86400, 3600),
            'M' => intdiv($seconds % 3600, 60),
            'S' => $seconds % 60,
        ]);

        if ($days === 0 && $time === []) {
            return 'PT0S';
        }

        $spec = 'P'.($days > 0 ? $days.'D' : '');

        if ($time !== []) {
            $spec .= 'T';
            foreach ($time as $unit => $value) {
                $spec .= $value.$unit;
            }
        }

        return $spec;
    }

    /** @return array<string, array<string, mixed>|null> */
    private function roles(Activity $activity, LinkResolver $links): array
    {
        $roles = [];
        foreach (ActivityRoles::STORED as $role) {
            $roles[$role] = $role === 'object'
                ? $this->collectionObject($activity, $links)
                    ?? $this->entity($activity->object_type, $activity->cachedObject, $links, id: $activity->object_id)
                : $this->entity($activity->{$role.'_type'}, $activity->{'cached'.ucfirst($role)}, $links, actor: $role === 'actor', id: $activity->{$role.'_id'});
        }

        return $roles;
    }

    /**
     * The activity as a sentence — AS2's `summary`, "a natural language
     * summarization of the object encoded as HTML", which core §4.1.1 wants
     * as the fallback text a generic client shows. The spec's own first two
     * examples are activities carrying `"summary": "Martin created an
     * image"`: exactly what the grammar produces, and until 2026-09-07
     * exactly what this document withheld. A document with `actor`, `object`
     * and `target` and no `summary` is spec-valid and reads as nothing.
     *
     * THE TOKEN GRAMMAR STAYS, AND THIS IS A FLATTENING OF IT. `summary` is
     * a flat HTML string with no way to link an entity inside it, which is
     * the reason the payload carries a template and not a sentence: roles
     * are linkable, translatable and pluralisable per node there, and none
     * of that survives here. So the payload keeps the template and the peer
     * gets the sentence; nothing in the payload changed to emit this.
     *
     * The labels are substituted server-side, at the boundary, from the same
     * snapshots the document embeds — no renderer exists in core and none is
     * introduced; this is a regex. Where the grammar entry is a closure the
     * rendered headline is what exists and is what travels.
     *
     * ABSENT, NEVER PARTIAL. A `summary` reads as complete to a peer, and
     * ":actor confirmed Delivery #1042" would be presented as prose. So a
     * token that cannot be filled — a role the row does not carry, an
     * anonymous actor, a snapshot that has not landed, a plural or invented
     * token in a singular template — withholds the key entirely: the
     * document is then exactly what it was before this method existed. The
     * payload's answer to the same gap is different, and right there: its
     * renderer turns a null-labelled role into a neutral placeholder, and it
     * has a locale to do it in. This document has neither.
     *
     * ONE LANGUAGE, THE AUTHOR'S. Templates are emitted raw by contract
     * (Story::headline(): "i18n belongs in the renderer"), so core holds one
     * spelling of each sentence and no translated variants — there is
     * nothing to put in a `summaryMap`, and minting one from a single
     * string would assert a language the package cannot know. A consumer
     * that registers translated grammar gets a translated `summary`.
     *
     * ENCODED AS HTML, as the term's definition says. Templates are plain
     * strings and labels are user data, so the finished sentence is escaped
     * once, whole: a label of `<b>` reaches the peer as `&lt;b&gt;`, and an
     * author's `&` becomes `&amp;`, which is the correct spelling of a plain
     * sentence in HTML.
     */
    protected function summary(Activity $activity): ?string
    {
        // The same entry the payload presenter picks: the actorless ladder
        // first for a row with no actor, then the grammar ladder.
        // A tombstoned object answers with the deleted model's alias, as
        // the presenter's does, so `order.place` keeps its sentence.
        $type = $activity->object_type === FeedTombstone::MORPH_ALIAS && $activity->object_id !== null
            ? ($this->tombstone($activity->object_id)?->formerType() ?? $activity->object_type)
            : $activity->object_type;

        $entry = $activity->actor_type === null && $activity->actor_id === null
            ? $this->storyfeed->actorlessTemplate($type, $activity->verb)
            : null;
        $entry ??= $this->storyfeed->template($type, $activity->verb);

        if ($entry === null) {
            return null;
        }

        // Stored bindings, then a closure's render-time ones, which win.
        $bindings = Bindings::of($activity);

        if ($entry instanceof Closure) {
            try {
                $result = $entry(ActivityContextFactory::make($activity, type: $type));
                $bindings = $result instanceof FeedHeadline ? [...$bindings, ...$result->bindings()] : $bindings;
                $entry = $result instanceof FeedHeadline ? $result->toTemplate() : (string) $result;
            } catch (Throwable $e) {
                // Same posture as the payload presenter: an authoring bug is
                // reported, never a broken document.
                report($e);

                return null;
            }

            // Finished text; a result naming a role token is a template and
            // is interpolated below, like the payload's headline_template.
            if (! FeedHeadline::hasRoleTokens($entry)) {
                $entry = Bindings::fill($entry, $bindings);

                return $entry === '' ? null : e($entry);
            }
        }

        $entry = FeedHeadline::resolveSegments($entry, fn (string $role): bool => $activity->{"{$role}_type"} !== null);

        // Bound values first: a binding name never names a role, so the two
        // cannot collide, and both are filled in the same single pass.
        $labels = $bindings;
        foreach (ActivityRoles::PAYLOAD as $role) {
            $labels[$role] = $activity->{'cached'.ucfirst($role)}?->label;
        }

        $complete = true;

        // One pass over the template, never over its output: a label is
        // never re-scanned, so "Re:actor" in a delivery's name cannot be
        // taken for a token. `[a-z]+` is greedy on purpose — `:actors` is
        // not `:actor` followed by an s, it is a token this sentence has no
        // label for, and the guard below is what catches it.
        $sentence = (string) preg_replace_callback(
            '/:([a-z]+)/',
            function (array $match) use ($labels, &$complete): string {
                $label = $labels[$match[1]] ?? null;

                if (! is_string($label) || $label === '') {
                    $complete = false;

                    return $match[0];
                }

                return $label;
            },
            $entry,
        );

        return $complete ? e($sentence) : null;
    }

    public function iri(Activity $activity): string
    {
        $prefix = trim((string) config('storyfeed.routes.prefix', 'storyfeed'), '/');

        return url("{$prefix}/activities/{$activity->uid}");
    }

    /**
     * The AS2 type for the activity. Unmapped verbs emit the base
     * `Activity` type (spec-legal); so does an intransitive mapping that
     * conflicts with a present object.
     */
    protected function type(Activity $activity): string
    {
        $type = $this->storyfeed->activityType($activity->verb);

        if ($type instanceof ActivityType && $type->isIntransitive() && $activity->object_type !== null) {
            return 'Activity';
        }

        return $this->storyfeed->activityTypeValue($activity->verb);
    }

    /**
     * A composite parent's object is an OrderedCollection — the one
     * aggregate AS2 natively supports, and the reason composites exist at
     * the serialization boundary: "uploaded 6 files" is one Activity whose
     * object is a collection of six, each member entity embedded live from
     * its snapshot, reverse-chronological.
     *
     * @return array<string, mixed>|null null for non-composite activities
     */
    protected function collectionObject(Activity $activity, LinkResolver $links): ?array
    {
        if ($activity->object_type !== null) {
            return null;
        }

        $members = $activity->exists ? $this->storedMembers($activity) : $this->composedMembers($activity);

        if ($members === null || $members->isEmpty()) {
            return null;
        }

        return [
            'type' => 'OrderedCollection',
            'totalItems' => $members->count(),
            'orderedItems' => $members
                ->map(fn (Activity $member) => $this->entity($member->object_type, $member->cachedObject, $links, id: $member->object_id))
                ->filter()
                ->values()
                ->all(),
        ];
    }

    /**
     * A recorded composite's members, newest first: its composite rows.
     *
     * @return Collection<int, Activity>|null
     */
    protected function storedMembers(Activity $activity): ?Collection
    {
        $grouping = config('storyfeed.models.grouping', Grouping::class);

        $memberIds = $grouping::query()
            ->where('bucket', 'composite')
            ->where('hash', $activity->uid)
            ->where('winner', true)
            ->pluck('activity_id');

        if ($memberIds->isEmpty()) {
            return null;
        }

        $model = config('storyfeed.models.activity', Activity::class);

        return $model::query()
            ->whereKey($memberIds)
            ->with('cachedObject')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * A composed composite entry's members, held in memory and never queried,
     * in the order storedMembers() reads a recorded one's.
     *
     * @return Collection<int, Activity>|null
     */
    protected function composedMembers(Activity $activity): ?Collection
    {
        if (! $activity->relationLoaded(Entry::MEMBERS)) {
            return null;
        }

        /** @var Collection<int, Activity> $members */
        $members = $activity->getRelation(Entry::MEMBERS);

        return $members
            ->sort(fn (Activity $a, Activity $b): int => strcmp(self::stamp($b), self::stamp($a)) ?: $b->getKey() <=> $a->getKey())
            ->values();
    }

    private static function stamp(Activity $activity): string
    {
        return $activity->published_at === null ? '' : Chronology::stamp($activity->published_at);
    }

    /**
     * An embedded entity object, or a bare reference when un-snapshotted.
     * Null when the role is empty.
     *
     * @return array<string, mixed>|null
     */
    protected function entity(?string $alias, ?Snapshot $snapshot, LinkResolver $links, bool $actor = false, int|string|null $id = null): ?array
    {
        if ($alias === null) {
            return null;
        }

        if ($alias === FeedTombstone::MORPH_ALIAS) {
            return $this->tombstoneEntity($id ?? $snapshot?->model_id, $snapshot, $actor);
        }

        $data = $snapshot->data ?? [];

        // A Party row carries its own AS2 type (Service for integrations,
        // Application for the app itself); it wins over the class default.
        $type = $this->entityType($alias, $data);

        // No snapshot ⇒ bare reference, no link regeneration (same rule as
        // the payload presenter: a resolver is never called with empty data).
        //
        // No feed, on purpose. A federation document describes an activity,
        // not a surface, and must read the same whoever fetched it — so the
        // resolver is told there is no feed and answers from its default arm.
        //
        // NO BATCH, on purpose too. This serializes one activity at a time,
        // so there is no page to seed an identity map from: a resolver that
        // calls $context->model() here pays one query per entity, where the
        // payload presenter pays one per class per page. Correct, not
        // amortised — do not benchmark this endpoint against a feed page
        // with a hydrating resolver and report the difference as a
        // regression. A resolver that must stay query-free on this path can
        // branch on feed() === null, which is always true here.
        $media = $snapshot === null ? null : $links->resolve(new FeedContext(
            type: $alias,
            key: $snapshot->model_id,
            label: $snapshot->label,
            data: $data,
            feed: null,
            routeKey: $snapshot->meta['route_key'] ?? null,
            model: ModelHydrator::carried($snapshot),
        ));
        // An entity with no model behind it has no resolver to ask, and
        // carries its href and pictures in the snapshot instead, as the
        // payload presenter reads them.
        $meta = $snapshot->meta ?? [];
        $stored = $media === null ? $meta['media'] ?? [] : [];
        $href = $media?->href() ?? (($meta['url'] ?? '') !== '' ? $meta['url'] : null);
        $absolute = $href === null ? null : url($href);

        return array_filter([
            'type' => $type,
            // The entity's IRI, when the host app can mint one. Emitted as
            // `id` for actors (AS2 actors want identity) and `url` for the
            // other roles, matching the document-shape examples.
            'id' => $actor ? $absolute : null,
            Property::Name->value => $snapshot?->label,
            'content' => $snapshot?->content,
            Property::MediaType->value => $snapshot?->media_type,
            'attributedTo' => $snapshot?->attributed_to,
            // A party actor also carries its external home as url. The link's
            // modal and attributes are a renderer's, and AS2 has no word for them.
            Property::Url->value => $actor && $alias !== config('storyfeed.morph_alias', 'storyfeed.entity') ? null : $absolute,
            // The remaining slots are AS2's own properties with AS2's own
            // meanings, which is the whole reason FeedMedia names them that
            // way — nothing to translate, only to spell out.
            Property::Icon->value => $this->link($media->icon ?? self::storedImage($stored, 'icon')),
            Property::Image->value => $this->link($media->image ?? self::storedImage($stored, 'image')),
            Property::Preview->value => $this->link($media->preview ?? self::storedImage($stored, 'preview')),
            // `attachment` is non-functional in the vocabulary, so many
            // values are one property holding an array (AS2 Core §4.1, and
            // a JSON-LD object cannot repeat a key). Always an array, never
            // a bare object for the one-item case: a peer parses one shape,
            // and it is the shape the largest live producers emit. Order is
            // the resolver's, kept. Absent when empty, like every other slot.
            Property::Attachment->value => $media === null || $media->files === [] ? null : array_map(fn (FeedResource $resource) => [
                'type' => $resource->type,
                Property::Url->value => $this->link($resource),
            ], $media->files),
        ], fn ($value) => $value !== null);
    }

    /**
     * One picture an entity with no model behind it declared, read back
     * from the shape {@see FeedImage::toArray()} stored it in.
     *
     * @param  array<array-key, mixed>  $media
     */
    private static function storedImage(array $media, string $slot): ?FeedImage
    {
        $image = $media[$slot] ?? null;

        if (! is_array($image) || ! is_string($image['src'] ?? null) || $image['src'] === '') {
            return null;
        }

        return FeedImage::make(
            src: $image['src'],
            mediaType: is_string($image['mediaType'] ?? null) ? $image['mediaType'] : null,
            width: is_int($image['width'] ?? null) ? $image['width'] : null,
            height: is_int($image['height'] ?? null) ? $image['height'] : null,
            alt: is_string($image['alt'] ?? null) ? $image['alt'] : null,
        );
    }

    /**
     * A deleted entity, as Activity Streams 2.0 draws one: a `Tombstone`
     * carrying `formerType` (the deleted model's AS2 type) and `deleted`.
     * An ACTOR keeps its original type beside `Tombstone` instead (FEP-e965,
     * a deactivated actor): a consumer that doesn't know Tombstone still
     * sees a Person, and AS2 Core §5 obliges it to carry on processing.
     *
     * Nothing links: a removed entity has nowhere to go. The name appears
     * only when the tombstone kept its label.
     *
     * @return array<string, mixed>
     */
    protected function tombstoneEntity(int|string|null $id, ?Snapshot $snapshot, bool $actor): array
    {
        $tombstone = $id === null ? null : $this->tombstone($id);
        $former = $tombstone === null ? null : $this->storyfeed->objectTypeValue($tombstone->formerType());
        $deleted = $tombstone?->deletedAt()?->utc()->format('Y-m-d\TH:i:s\Z');
        $name = $snapshot->label ?? $tombstone?->label;

        return array_filter([
            'type' => $actor && $former !== null
                ? [$former, ObjectType::Tombstone->value]
                : ObjectType::Tombstone->value,
            Property::Name->value => $name,
            Property::FormerType->value => $actor ? null : $former,
            Property::Deleted->value => $deleted,
        ], fn ($value) => $value !== null);
    }

    /**
     * One tombstone, looked up alone. This serializer builds one document at
     * a time and is a container singleton, so a memo here would outlive the
     * document (see activity()): one query per tombstoned role, correct and
     * not amortised.
     */
    protected function tombstone(int|string $id): ?FeedTombstone
    {
        $model = config('storyfeed.models.tombstone', FeedTombstone::class);

        try {
            return $model::query()->whereKey($id)->first();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * A FeedImage as an AS2 Link object.
     *
     * One shape for every slot, chosen because it is the one shape all four
     * accept: `url` takes a Link, `preview` takes Object|Link, `icon` and
     * `image` take Image|Link. A Link is also the only AS2 term that carries
     * `width` and `height` in the REC, which is where a renderer's aspect
     * reservation comes from. `src` and `alt` are spelled `href` and `name`
     * here and nowhere else; absent facts are absent keys, never null, so a
     * peer reading `width` cannot mistake "unknown" for a value.
     *
     * @return array<string, mixed>|null
     */
    protected function link(FeedImage|FeedResource|null $image): ?array
    {
        if ($image === null) {
            return null;
        }

        if ($image instanceof FeedResource) {
            return array_filter([
                'type' => CoreType::Link->value,
                Property::Href->value => url($image->href),
                Property::MediaType->value => $image->mediaType,
                Property::Name->value => $image->name,
            ], fn ($value) => $value !== null);
        }

        return array_filter([
            'type' => CoreType::Link->value,
            Property::Href->value => url($image->src),
            Property::MediaType->value => $image->mediaType,
            Property::Name->value => $image->alt,
            Property::Width->value => $image->width,
            Property::Height->value => $image->height,
        ], fn ($value) => $value !== null);
    }

    /**
     * Only a Party's snapshot carries a per-row AS2 type — a domain model's
     * snapshot may have its own `type` field meaning something else
     * entirely, so the override is scoped to the party alias.
     *
     * @param  array<array-key, mixed>  $data
     */
    protected function entityType(string $alias, array $data): string
    {
        if ($alias === config('storyfeed.morph_alias', 'storyfeed.entity')) {
            $own = $data['type'] ?? null;

            if (is_string($own) && $own !== '') {
                return $own;
            }
        }

        return $this->storyfeed->objectTypeValue($alias);
    }
}
