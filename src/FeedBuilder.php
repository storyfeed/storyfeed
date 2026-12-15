<?php

namespace Storyfeed;

use BackedEnum;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Traits\Conditionable;
use InvalidArgumentException;
use LogicException;
use Storyfeed\Concerns\FiltersRoleTypes;
use Storyfeed\Contracts\FeedSource;
use Storyfeed\Contracts\FeedVerb;
use Storyfeed\Contracts\MomentSource;
use Storyfeed\Exceptions\FeedMisconfigured;
use Storyfeed\Grouping\Anchor;
use Storyfeed\Grouping\NullStrategy;
use Storyfeed\Models\Activity;
use Storyfeed\Models\Builders\ActivityBuilder;
use Storyfeed\Models\FeedTombstone;
use Storyfeed\Models\Grouping;
use Storyfeed\Models\Party;
use Storyfeed\Payload\FeedPage;
use Storyfeed\Payload\GroupSlice;
use Storyfeed\Payload\NodePresenter;
use Storyfeed\Sources\ArraySource;
use Storyfeed\Sources\DatabaseSource;
use Storyfeed\Sources\Entry;
use Storyfeed\Sources\MomentRead;
use Storyfeed\Sources\SourceManager;
use Storyfeed\Sources\SourceRead;
use Storyfeed\Support\ActivityRoles;
use Storyfeed\Support\Chronology;
use Storyfeed\Support\FeedCursor;
use Storyfeed\Support\FeedItem;
use Storyfeed\Support\InvolvingLookup;
use Storyfeed\Support\MorphKeyType;
use Storyfeed\Support\MorphResolver;
use Storyfeed\Support\RoleTypes;
use Storyfeed\Support\SnapshotCompiler;
use Storyfeed\Support\SyncToken;
use Storyfeed\Support\VerbFilter;

/**
 * Fluent reader for feeds.
 *
 *   Storyfeed::feed()->limit(30)->get();
 *   Storyfeed::feed()->context($project)->get();
 *   Storyfeed::feed()->actor($user)->limit(15)->get();
 *
 * Two read modes, each naming what you get (docs/grouping.md):
 *
 *   ->live()      one-action bursts: multi-axis winners ("Sally uploaded 12
 *                 photos", "Bob, Sally and 3 others uploaded…")
 *   ->log()       the atomic timeline, no group nodes
 *
 * The shipped default is live; apps override via `grouping.default`.
 *
 * Summary retired on 2026-10-07. `grouping.curate => false` reads only
 * inferred repeats and explicit composites, app-wide.
 *
 * Renamed in v0.7 from flat/grouped/curated. The modes vary GRANULARITY;
 * `curated` is deliberately reserved for a future relevance-ranked view, which
 * varies SELECTION and ORDER — a different axis, and the only one that would
 * earn the word.
 *
 * READ STRATEGY (docs/grouping.md). The page is selected in two phases:
 *
 *  1. Select `limit` FEED ITEMS — not raw rows. Two ordered streams are
 *     merged in PHP: grouped (`feed_groupings` aggregated by hash, carrying
 *     MAX(published_at) and the true COUNT) and solo (activities with no
 *     grouping row, so legacy/imported rows degrade gracefully instead of
 *     vanishing). The cursor walks that merged stream, so "load more"
 *     reaches older groups.
 *  2. Fetch members for the selected groups, capped per group by
 *     `grouping.children_limit` via ROW_NUMBER().
 *
 * The curated, materialized read model (feed_groups) remains slated to
 * replace phase 1 behind the same opaque cursor — gated on benchmarks.
 */
class FeedBuilder
{
    use Conditionable;
    use FiltersRoleTypes;

    /** @var list<array{role: string, types: list<string>}> */
    protected array $roleTypes = [];

    /**
     * The role filters, as given: a string names a Party, looked up only when
     * the database is read, so a source that never touches it can match the
     * name itself.
     *
     * @var array<string, Model|string>
     */
    protected array $roles = [];

    protected Model|string|null $involving = null;

    protected bool $involvingDeep = true;

    /** @var list<array{types: list<string>, deep: bool}> */
    protected array $involvingTypes = [];

    protected ?string $verb = null;

    /** Verb allowlist/denylist, lazily created by only()/except(). */
    protected ?VerbFilter $verbFilter = null;

    /**
     * Declared unrestricted — the audience decision was "everyone", said out
     * loud. Not a filter: it changes no query, and only doctor reads it.
     */
    protected bool $unrestricted = false;

    /**
     * Roles a Feed class bound as its subject, and may not be rebound.
     *
     * @var array<string, string> role => the class that bound it
     */
    protected array $lockedRoles = [];

    /**
     * Every role bound so far, in order. Read by FeedDefinition to discover
     * what a Feed's scope() actually did — a feed that binds NOTHING is the
     * fail-open case, and the only way to catch it is to look.
     *
     * @var list<string>
     */
    protected array $boundRoles = [];

    /**
     * The registered name this builder was entered through, or null for an
     * ad-hoc read. Not a filter: it changes no query. It is the identity a
     * resolver sees as FeedContext::feed(), so the same snapshot can link
     * differently in a support workspace and on the requester's ticket page.
     */
    protected ?string $feed = null;

    protected int $limit = 30;

    /** The most sample entities a group carries per role (#247), or null for the config. */
    protected ?int $samples = null;

    /** The most members a group presents as `children` (#251), or null for every loaded one. */
    protected ?int $children = null;

    /** Whether a page's entities travel whole (#253), or null for `storyfeed.payload.inline_entities`. */
    protected ?bool $inlineEntities = null;

    /** Whether a page's entities carry `link` and `media` (#253), or null for `storyfeed.payload.inline_media`. */
    protected ?bool $inlineMedia = null;

    /**
     * Models the host already loaded, offered to hydration (#243).
     *
     * @var list<Model>
     */
    protected array $remembered = [];

    /** Where the activities come from; null is the database. */
    protected ?FeedSource $source = null;

    /** The source's name, for errors; the class when it was passed in. */
    protected ?string $sourceName = null;

    protected ?string $cursor = null;

    /** Items to skip before the page: simplePaginate()'s offset. */
    protected int $offset = 0;

    /**
     * Every party name a filter was given, kept when the role is rebound: a
     * name nobody has used empties the read for good.
     *
     * @var array<string, true>
     */
    protected array $names = [];

    /**
     * Party names already looked up, so a read that queries more than once
     * asks once.
     *
     * @var array<string, Model|null>
     */
    protected array $parties = [];

    /** Read mode: 'log' | 'live'. Null = configured default (live when unconfigured). */
    protected ?string $mode = null;

    /**
     * Caller constraints on the candidate activities.
     *
     * @var array<int, Closure>
     */
    protected array $callbacks = [];

    /**
     * Records this feed leaves out: the type, its stored alias, and the app's scope.
     *
     * @var list<array{class: class-string<Model>, alias: string, scope: Closure}>
     */
    protected array $hidden = [];

    /**
     * Where this feed's moments come from, in the order they were added.
     *
     * @var list<Closure|MomentSource>
     */
    protected array $moments = [];

    /** Whether this read leaves the feed's moments out. */
    protected bool $withoutMoments = false;

    /** @var array{Carbon, Carbon}|null the pages moments may appear on; null for today */
    protected ?array $horizon = null;

    /** Ordering rank of each stream, applied at identical timestamps. */
    protected const RANK_GROUP = 0;

    protected const RANK_SOLO = 1;

    /**
     * How many further reads groupedPage() makes when every slice on a page
     * was deleted mid-read. See groupedPage().
     */
    protected const MAX_EMPTY_HOPS = 5;

    /** @param  Model|string|list<Model|string>  $types */
    protected function whereRoleTypes(string $role, Model|string|array $types): static
    {
        $this->assertUnlocked($role);

        $resolved = RoleTypes::resolve($role, $types);
        $this->boundRoles[] = $role;
        $this->roleTypes[] = ['role' => $role, 'types' => $resolved];

        return $this;
    }

    public function actor(Model|string $model): static
    {
        $this->assertUnlocked('actor');

        $this->boundRoles[] = 'actor';
        $this->roles['actor'] = $this->named($model);

        return $this;
    }

    public function object(Model|string $model): static
    {
        $this->assertUnlocked('object');

        $this->boundRoles[] = 'object';
        $this->roles['object'] = $this->named($model);

        return $this;
    }

    public function target(Model|string $model): static
    {
        $this->assertUnlocked('target');

        $this->boundRoles[] = 'target';
        $this->roles['target'] = $this->named($model);

        return $this;
    }

    public function context(Model|string $model): static
    {
        $this->assertUnlocked('context');

        $this->boundRoles[] = 'context';
        $this->roles['context'] = $this->named($model);

        return $this;
    }

    public function origin(Model|string $model): static
    {
        $this->assertUnlocked('origin');

        $this->boundRoles[] = 'origin';
        $this->roles['origin'] = $this->named($model);

        return $this;
    }

    public function result(Model|string $model): static
    {
        $this->assertUnlocked('result');

        $this->boundRoles[] = 'result';
        $this->roles['result'] = $this->named($model);

        return $this;
    }

    public function instrument(Model|string $model): static
    {
        $this->assertUnlocked('instrument');

        $this->boundRoles[] = 'instrument';
        $this->roles['instrument'] = $this->named($model);

        return $this;
    }

    public function location(Model|string $model): static
    {
        $this->assertUnlocked('location');

        $this->boundRoles[] = 'location';
        $this->roles['location'] = $this->named($model);

        return $this;
    }

    public function generator(Model|string $model): static
    {
        $this->assertUnlocked('generator');

        $this->boundRoles[] = 'generator';
        $this->roles['generator'] = $this->named($model);

        return $this;
    }

    /**
     * An entity's own feed: every activity that mentions it, in any role —
     * actor, object, target, context, origin, result, instrument, location or
     * generator. Distant
     * relations are included; `deep: false` keeps only direct participation.
     *
     * This is what a project page or a client page wants. `context()` answers
     * the narrower question ("what happened INSIDE this container"), and misses
     * an entity's own creation, since that records it as the object.
     *
     * Indexed via feed_participants — see ActivityBuilder::involving(). An
     * install upgrading into this needs `storyfeed:participants` once.
     */
    public function involving(Model|string $model, bool $deep = true): static
    {
        $this->assertUnlocked('involving');

        $this->boundRoles[] = 'involving';
        $this->involving = $this->named($model);
        $this->involvingDeep = $deep;

        return $this;
    }

    /**
     * Any participant of these types, including recorded ancestors.
     * Repeated calls narrow with AND, independently of involving() identity.
     *
     * @param  Model|string|list<Model|string>  $types
     */
    public function involvingType(Model|string|array $types, bool $deep = true): static
    {
        $this->assertUnlocked('involving');

        $resolved = RoleTypes::resolve('involving', $types);
        $this->boundRoles[] = 'involving';
        $this->involvingTypes[] = ['types' => $resolved, 'deep' => $deep];

        return $this;
    }

    /** Every activity that mentions the entity directly, in any role. */
    public function involvingDirectly(Model|string $model): static
    {
        return $this->involving($model, deep: false);
    }

    /**
     * Renamed: `for()` meant target when recording and involving when
     * reading, which is how it came to be documented as the wrong one.
     *
     * The same reasoning is why a Feed class has no for() either: it would have
     * bound whichever role the class binds, invisibly. A class feed is entered
     * through its constructor (`TicketFeed::make($ticket)`), which claims no
     * relationship at all.
     */
    public function for(Model|string $model): never
    {
        throw new InvalidArgumentException(
            'FeedBuilder::for() was renamed to involving() in v0.7 — it filters activities '
            .'involving the model in ANY role, which the old name obscured (on the recording '
            .'side, for() sets the target). Use ->involving($model), or ->target($model) if '
            .'you meant the single role. A Feed CLASS is entered through its constructor '
            .'instead — TicketFeed::make($model) — and binds its own role; see docs/feeds.md.',
        );
    }

    public function verb(string $verb): static
    {
        $this->verb = $verb;

        return $this;
    }

    /**
     * Restrict this feed to an allowlist of verbs — the seam a requester-facing
     * surface is built on.
     *
     *   Storyfeed::feed()->only(['ticket.opened', 'ticket.resolved'])->get();
     *   Storyfeed::feed()->only(['ticket.*', TicketVerb::Resolved])->get();
     *
     * Takes verb strings, FeedVerb cases and plain backed enum cases, mixed;
     * verbs are free-form strings in storage, so this NEVER throws on a verb it
     * does not recognise. A trailing `*` is a prefix wildcard.
     *
     * This is a query filter, not hiding and not authorization: the caller is
     * declaring, visibly, which verbs this feed is ABOUT. Row-level visibility
     * ("this requester's tickets only") is still involving()/context()/query().
     * Declare it once per audience with Storyfeed::feeds([...]) rather than at
     * each call site — see docs/feeds.md.
     *
     * Repeat calls NARROW: only(A) then only(B) is A ∩ B, never A ∪ B. That is
     * what makes a preset impossible to widen downstream.
     *
     * @param  array<int, string|FeedVerb|BackedEnum>|string|FeedVerb|BackedEnum  $verbs
     */
    public function only(array|string|FeedVerb|BackedEnum $verbs): static
    {
        $this->verbFilter()->allow($verbs);

        return $this;
    }

    /**
     * The inverse of only(): every verb EXCEPT these.
     *
     * Weaker than only() by construction — a verb recorded tomorrow is admitted
     * unless someone remembers to add it here — which is why `storyfeed:doctor`
     * reports a verb no feed names at all. Prefer only() for feeds you are
     * defending; except() reads better for feeds that are allowed to grow.
     *
     * @param  array<int, string|FeedVerb|BackedEnum>|string|FeedVerb|BackedEnum  $verbs
     */
    public function except(array|string|FeedVerb|BackedEnum $verbs): static
    {
        $this->verbFilter()->deny($verbs);

        return $this;
    }

    /**
     * Declare that this feed carries EVERY verb, on purpose.
     *
     *   'portal' => fn (FeedBuilder $feed) => $feed->unrestricted()->live(),
     *
     * Not a filter and not a widening: it changes no query, and a call site
     * downstream can still narrow with only()/except() exactly as before. What
     * it changes is what `storyfeed:doctor` can say. An OPEN feed — one that
     * simply never called only() or except() — classifies nothing, because
     * forgetting to decide is the hole the `feeds` check exists to catch. But
     * a world feed is a real thing: an operations portal whose feed quietly
     * dropped a verb would be lying about being one, and it was carrying
     * eleven permanent "nobody decided" warnings for a decision that WAS made.
     * The decision was "everything". This is where that gets written down,
     * in code beside the feed rather than in a suppression list.
     *
     * DECLARING IS AN ACT; OMITTING STAYS A WARNING. The two must never
     * collapse into each other, or `'admin' => fn ($feed) => $feed` becomes
     * green forever again. And declaring does not make covered verbs
     * DECIDED: a verb carried only by an unrestricted feed is still reported
     * on every run, as Info rather than Warning, because the check's whole
     * value is firing for the person who did not write this line — the one
     * who records `ticket.internal_note` six months from now. This declaration
     * would auto-decide every verb that does not exist yet, so it lowers the
     * severity and nothing else. (The same shape as `aggregates.latent`.)
     *
     * Contradicting a verb constraint already declared on the same builder
     * throws: `->only([...])->unrestricted()` is one declaration saying two
     * things, and the read path would honour the filter while doctor honoured
     * the word. The other order is not checked, because narrowing AFTER a
     * declaration is exactly what a call site is allowed to do.
     */
    public function unrestricted(): static
    {
        if ($this->isVerbRestricted()) {
            throw FeedMisconfigured::unrestrictedButFiltered($this->declaredVerbFilter()->patterns());
        }

        $this->unrestricted = true;

        return $this;
    }

    /**
     * Pin the role a Feed class declared as its subject.
     *
     * @internal Called by FeedDefinition::buildFor() and nowhere else.
     *
     * The verb allowlist is unwidenable for free: only(A) then only(B) is
     * A ∩ B, so a call site downstream of a preset can only ever cut further.
     * Scope has no such property, because role filters are single-slot
     * ASSIGNMENTS — a second involving() replaces the first. So
     * `TicketFeed::make($ticket)->involving($someoneElse)` would silently swap
     * the scope a surface was built on, and no allowlist protects you from
     * that. Declared scope is therefore pinned; the other roles stay open,
     * because adding a role NARROWS (they AND together) and narrowing was never
     * the problem.
     *
     * Only a Feed class locks anything. A closure preset, a bare
     * Storyfeed::feed() and $model->storyfeed() are untouched — calling
     * involving() twice on a plain builder still does what it always did.
     */
    public function lockScope(string $role, string $owner): static
    {
        // Nothing is locked implicitly: only a Feed class, and only the roles
        // its scope() actually bound.
        $this->lockedRoles[$role] = $owner;

        return $this;
    }

    /**
     * Name this builder after the feed definition that produced it.
     *
     * @internal Called by FeedDefinition::build() and nowhere else — the
     * identity is DECLARED by the registry, never asserted at a call site,
     * because a call site that can name the feed is a call site that can
     * misname it, and a resolver would then resolve the wrong surface's URL
     * with no symptom. A bare Storyfeed::feed() stays unnamed on purpose.
     */
    public function declareFeed(string $name): static
    {
        $this->feed = $name;

        return $this;
    }

    /**
     * The feed this builder was entered through — `'support'` — or null
     * when it was built ad hoc. The read-back beside declaredMode(), and
     * what NodePresenter hands every resolver on the page.
     */
    public function declaredFeed(): ?string
    {
        return $this->feed;
    }

    /**
     * @internal The roles bound so far, so a Feed's scope() can be checked for
     * having bound anything at all.
     *
     * @return list<string>
     */
    public function boundRoles(): array
    {
        return $this->boundRoles;
    }

    protected function assertUnlocked(string $role): void
    {
        if (isset($this->lockedRoles[$role])) {
            throw FeedMisconfigured::scopeLocked($role, $this->lockedRoles[$role]);
        }
    }

    /**
     * @internal The registry's read-back seam: FeedCoverage runs a preset
     * closure against a fresh builder and asks what it declared. Not contract.
     */
    public function verbFilter(): VerbFilter
    {
        return $this->verbFilter ??= new VerbFilter;
    }

    /**
     * EVERY verb constraint this feed declared, as one filter.
     *
     * @internal The read-back seam tooling reads: doctor's FeedCoverage and
     * Testing\FeedAudience both consume this rather than verbFilter(), so a
     * feed written as `->verb('confirm')` is not invisible to them. A single
     * verb() narrows a feed exactly as `only(['confirm'])` does — same equality
     * in the same SQL — so it folds into the same structure rather than
     * becoming a second thing every consumer has to remember to ask about.
     *
     * What no read-back can see is query(): a closure excluding a verb narrows
     * the feed without saying so in any form. That is stated where it matters —
     * in the assertion messages FeedAudience raises — rather than papered over
     * here.
     */
    public function declaredVerbFilter(): VerbFilter
    {
        $filter = $this->verbFilter ?? new VerbFilter;

        return $this->verb === null ? $filter : $filter->withAllowed($this->verb);
    }

    /** Whether this feed's declaration would show the verb. */
    public function admits(string $verb): bool
    {
        return $this->declaredVerbFilter()->admits($verb);
    }

    /** Whether this feed declared any verb constraint at all. */
    public function isVerbRestricted(): bool
    {
        return ! $this->declaredVerbFilter()->isEmpty();
    }

    /**
     * Whether this feed said, in code, that carrying every verb is the point.
     *
     * @internal The third read-back seam, beside declaredVerbFilter() and
     * declaredMode(). Read by FeedCoverage only — and only for a feed whose
     * filter is empty, since a restricted feed is restricted whatever else it
     * says about itself.
     */
    public function declaredUnrestricted(): bool
    {
        return $this->unrestricted;
    }

    /**
     * The read mode this feed declared, resolved against the configured
     * default exactly as the read path resolves it.
     *
     * @internal The read-back seam beside declaredVerbFilter(), and it exists
     * for the same reason: mode decides which AXES a surface can ever render
     * (see winning()), so doctor's AggregateCoverage is misleading without it
     * — it asked a `->live()` dashboard for five `object.*` templates that
     * could not have fired. Not contract.
     *
     * Unlike the verb filter this is a presentation default, not a safety
     * property: any call site may override it (docs/feeds.md). Tooling reading
     * it must say "as declared" and must never go silent on the strength of it.
     */
    public function declaredMode(): string
    {
        return $this->mode();
    }

    /**
     * Constrain the candidate activities with anything Eloquent can express.
     *
     *   $project->storyfeed()
     *       ->query(fn (ActivityBuilder $q) => $q->whereNot('verb', 'comment'))
     *       ->live()->get();
     *
     * The filters above this one are a closed vocabulary — roles, one verb, a
     * mode. This is the way out for everything else: excluding a verb, a date
     * window, several actors, an object type, a `data->` key.
     *
     * The closure receives the candidate query and its return value is IGNORED,
     * which is why this is not called `filter()` — a predicate-shaped closure
     * would silently do nothing. It is not `tap()` either: core's `tap()` hands
     * a callback `$this`, and this hands over a different, inner builder.
     *
     * Runs once per BRANCH of the read, not once per page: measured at once for
     * a log page, and seven times for a live page carrying one group — the
     * group stream and its window probe, the solo stream, member ranking and
     * hydration, and the distinct counts' two branches; a page that fits in a history window also
     * recounts its groups once, plus once more when
     * the page has rows that might share a crowd. Keep it free of side effects.
     *
     * Constraints reach the whole read, including group children and the
     * distinct-role counts behind ":actors and 3 others", because every branch
     * is built from the same method.
     *
     * Your callbacks always land inside their own parenthesised group, so a
     * top-level `orWhere` widens only what you wrote — never the publish gate,
     * the requested scope, or a verb allowlist. Constraints here can NARROW a
     * feed and can never widen it. See `applyConstraints()`.
     */
    public function query(Closure $callback): static
    {
        $this->callbacks[] = $callback;

        return $this;
    }

    /**
     * Leave out every activity that names a record this audience may not read.
     *
     *   'customer' => fn (FeedBuilder $feed) => $feed
     *       ->only(['create', 'accept', 'pay'])
     *       ->hide(Note::class, fn ($note) => $note->internal()),
     *
     * The scope is the app's own query on the record, so the record's flag stays
     * the one fact: the activity is never a second verb or a second model per
     * audience, and the scope is read live, so a note marked internal after it
     * was recorded leaves the feed. It applies to EVERY role, because a reply
     * carries the note as its target, not its object.
     *
     * A deleted record can no longer be asked, so its rows fail closed: every
     * activity naming a tombstone of this type is left out too, internal or not.
     *
     * Like query() it filters whole activities and reaches every branch of the
     * read, group counts included. Unlike query() it is a declaration, so
     * `FeedAudience::assertHides()` can pin it. Repeat calls narrow.
     *
     * @param  Model|class-string<Model>|string  $type  a model, its class, or its morph alias
     * @param  Closure(Builder<Model>): mixed  $scope  matches the records to leave out
     */
    public function hide(Model|string $type, Closure $scope): static
    {
        $model = is_string($type) ? MorphResolver::classFor($type) : $type::class;

        if ($model === null || ! is_subclass_of($model, Model::class)) {
            throw new InvalidArgumentException("hide() cannot resolve type [{$type}] to a model.");
        }

        $this->hidden[] = ['class' => $model, 'alias' => RoleTypes::resolve('hide', $model)[0], 'scope' => $scope];

        return $this;
    }

    /**
     * The morph aliases this feed hides with hide().
     *
     * @internal The read-back seam Testing\FeedAudience reads. Not contract.
     *
     * @return list<string>
     */
    public function declaredHidden(): array
    {
        return array_values(array_unique(array_column($this->hidden, 'alias')));
    }

    /**
     * Add moments to the feed: unstored items true for the reader now, such
     * as a booking starting soon, merged into the stored page as it is read.
     * Call it once per kind of moment. The closure, or the source's
     * moments(), receives the page's time range and now:
     *
     *   ->moments(fn (Carbon $from, Carbon $until, Carbon $now) => Booking::startingAround($this->location, $now)
     *       ->map(fn (Booking $booking) => Entry::make(id: "booking:{$booking->id}")
     *           ->object($booking)
     *           ->headline(':object starts soon')
     *           ->publishedAt($booking->starts_at)
     *           ->startsAt($booking->starts_at->subMinutes(15))
     *           ->endsAt($booking->ends_at)
     *           ->pinUntil($booking->starts_at->addMinutes(15))))
     *
     * It returns entries (Entry or its array form) anchored in that range,
     * plus any pinned at now. A moment outside its startsAt()–endsAt() window
     * is left out. A pinned one heads the first page, above the limit; the
     * rest stand among the stored rows at their `publishedAt()`, on the page
     * whose range holds it, and never group with them. Moments appear only
     * on pages that overlap horizon(), today by default, and their nodes'
     * `kind` is `moment`. Nothing is stored or cached. Only the verb filters
     * and objectType() apply, and only to a moment with a verb: the source
     * scopes its own moments. withoutMoments() reads history alone.
     */
    public function moments(Closure|MomentSource $source): static
    {
        $this->moments[] = $source;

        return $this;
    }

    /** Read this feed's stored history alone, without its moments. */
    public function withoutMoments(): static
    {
        $this->withoutMoments = true;

        return $this;
    }

    /**
     * The time range moments live in: a page that does not overlap it
     * never calls the sources, and a moment anchored outside it is left out
     * unless pinned. Today, in `app.timezone`, by default.
     *
     *   ->horizon(today('America/Toronto'), today('America/Toronto')->addDay())
     */
    public function horizon(DateTimeInterface|string $from, DateTimeInterface|string $until): static
    {
        $from = Carbon::parse($from);
        $until = Carbon::parse($until);

        if (! $until->gt($from)) {
            throw new InvalidArgumentException("A horizon must end [{$until->toIso8601String()}] after it starts [{$from->toIso8601String()}].");
        }

        $this->horizon = [$from, $until];

        return $this;
    }

    /**
     * Read from a named source in `storyfeed.sources`, or from a source
     * given here, instead of the database:
     *
     *   Storyfeed::feed()->source('roadmap')->live()->get();
     *   Storyfeed::feed()->source(new ArraySource($items))->get();
     *
     * A source other than the database is read in memory, through the same
     * pipeline and into the same payload. It has no stored history, so
     * involving(), involvingType() and query() throw on one; its pages carry
     * no sync_token.
     */
    public function source(string|FeedSource $source): static
    {
        $this->sourceName = is_string($source) ? $source : $source::class;
        $source = is_string($source) ? app(SourceManager::class)->source($source) : $source;
        $this->source = $source instanceof DatabaseSource ? null : $source;

        return $this;
    }

    public function limit(int $limit): static
    {
        $this->limit = $limit;

        return $this;
    }

    /**
     * Cap every group's sample lists (`sample.actors`, `sample.objects`, …,
     * `sample.featured`) at $limit entities, for a surface that draws fewer
     * than it is dealt: `samples(0)` sends none. Each list stays, empty when
     * capped to nothing; `count`, `distinct`, the headline and pinned roles
     * are unchanged. Call it in a named feed's definition or per read.
     */
    public function samples(int $limit): static
    {
        if ($limit < 0) {
            throw new InvalidArgumentException("samples() takes 0 or more, got {$limit}.");
        }

        $this->samples = $limit;

        return $this;
    }

    /**
     * Cap every group's presented `children` at $limit members, for a
     * surface that never draws them: `children(0)` sends none. A
     * presentation cap: the members are still read, so `count`, `distinct`,
     * the headline, pinned roles and samples are unchanged, and the
     * dropped members are never presented. `children` stays a list, `[]`
     * at 0, and `children_truncated` is true when the cap dropped any.
     * Call it in a named feed's definition or per read.
     */
    public function children(int $limit): static
    {
        if ($limit < 0) {
            throw new InvalidArgumentException("children() takes 0 or more, got {$limit}.");
        }

        $this->children = $limit;

        return $this;
    }

    /**
     * Send this read's entities whole, or, with `inlineEntities(false)`, as
     * `{type, id, entity_ref}` stubs beside a top-level `entities` map that
     * holds each distinct entity once. Overrides
     * `storyfeed.payload.inline_entities` for the paginators and page(); the
     * map's entries keep their `link` and `media`, so inline media does not
     * apply while entities are stubbed. Only for a renderer that reads
     * `entities[entity_ref]`. Call it in a named feed's definition or per
     * read. get() always keeps entities inline: read page() for the maps.
     */
    public function inlineEntities(bool $inline = true): static
    {
        $this->inlineEntities = $inline;

        return $this;
    }

    /**
     * Keep each entity's `link` and `media` inline, or, with
     * `inlineMedia(false)`, leave them out and send each distinct pair once
     * in a top-level `media` map keyed by the entity's `media_ref`.
     * Overrides `storyfeed.payload.inline_media` for the paginators and
     * page(). Only for a renderer that reads `media[media_ref]`. Call it in
     * a named feed's definition or per read. get() always keeps them.
     */
    public function inlineMedia(bool $inline = true): static
    {
        $this->inlineMedia = $inline;

        return $this;
    }

    /**
     * Hand this read models the app already loaded, so a resolver's
     * `$context->model()` can use one instead of querying for it: a record
     * page that shows the record's own feed already holds the record and
     * its relations. Takes a model, an array or a collection; call it again
     * to add more. Matched by morph class and key.
     *
     * A remembered model is used only when it already carries what the
     * resolver asks for: every relation in `with:` loaded, every count in
     * `withCount:` present, no unsaved changes, and not soft-deleted unless
     * `withTrashed:` asked. Otherwise the query runs as it always does, so
     * remembering a bare model never costs a query. Hydration never loads
     * anything onto a remembered model, and the payload is the same with or
     * without it. Unsaved models are ignored. The models belong to this read:
     * each page's identity map is built afresh, and a new builder starts
     * with none.
     *
     * @param  Model|iterable<Model>  $models
     */
    public function remember(Model|iterable $models): static
    {
        foreach ($models instanceof Model ? [$models] : $models as $model) {
            // Checked here, not trusted from the docblock: the models are
            // only offered when the page renders, too late to name the call.
            // @phpstan-ignore instanceof.alwaysTrue (an untyped array can hold anything)
            if (! $model instanceof Model) {
                throw new InvalidArgumentException('remember() takes Eloquent models, got '.get_debug_type($model).'.');
            }

            $this->remembered[] = $model;
        }

        return $this;
    }

    /**
     * LOG — the atomic timeline, no group nodes at all. Audit-style views
     * ("my activity") often read better plain.
     */
    public function log(): static
    {
        $this->mode = 'log';

        return $this;
    }

    /**
     * LIVE — today's feed, and the default. Each activity reads under its
     * winning axis: "Sally uploaded 12 photos", "Bob, Sally and 3 others
     * uploaded files to Concur", "Sally commented on 3 projects". The typical
     * home page.
     *
     * Which clusters collapse is WRITE-time policy (`grouping.policy.min_*`,
     * stamped by curation at publish); this mode only reads the stamp. An app
     * that wants repeats only — the pre-0.8 `live` — sets
     * `grouping.curate => false`, and every activity reads through `repeat`.
     *
     * Cursors are mode-specific: never replay one across modes.
     */
    public function live(): static
    {
        $this->mode = 'live';

        return $this;
    }

    /** The former per-person digest was retired; Live reads one-action bursts. */
    public function summary(mixed ...$arguments): never
    {
        throw new InvalidArgumentException('summary() has been retired. Use Live via ->live() for one-action bursts.');
    }

    /**
     * The effective read mode: explicit per-view choice, else the app-wide
     * `grouping.default`. Unknown modes are errors, not features — including
     * the pre-0.7 names, which fail loudly here rather than silently
     * selecting a default.
     */
    protected function mode(): string
    {
        $mode = $this->mode ?? (string) config('storyfeed.grouping.default', 'live');

        if (! in_array($mode, ['log', 'live'], true)) {
            if ($mode === 'summary') {
                $this->summary();
            }

            // `curated` meant multi-axis winners, which is what live reads now.
            $renamed = ['flat' => 'log', 'curated' => 'live'];

            if (isset($renamed[$mode])) {
                throw new InvalidArgumentException(
                    "Feed mode [{$mode}] was renamed to [{$renamed[$mode]}]. "
                    .'Valid modes: log, live.',
                );
            }

            if ($mode === 'grouped') {
                throw new InvalidArgumentException(
                    'Feed mode [grouped] (repeats only) is not a mode any more. Set '
                    .'`storyfeed.grouping.curate` to false to read repeats only, and use [live]. '
                    .'Valid modes: log, live.',
                );
            }

            throw new InvalidArgumentException(
                "Unknown feed mode [{$mode}]. Valid modes: log, live.",
            );
        }

        return $mode;
    }

    /**
     * Continue from an opaque cursor returned in a previous page.
     */
    public function cursor(?string $cursor): static
    {
        $this->cursor = $cursor;

        return $this;
    }

    /**
     * Paginate the feed by opaque cursor: the one passed, else the one given
     * to cursor(), else the current request's. The default way to page a feed: a cursor holds its place
     * while new activities arrive above it.
     */
    public function cursorPaginate(?int $perPage = null, string $cursorName = 'cursor', Cursor|string|null $cursor = null): FeedPaginator
    {
        $perPage ??= $this->limit;

        if ($perPage < 1) {
            throw new InvalidArgumentException('The number of feed items per page must be at least 1.');
        }

        $cursor = $this->paginationCursor($cursor, $cursorName);
        $page = (clone $this)->limit($perPage)->cursor($cursor?->encode())->read();

        return new FeedPaginator($this->transport($page), $perPage, $cursor, $cursorName);
    }

    /**
     * Paginate the feed by page number, with no total: the current
     * request's page, unless one is passed. An offset page over a live feed
     * shifts as new activities arrive, so a reader paging down can see an
     * item twice; cursorPaginate() does not.
     */
    public function simplePaginate(?int $perPage = null, string $pageName = 'page', ?int $page = null): FeedSimplePaginator
    {
        $perPage ??= $this->limit;

        if ($perPage < 1) {
            throw new InvalidArgumentException('The number of feed items per page must be at least 1.');
        }

        $page ??= Paginator::resolveCurrentPage($pageName);
        $page = max(1, $page);

        $builder = (clone $this)->limit($perPage)->cursor(null);
        $builder->offset = ($page - 1) * $perPage;

        return new FeedSimplePaginator($this->transport($builder->read()), $perPage, $page, $pageName);
    }

    /**
     * Not offered: a total means counting the whole feed after grouping,
     * which costs a full read. The way Laravel's cursor pagination has no
     * total, a feed's pages have none.
     */
    public function paginate(mixed ...$arguments): never
    {
        throw new LogicException(
            'A feed has no length-aware paginate(): counting a grouped feed means reading all of it. '
            .'Use cursorPaginate(), or simplePaginate() for numbered pages.',
        );
    }

    protected function paginationCursor(Cursor|string|null $cursor, string $cursorName): ?Cursor
    {
        return match (true) {
            $cursor instanceof Cursor => $cursor,
            is_string($cursor) => FeedCursor::fromEncoded($cursor),
            // A cursor() on the builder is the caller's own; the request's is a default.
            $this->cursor !== null => FeedCursor::fromEncoded($this->cursor),
            default => FeedPaginator::resolveCurrentCursor($cursorName),
        };
    }

    /**
     * A group's members past its `children`, newest first, as activity nodes:
     * `members($node['id'])` pages a group node the way `cursorPaginate()`
     * pages the feed. It takes the node's `id` or its `Anchor`, as
     * `cursorPaginate()` takes a cursor or its encoded string. Members are read through this feed's scope and publish
     * gate, so a reader never sees one the feed would not show. A group with
     * no member left in that scope reads as an empty page.
     */
    public function members(Anchor|string $group, ?int $perPage = null, string $cursorName = 'cursor', Cursor|string|null $cursor = null): FeedPaginator
    {
        $perPage ??= $this->limit;

        if ($perPage < 1) {
            throw new InvalidArgumentException('The number of group members per page must be at least 1.');
        }

        if ($this->source !== null) {
            throw FeedMisconfigured::membersBySource((string) $this->sourceName);
        }

        $anchor = $group instanceof Anchor ? $group : Anchor::fromEncoded($group)
            ?? throw new InvalidArgumentException("[{$group}] is not a group id. Pass the `id` of a group node.");

        $cursor = $this->paginationCursor($cursor, $cursorName);

        app(SnapshotCompiler::class)->compileIfChanged();

        $page = (clone $this)->limit($perPage)->cursor($cursor?->encode())->memberPage(Carbon::now(), ...$anchor->parameters(['axis', 'hash']));

        return new FeedPaginator($this->transport($page), $perPage, $cursor, $cursorName);
    }

    /**
     * One keyset page of a group's members: the same membership a group
     * node's `children` are drawn from, uncapped.
     */
    protected function memberPage(Carbon $now, string $axis, string $hash): FeedPage
    {
        $activities = $this->activityModel()->getTable();

        $rows = $this->selectedGroupMembers($now, Collection::make([FeedCandidate::group('', $axis, $hash, 0)]))
            ->select("{$activities}.*")
            ->tap(fn (ActivityBuilder $q) => $this->keysetPage($q, $activities, $this->logCursorState($activities)));

        return $this->activityPage($rows->get(), $activities);
    }

    /**
     * The feed's first `limit` items (or the items after `cursor()`), as
     * nodes: a collection of FeedItem readers whose JSON is a plain array.
     * Its entities are always inline and whole, whatever inlineEntities(),
     * inlineMedia() or `storyfeed.payload` say, since a list has nowhere to
     * carry the maps: read page() for them. To page, use cursorPaginate().
     *
     * @return Collection<int, FeedItem>
     */
    public function get(): Collection
    {
        return $this->read()->collect();
    }

    /**
     * The items get() reads, in the shape of a page (#255): `data`, plus
     * `payload_version`, `sync_token` and the `entities` and `media` maps,
     * which inlineEntities(), inlineMedia() and `storyfeed.payload` fill as
     * they fill a paginator's. With entities stubbed, a widget's groups
     * send each shared entity once, however many children show it. It
     * takes no cursor from the request and carries no links.
     */
    public function page(): FeedResult
    {
        return new FeedResult($this->transport($this->read()));
    }

    /** The page as this read sends it: its own inline choices, else the config. */
    protected function transport(FeedPage $page): FeedPage
    {
        return $page->transport($this->inlineEntities, $this->inlineMedia);
    }

    /**
     * One page of the feed. An empty page means the end of the feed: a
     * read whose activities were all deleted mid-read follows its own cursor
     * and reads again, up to five times. Only a pruning burst that empties
     * every one of those reads returns an empty page with a live
     * `next_cursor`. `next_cursor: null` is always the end.
     */
    protected function read(): FeedPage
    {
        // Captured once: the published() gate must not shift between the
        // group-selection query and the member fetch.
        $now = Carbon::now();

        if ($this->source !== null) {
            if ($this->readsMoments()) {
                throw FeedMisconfigured::momentsBySource((string) $this->sourceName);
            }

            return $this->sourcePage($now, $this->source);
        }

        app(SnapshotCompiler::class)->compileIfChanged();

        $page = $this->shouldGroup()
            ? $this->groupedPage($now)
            : $this->logPage($now);

        return $this->readsMoments() ? $this->withMoments($page, $now) : $page;
    }

    protected function readsMoments(): bool
    {
        return $this->moments !== [] && ! $this->withoutMoments;
    }

    /**
     * The stored page with its moments merged in. A moment belongs to the
     * page holding the newest stored row at or before its anchor: from the
     * page's last row inclusive (the feed's start on its last page) to the
     * row above the page exclusive (the future on its first). Moments come
     * before stored rows at a shared instant, and break ties by id, so the
     * stored cursors stay as they are and place every moment on one page.
     */
    protected function withMoments(FeedPage $page, Carbon $now): FeedPage
    {
        $zone = (string) config('app.timezone', 'UTC');
        [$horizonFrom, $horizonUntil] = array_map(
            fn (Carbon $at) => Chronology::stamp($at->copy()->setTimezone($zone)),
            $this->horizon ?? [$now->copy()->setTimezone($zone)->startOfDay(), $now->copy()->setTimezone($zone)->startOfDay()->addDay()],
        );

        $slices = $page->slices();
        $lower = $page->nextCursor() === null ? null : $this->sliceAnchor($slices->last());

        // A page with a cursor onward and nothing on it (a pruning burst) has no range.
        if ($page->nextCursor() !== null && $lower === null) {
            return $page;
        }

        $top = $this->offset === 0 && ($this->cursor === null || ($this->readsBackward() && $page->prevCursor() === null));
        $upper = $top ? null : $this->anchorAbove($page);

        if (($lower !== null && $lower >= $horizonUntil) || ($upper !== null && $upper <= $horizonFrom)) {
            return $page;
        }

        $from = max($lower ?? $horizonFrom, $horizonFrom);
        $until = min($upper ?? $horizonUntil, $horizonUntil);

        [$pinned, $anchored] = (new MomentRead($this->moments, $this->admitsMoment(), $now))->read(
            Carbon::createFromFormat(Chronology::FORMAT, $from, $zone) ?: throw new LogicException("Unreadable stamp [{$from}]."),
            Carbon::createFromFormat(Chronology::FORMAT, $until, $zone) ?: throw new LogicException("Unreadable stamp [{$until}]."),
        );

        $anchored = array_values(array_filter($anchored, fn (array $moment) => $moment[0] >= $from && $moment[0] < $until));

        $merged = $top ? array_map(fn (Activity $moment) => GroupSlice::solo($moment), $pinned) : [];

        foreach ($slices as $slice) {
            $at = (string) $this->sliceAnchor($slice);

            while ($anchored !== [] && $anchored[0][0] >= $at) {
                $merged[] = GroupSlice::solo(array_shift($anchored)[1]);
            }

            $merged[] = $slice;
        }

        foreach ($anchored as $moment) {
            $merged[] = GroupSlice::solo($moment[1]);
        }

        return $page->withSlices(Collection::make($merged));
    }

    /** Where a page item stands in time: its newest member's stamp. */
    protected function sliceAnchor(?GroupSlice $slice): ?string
    {
        $at = $slice?->members->first()?->published_at;

        return $at === null ? null : $this->normalizeTimestamp($at);
    }

    /**
     * The stamp of the stored row just above this page: read from a
     * forward cursor, else by reading that one row.
     */
    protected function anchorAbove(FeedPage $page): ?string
    {
        if ($this->offset === 0 && ! $this->readsBackward()) {
            $parameters = $this->decodedCursor()?->toArray() ?? [];
            $at = $parameters['latest'] ?? $parameters[$this->activityModel()->getTable().'.published_at'] ?? null;

            return $at === null ? null : $this->normalizeTimestamp($at);
        }

        $above = (clone $this)->withoutMoments()->limit(1);

        if ($this->offset > 0) {
            $above->cursor = null;
            $above->offset = $this->offset - 1;
        } else {
            $above->cursor = $page->prevCursor();
        }

        return $this->sliceAnchor($above->read()->slices()->first());
    }

    /**
     * The feed's filters, as they apply to a moment: a verbless moment
     * passes; one with a verb meets the verb filters and objectType().
     * Role scope is the source's own.
     *
     * @return Closure(Activity): bool
     */
    protected function admitsMoment(): Closure
    {
        return function (Activity $moment): bool {
            if ($moment->verb === null) {
                return true;
            }

            if ($this->verb !== null && $moment->verb !== $this->verb) {
                return false;
            }

            foreach ($this->roleTypes as $filter) {
                if (! in_array($moment->{$filter['role'].'_type'}, $filter['types'], true)) {
                    return false;
                }
            }

            return $this->verbFilter?->admits((string) $moment->verb) ?? true;
        };
    }

    /**
     * One page from a source read in memory: the same filters, grouping,
     * ordering and cursor rules, answered without a query.
     */
    protected function sourcePage(Carbon $now, FeedSource $source): FeedPage
    {
        $name = (string) $this->sourceName;

        match (true) {
            $this->involving !== null => throw FeedMisconfigured::unsupportedBySource($name, 'involving()'),
            $this->involvingTypes !== [] => throw FeedMisconfigured::unsupportedBySource($name, 'involvingType()'),
            $this->callbacks !== [] => throw FeedMisconfigured::unsupportedBySource($name, 'query()'),
            $this->hidden !== [] => throw FeedMisconfigured::unsupportedBySource($name, 'hide()'),
            default => null,
        };

        [$slices, $next, $prev] = (new SourceRead(
            $source, $this->admitsActivity($now), $this->shouldGroup(), $this->limit, $this->cursor, $this->childrenLimit(), $this->offset, $this->keepsOrder(), $this->groupsByContext(), $this->sourceMembersOf(),
        ))->page();

        return new FeedPage($slices, $next, $this->presenter(), prevCursor: $prev);
    }

    /**
     * filteredActivities(), as a test of one activity.
     *
     * @return Closure(Activity): bool
     */
    protected function admitsActivity(Carbon $now): Closure
    {
        $now = Chronology::stamp($now);

        $scheduled = $this->hidesScheduled();

        return function (Activity $activity) use ($now, $scheduled): bool {
            // A dateless source item is always admitted: it is true now.
            if ($scheduled && $activity->published_at !== null && Chronology::stamp($activity->published_at) > $now) {
                return false;
            }

            foreach ($this->roles as $role => $value) {
                if (! $this->plays($activity, $role, $value)) {
                    return false;
                }
            }

            if ($this->verb !== null && $activity->verb !== $this->verb) {
                return false;
            }

            foreach ($this->roleTypes as $filter) {
                if (! in_array($activity->{$filter['role'].'_type'}, $filter['types'], true)) {
                    return false;
                }
            }

            return $this->verbFilter?->admits((string) $activity->verb) ?? true;
        };
    }

    /** Whether a source read keeps the source's order instead of sorting newest first. */
    protected function keepsOrder(): bool
    {
        return $this->source instanceof ArraySource && $this->source->inOrder;
    }

    /** Whether a source read folds the items naming one context into one group. */
    protected function groupsByContext(): bool
    {
        return false;
    }

    /**
     * The [axis, hash] of the one group a source read reads the members of,
     * or null for a feed.
     *
     * @return array{string, string}|null
     */
    protected function sourceMembersOf(): ?array
    {
        return null;
    }

    /** Whether a source read hides items dated in the future, as the database hides scheduled activities. */
    protected function hidesScheduled(): bool
    {
        return true;
    }

    /** Whether the model, or the party a string names, plays this role in the activity. */
    protected function plays(Activity $activity, string $role, Model|string $value): bool
    {
        $type = $activity->{"{$role}_type"};
        $id = (string) $activity->{"{$role}_id"};

        if (is_string($value)) {
            return $type === Entry::partyAlias() && in_array($id, [$value, Entry::partyKey($value)], true);
        }

        if ($type !== $value->getMorphClass()) {
            return false;
        }

        // A party from a source is filed under its key; a stored one under its id.
        return $id === MorphKeyType::value($value->getKey())
            || ($value instanceof Party && $id === (string) $value->getAttribute('key'));
    }

    /** Remember a party name, so an unknown one empties the read even once rebound. */
    protected function named(Model|string $model): Model|string
    {
        if (is_string($model)) {
            $this->names[$model] = true;
        }

        return $model;
    }

    /**
     * A string names a Party. On the read path this LOOKS UP only — a query
     * must never create rows — so an unknown name matches nothing.
     */
    protected function resolve(Model|string $model): ?Model
    {
        if (! is_string($model)) {
            return $model;
        }

        if (array_key_exists($model, $this->parties)) {
            return $this->parties[$model];
        }

        $party = config('storyfeed.models.party', Party::class);

        return $this->parties[$model] = $party::find($model);
    }

    protected function shouldGroup(): bool
    {
        // Kept order never groups: a group would move items out of it. Only
        // an explicit live() says otherwise, and that is a contradiction.
        if ($this->keepsOrder()) {
            if ($this->mode === 'live') {
                throw new InvalidArgumentException(sprintf(
                    'The [%s] feed is kept in order, so it cannot read live(): grouping would move entries out of the order given. Drop live(), or the order.',
                    $this->sourceName,
                ));
            }

            return false;
        }

        return $this->mode() !== 'log'
            && ! is_a(config('storyfeed.grouping.strategy'), NullStrategy::class, true);
    }

    /**
     * NO EMPTY PAGE MID-FEED (2026-09-22). A read that drops every slice (see
     * groupedSlices()) follows its own cursor and reads again, so a reader
     * never has to loop: an empty page means the end of the feed. The one
     * exception is the bound — MAX_EMPTY_HOPS further reads, all emptied —
     * which only a pathological pruning burst can reach; the page then comes
     * back empty with the last cursor reached, still well-formed and still
     * resumable.
     *
     * `log()` cannot drop: it selects and hydrates in one query.
     */
    protected function groupedPage(Carbon $now): FeedPage
    {
        $cursor = $this->cursor;
        $offset = $this->offset;

        try {
            for ($hop = 0; ; $hop++) {
                [$slices, $next, $prev] = $this->groupedSlices($now);

                // Reading backward, the empty page is skipped towards newer items.
                $onward = $this->readsBackward() ? $prev : $next;

                if ($slices->isNotEmpty() || $onward === null || $hop === self::MAX_EMPTY_HOPS) {
                    return new FeedPage($slices, $next, $this->presenter(), SyncToken::current(), $prev);
                }

                // The cursor already stands past the skipped items.
                $this->cursor = $onward;
                $this->offset = 0;
            }
        } finally {
            // The builder is reusable; hopping must not move the caller's cursor.
            $this->cursor = $cursor;
            $this->offset = $offset;
        }
    }

    /**
     * One read: phase 1 selects the page, phase 2 hydrates it.
     *
     * @return array{Collection<int, GroupSlice>, string|null, string|null} slices, next cursor, previous cursor
     */
    protected function groupedSlices(Carbon $now): array
    {
        // An offset page selects everything up to its end, then skips.
        $limit = $this->limit;
        $this->limit += $this->offset;

        try {
            $candidates = $this->selectItems($now);
        } finally {
            $this->limit = $limit;
        }

        $more = $candidates->count() > $this->offset + $this->limit;
        $candidates = $candidates->slice($this->offset, $this->limit)->values();

        // A backward read arrives nearest first; the page reads newest first.
        $before = $this->readsBackward();

        if ($before) {
            $candidates = $candidates->reverse()->values();
        }

        [$next, $prev] = $this->pageCursors(
            $before, $more,
            fn (bool $back) => $this->encodeCursor($back ? $candidates->first() : $candidates->last(), $back),
        );

        $groups = $candidates->filter(fn (FeedCandidate $candidate) => $candidate->isGroup())->values();

        $slices = $this->groupSlices($now, $candidates, $groups);

        return [$slices, $next, $prev];
    }

    /** Whether the cursor in hand pages towards newer items. */
    protected function readsBackward(): bool
    {
        return $this->decodedCursor()?->pointsToPreviousItems() ?? false;
    }

    /**
     * The cursors around a page, as Laravel's CursorPaginator sets them:
     * a page read forward from a cursor can go back; a page read backward
     * can always go forward again, having come from there.
     *
     * @param  Closure(bool): ?string  $at  the cursor at the page's first (`true`) or last (`false`) item
     * @return array{?string, ?string} next, previous
     */
    protected function pageCursors(bool $before, bool $more, Closure $at): array
    {
        if ($before) {
            return [$at(false), $more ? $at(true) : null];
        }

        return [$more ? $at(false) : null, $this->decodedCursor() === null ? null : $at(true)];
    }

    /**
     * Phase 2 for live: one slice per selected group, members and distinct
     * counts fetched for the page's groups only.
     *
     * @param  Collection<int, FeedCandidate>  $candidates
     * @param  Collection<int, FeedCandidate>  $groups
     * @return Collection<int, GroupSlice>
     */
    protected function groupSlices(Carbon $now, Collection $candidates, Collection $groups): Collection
    {
        $members = $this->fetchMembers($now, $groups);
        ['distinct' => $distinct, 'tombstoned' => $tombstoned, 'featured' => $featured] = $this->countDistinctRoles($now, $groups);

        // Only the chosen page's solos, not every solo the window read.
        $this->loadSnapshots($candidates->pluck('activity')->filter()->concat($members->flatten(1)));

        $slices = $candidates->map(function (FeedCandidate $candidate) use ($members, $distinct, $tombstoned, $featured): GroupSlice {
            if ($candidate->activity !== null) {
                return GroupSlice::solo($candidate->activity);
            }

            $key = $this->groupKey($candidate);

            return GroupSlice::group(
                (string) $candidate->axis,
                (string) $candidate->hash,
                $candidate->count,
                $members->get($key) ?? $this->activityModel()->newCollection(),
                $distinct[$key] ?? [],
                $tombstoned[$key] ?? [],
                $featured[$key] ?? [],
            );
        })
            // PHASE 2 IS AUTHORITATIVE (observed in production on 2026-08-12).
            // The two phases run as separate queries, so a
            // candidate selected in phase 1 can have its activities deleted
            // before phase 2 hydrates them — a real race, not a bad state:
            // both phases share one soft-delete scope, so deleting up front
            // stays consistent and cannot reproduce it. It occurred
            // during the shape-column drift, when an every-5-minute trickle
            // was taking the ORPHAN delete path over a 200-row budget while
            // open tabs refreshed every 10 seconds.
            //
            // An empty slice took down the WHOLE render, two ways: count == 1
            // (no HAVING floor in groupStream, so it happens) fails
            // isGroup() and passes null into activityNode(); count > 1
            // reaches groupNode() and dies on the head member. Guarding one
            // presenter line would have left the other crash live, so the
            // drop belongs here, at the boundary — and activityNode() keeps
            // its non-nullable Activity instead of pushing the empty case
            // into every caller.
            //
            // Dropping is the honest answer, not hiding: the activities are
            // genuinely gone, so omitting their node degrades gracefully the
            // way a missing snapshot does. `$next` is already computed above
            // from the unfiltered candidates, so pagination neither skips a
            // page nor stalls. A read that drops every slice is not returned
            // empty: groupedPage() follows `$next` and reads again.
            ->reject(fn (GroupSlice $slice) => $slice->members->isEmpty())
            ->values();

        return $slices;
    }

    /**
     * A compact internal ordinal for each group or crowd. It is translated
     * back to the existing group key after SQL; returned IDs never change.
     *
     * @param  Collection<int, FeedCandidate>  $groups
     * @param  array<string, string>  $units
     * @return array{0: string, 1: list<string>}
     */
    protected function unitColumn(Collection $groups, array $units): array
    {
        $groupings = $this->groupingModel()->getTable();
        $grammar = $this->groupingModel()->getConnection()->getQueryGrammar();
        $bucket = $grammar->wrapTable($groupings).'.'.$grammar->wrap('bucket');
        $hash = $grammar->wrapTable($groupings).'.'.$grammar->wrap('hash');
        $ordinals = array_flip(array_values(array_unique($units)));
        $oneBucket = $groups->pluck('axis')->unique()->count() === 1;
        $sql = $oneBucket ? "case {$hash}" : 'case';
        $bindings = [];
        foreach ($groups as $group) {
            $sql .= ($oneBucket ? ' when ? then ' : " when {$bucket} = ? and {$hash} = ? then ").$ordinals[$units[$this->groupKey($group)]];
            if (! $oneBucket) {
                $bindings[] = (string) $group->axis;
            }
            $bindings[] = (string) $group->hash;
        }

        return [$sql.' end', $bindings];
    }

    /**
     * A presenter that knows which feed it is presenting — a copy, so a
     * container singleton could never carry one page's name into the next.
     */
    protected function presenter(): NodePresenter
    {
        return app(NodePresenter::class)->forFeed($this->feed)->withSamples($this->samples)->withChildren($this->children)->withModels($this->remembered);
    }

    protected function logPage(Carbon $now): FeedPage
    {
        $activities = $this->activityModel()->getTable();
        $groupings = $this->groupingModel()->getTable();

        $cursor = $this->logCursorState($activities);

        // The same keyset predicate `cursorPaginate()` would build, applied by
        // hand: the paginator stringifies a Carbon parameter through
        // `__toString()`, which is whole seconds, so a cursor minted from a row
        // at `.400000` would point at `.000000` and the next page would skip or
        // repeat every row in between. The parameter names are the ones the
        // paginator used, so a cursor minted before this method existed still
        // decodes and still lands where it was minted.
        // Flat is the atomic timeline: composite MEMBERS appear, the
        // object-less parent STORY does not (its self-row marks it). A
        // scalar probe, not NOT EXISTS: MariaDB 12 turned that into an
        // antijoin over every composite row in history, 830ms a page at
        // three million activities.
        $parent = $this->groupingModel()->getConnection()->query()
            ->selectRaw('1')
            ->from($groupings)
            ->whereColumn("{$groupings}.activity_id", "{$activities}.id")
            ->where("{$groupings}.bucket", 'composite')
            ->whereColumn("{$groupings}.hash", "{$activities}.uid")
            ->limit(1);
        $rows = $this->filteredActivities($now)
            ->whereRaw('('.$parent->toSql().') is null', $parent->getBindings())
            ->tap(fn (ActivityBuilder $q) => $this->keysetPage($q, $activities, $cursor, $this->timeline()));

        return $this->activityPage($rows->get(), $activities);
    }

    /**
     * Newest first, after the cursor's (published_at, id), one row past the
     * page so its end is known. A backward cursor reads the mirror image.
     *
     * @param  ActivityBuilder<Activity>  $query
     * @param  array{published_at: string, id: int|string, before: bool}|null  $cursor
     * @param  array{string, string}|null  $timeline  the (published_at, id) columns; the activity's own by default
     */
    protected function keysetPage(ActivityBuilder $query, string $activities, ?array $cursor, ?array $timeline = null): void
    {
        [$publishedAt, $id] = $timeline ?? ["{$activities}.published_at", "{$activities}.id"];

        // Backward: the rows before the cursor, nearest first (activityPage() turns them round).
        $before = $cursor['before'] ?? false;

        $query
            ->when($cursor !== null, fn (ActivityBuilder $q) => $q->where(fn (ActivityBuilder $after) => $after
                ->where($publishedAt, $before ? '>' : '<', $cursor['published_at'])
                ->orWhere(fn (ActivityBuilder $tie) => $tie
                    ->where($publishedAt, '=', $cursor['published_at'])
                    ->where($id, $before ? '>' : '<', $cursor['id']))))
            ->orderBy($publishedAt, $before ? 'asc' : 'desc')
            ->orderBy($id, $before ? 'asc' : 'desc')
            ->when($this->offset > 0, fn (ActivityBuilder $q) => $q->offset($this->offset))
            ->limit($this->limit + 1);
    }

    /**
     * Every role's cached snapshot for these activities in one query, where
     * eager loading the cached relations runs one per filled role (#121).
     * Each relation ends up loaded, null when its column is.
     *
     * @param  iterable<int, Activity>  $activities
     */
    protected function loadSnapshots(iterable $activities): void
    {
        $activities = Collection::make($activities);

        if (! ($first = $activities->first()) instanceof Activity) {
            return;
        }

        /** @var array<string, BelongsTo<Model, Activity>> $relations */
        $relations = Relation::noConstraints(fn () => array_combine(
            ActivityRoles::cachedRelations(),
            array_map(fn (string $name) => $first->{$name}(), ActivityRoles::cachedRelations()),
        ));
        $query = reset($relations)->getQuery();

        // Each activity's snapshot keys, read once: an attribute read through
        // Eloquent costs more than the rest of this loop (#268).
        $keys = $activities->map(fn (Activity $activity) => array_map(
            fn (BelongsTo $relation) => $activity->getAttribute($relation->getForeignKeyName()),
            $relations,
        ));
        $ids = $keys->flatten()->filter(fn (mixed $id) => $id !== null)->unique()->values();

        $snapshots = $ids->isEmpty()
            ? Collection::make()
            : $query->whereKey($ids->all())->get()->keyBy(fn (Model $snapshot) => (string) $snapshot->getKey());

        foreach ($activities as $n => $activity) {
            foreach ($keys[$n] as $name => $id) {
                $activity->setRelation($name, $id === null ? null : $snapshots->get((string) $id));
            }
        }
    }

    /**
     * A keyset page of activity nodes, its cursor minted from the last row.
     *
     * @param  EloquentCollection<int, Activity>  $rows
     */
    protected function activityPage(EloquentCollection $rows, string $activities): FeedPage
    {
        $more = $rows->count() > $this->limit;
        $page = $rows->take($this->limit);
        $cursor = $this->logCursorState($activities);
        $before = $cursor['before'] ?? false;

        // A backward read arrives nearest first; the page reads newest first.
        if ($before) {
            $page = $page->reverse()->values();
        }

        $this->loadSnapshots($page);

        $slices = $page->map(fn (Activity $activity) => GroupSlice::solo($activity));

        [$next, $prev] = $this->pageCursors($before, $more, function (bool $back) use ($page, $activities) {
            /** @var Activity|null $row */
            $row = $back ? $page->first() : $page->last();

            return $row === null ? null : (new Cursor([
                "{$activities}.published_at" => $this->normalizeTimestamp($row->published_at),
                "{$activities}.id" => $row->getKey(),
                ...$this->cursorScope(),
            ], ! $back))->encode();
        });

        return new FeedPage(Collection::make($slices->all()), $next, $this->presenter(), SyncToken::current(), $prev);
    }

    /**
     * The flat timeline's cursor: the keyset `cursorPaginate()` minted, read
     * back under the same names. Not contract — see cursorState().
     *
     * @return array{published_at: string, id: int|string, before: bool}|null
     */
    protected function logCursorState(string $activities): ?array
    {
        $cursor = $this->decodedCursor();

        if ($cursor === null) {
            return null;
        }

        $parameters = $cursor->toArray();

        if (! isset($parameters["{$activities}.published_at"], $parameters["{$activities}.id"])) {
            return null;
        }

        return [
            'published_at' => $this->normalizeTimestamp($parameters["{$activities}.published_at"]),
            'id' => $parameters["{$activities}.id"],
            'before' => $cursor->pointsToPreviousItems(),
        ];
    }

    /**
     * Phase 1 — select one page of FEED ITEMS by merging the grouped and solo
     * streams. Ordering is total by construction: (latest DESC, stream rank
     * ASC, then a PER-STREAM tiebreak — groups by highest member id DESC and
     * then (axis, hash) ASC, solos by id DESC), which is what makes the
     * cursor deterministic when several items share a MAX(published_at) —
     * routine on bulk imports.
     *
     * Rank keeps the streams apart: every group sorts before every solo at a
     * shared timestamp, so a group is never tiebroken against a solo and
     * each stream only has to agree with its own SQL and its own cursor
     * predicate.
     *
     * Solos descend (2026-08-26) because THAT tiebreak means something: id
     * DESC is newest-first, the same order `logPage()` has always used. While
     * it ascended, two activities published in the same second came back one
     * way round in `log()` and the other way round in `live()` — nothing
     * nondeterministic, an exact REVERSAL on a mode switch, which is why a
     * consumer's rename test flipped rather than flickered when they turned
     * grouping on. On an audit surface "which happened first" is the question,
     * and rows sharing a timestamp are routine on seeds and imports.
     *
     * Groups break ties on their highest member id, descending, since #104
     * (2026-10-11). For a group of one that IS the activity's id, so a group
     * of one and the same row read through log() agree on order; until then
     * groups tiebroke on (axis, hash) ascending, and two consumers merging
     * rows with their own copied log()'s order and got it wrong. The highest
     * id is the newest member's whenever ids follow publish order, and costs
     * one more column on the aggregate where the newest member's own id
     * would cost a second pass. (axis, hash) ascending stays as the last
     * word: an activity can win more than one group with curation off, so
     * two groups can share a highest id.
     *
     * Since timestamps carry microseconds (W123, 2026-09-10) a tie is a
     * genuinely simultaneous pair — or a bulk import that stamped one instant
     * across a batch — rather than anything published in the same second.
     * The tiebreak still has to be total and still has to agree with its own
     * cursor predicate; it just decides far less often.
     *
     * @return Collection<int, FeedCandidate>
     */
    protected function selectItems(Carbon $now): Collection
    {
        $cursor = $this->cursorState();

        if ($cursor['before'] ?? false) {
            return $this->itemsBefore($now, $cursor);
        }

        $ceiling = $cursor['latest'] ?? null;
        $groups = $solos = Collection::make();
        $tried = null;

        foreach ($this->windowDepths() as $depth) {
            $floor = $depth === null ? null : $this->windowFloor($now, $ceiling, $depth);

            // A deeper depth can land on the floor the last one found, when
            // the activities between them share its instant (a bulk import,
            // a seeded history). The floor is inclusive, so that window is
            // the one just read, and it comes up short again: widen without
            // reading it twice (#254).
            if ($floor !== null && $floor === $tried) {
                continue;
            }

            $tried = $floor;
            $groups = $this->groupAggregate($now, $cursor, $floor, $floor === null ? null : $ceiling, $ceiling === null ? $depth : null)
                ->map(fn (object $row) => FeedCandidate::group(
                    $this->normalizeTimestamp($row->latest), (string) $row->bucket,
                    (string) $row->hash, (int) $row->members, $row->last_id,
                ));
            $solos = $this->soloStream($now, $cursor, $floor, $floor === null ? $ceiling : null, $depth);

            // The PAGE is the merged stream. In a busy Summary day there
            // may be only 24 person groups, but those plus solos already
            // fill 30 items. Requiring 31 groups alone widens needlessly.
            // A full merged window has exact latests and includes every
            // tie at its floor; anything older ranks below its lookahead.
            if ($floor === null || $groups->count() + $solos->count() > $this->limit) {
                break;
            }
        }

        $candidates = $groups
            ->concat($solos)
            ->sort(fn (FeedCandidate $a, FeedCandidate $b): int => strcmp($b->latest, $a->latest)
                ?: ($this->rank($a) <=> $this->rank($b))
                ?: $this->compareTiebreak($a, $b))
            ->values();

        if ($floor !== null) {
            $pageGroups = $candidates->take($this->limit)->filter(fn (FeedCandidate $item) => $item->isGroup())->values();
            $counts = $this->recountMembers($now, $pageGroups)->keyBy(fn (FeedCandidate $group) => $this->groupKey($group));
            $candidates = $candidates->map(fn (FeedCandidate $item) => $item->isGroup() ? ($counts->get($this->groupKey($item)) ?? $item) : $item);
        }

        return $candidates;
    }

    /**
     * The items before a cursor in the merged order, NEAREST FIRST: the
     * forward comparator, reversed. Unwindowed — the window is an
     * optimisation of the forward read's cheap common case, and a backward
     * page is a deep link or a jump, not the hot path. Every group is
     * aggregated over all its eligible members, so a group that spans the
     * cursor is the node the forward pass produced, at the same position.
     *
     * @param  array{latest: string, rank: int, axis: string|null, hash: string|null, id: int|string|null, before: bool}  $cursor
     * @return Collection<int, FeedCandidate>
     */
    protected function itemsBefore(Carbon $now, array $cursor): Collection
    {
        $groups = $this->groupAggregate($now, $cursor, null, null)
            ->map(fn (object $row) => FeedCandidate::group(
                $this->normalizeTimestamp($row->latest), (string) $row->bucket,
                (string) $row->hash, (int) $row->members, $row->last_id,
            ));

        return $groups
            ->concat($this->soloStream($now, $cursor))
            ->sort(fn (FeedCandidate $a, FeedCandidate $b): int => strcmp($a->latest, $b->latest)
                ?: ($this->rank($b) <=> $this->rank($a))
                ?: $this->compareTiebreak($b, $a))
            ->values();
    }

    protected function rank(FeedCandidate $candidate): int
    {
        return $candidate->isGroup() ? self::RANK_GROUP : self::RANK_SOLO;
    }

    /**
     * Only ever called for candidates of the same stream — the rank
     * comparison has already separated the two.
     *
     * Groups compare on highest member id, descending, then (axis, hash),
     * matching the SQL tuple comparison in the cursor predicate exactly. Comparing on hash alone would assume no
     * two axes can ever produce the same hash string — true in practice,
     * but nothing enforces it.
     */
    protected function compareTiebreak(FeedCandidate $a, FeedCandidate $b): int
    {
        if ($a->hash !== null && $b->hash !== null) {
            return ($b->id <=> $a->id) ?: strcmp((string) $a->axis, (string) $b->axis) ?: strcmp($a->hash, $b->hash);
        }

        if ($a->activity !== null && $b->activity !== null) {
            return $b->activity->getKey() <=> $a->activity->getKey();
        }

        return 0;
    }

    /**
     * @param  array{latest: string, rank: int, axis: string|null, hash: string|null, id: int|string|null, before?: bool}|null  $cursor
     * @return Collection<int, FeedCandidate>
     */
    protected function groupStream(Carbon $now, ?array $cursor): Collection
    {
        // THE AGGREGATE IS PAID PER ELIGIBLE ACTIVITY, NOT PER PAGE. Grouping
        // by hash means joining every eligible activity to its winning
        // grouping row before a single group can be ranked; on MySQL 8.4 at
        // 50k activities that join was ~250ms of a ~300ms query, and no index
        // moves it (W103, 2026-09-09). A cursor does not help either: the
        // HAVING predicate filters groups AFTER the aggregate, so page 100
        // costs what page 1 costs.
        //
        // So the aggregate runs over a WINDOW of recent history first, and
        // only widens when the window comes up short. The window is exact,
        // not approximate, by this argument: a group's MAX(published_at) is
        // the published_at of its newest member, so every group whose newest
        // member lies inside [floor, ceiling] appears in the windowed
        // aggregate with its TRUE latest; every group that does not appear
        // has latest < floor, which sorts after every group that does. If
        // the window yields a full page (limit + 1 rows, so `more` is known),
        // nothing below the floor could have ranked on it. If it does not,
        // widen and try again; the last depth is unbounded and is the
        // aggregate exactly as it always was.
        //
        // Two things the window changes that have to be put back:
        //
        //  - Members ABOVE the ceiling. The ceiling is the cursor's timestamp,
        //    and a group already shown on an earlier page can have older
        //    members inside this window, where the windowed MAX would fall
        //    below the cursor and pass the HAVING. Those groups are excluded
        //    by an antijoin on "any eligible member newer than the ceiling",
        //    which is exactly the condition under which the true latest
        //    fails the cursor predicate. Without a cursor there is no ceiling
        //    and nothing to exclude.
        //  - COUNT(*) inside the window undercounts a group whose older
        //    members lie below the floor, so a windowed page recounts its
        //    selected groups in one bounded query — the same shape
        //    countDistinctRoles() runs for the page's distinct counts.
        //
        // Measured on MySQL 8.4.11, a 50k-activity fixture, page size 30:
        // see docs/journal for the W114 numbers.
        $ceiling = $cursor['latest'] ?? null;
        $rows = Collection::make();
        $windowed = false;
        $tried = null;

        foreach ($this->windowDepths() as $depth) {
            $floor = $depth === null ? null : $this->windowFloor($now, $ceiling, $depth);

            // The window just read, read again: see selectItems() (#254).
            if ($floor !== null && $floor === $tried) {
                continue;
            }

            $tried = $floor;

            // A depth deeper than eligible history IS the unbounded read.
            $windowed = $floor !== null;

            $rows = $this->groupAggregate($now, $cursor, $windowed ? $floor : null, $windowed ? $ceiling : null, $ceiling === null ? $depth : null);

            if (! $windowed || $rows->count() > $this->limit) {
                break;
            }
        }

        $groups = $rows->map(fn (object $row) => FeedCandidate::group(
            $this->normalizeTimestamp($row->latest),
            (string) $row->bucket,
            (string) $row->hash,
            (int) $row->members,
            $row->last_id,
        ));

        return $windowed ? $this->recountMembers($now, $groups) : $groups;
    }

    /**
     * How many eligible activities, newest first, each windowed attempt of
     * the group aggregate covers; null is the unbounded aggregate and must
     * come last. Geometric so the retries together cost little more than the
     * read that finally succeeds. selectItems() accepts a full merged page,
     * so an all-solo feed can finish in the first window too.
     *
     * @return non-empty-list<int|null>
     */
    protected function windowDepths(): array
    {
        return [$this->limit * 16, $this->limit * 64, $this->limit * 256, $this->limit * 1024, null];
    }

    /**
     * The published_at of the `$depth`-th eligible activity at or below the
     * ceiling, newest first — the window's inclusive floor — or null when
     * eligible history is shallower than that, in which case no window is
     * needed.
     */
    protected function windowFloor(Carbon $now, ?string $ceiling, int $depth): ?string
    {
        $activities = $this->activityModel()->getTable();
        [$publishedAt, $id] = $this->timeline();

        $value = $this->filteredActivities($now)
            ->when($ceiling !== null, fn (ActivityBuilder $q) => $q->where($publishedAt, '<=', $ceiling))
            ->orderBy($publishedAt, 'desc')
            ->orderBy($id, 'desc')
            ->offset($depth - 1)
            ->limit(1)
            ->toBase()
            ->select($publishedAt)
            ->value($publishedAt);

        return $value === null ? null : $this->normalizeTimestamp($value);
    }

    /**
     * The group aggregate itself: winning grouping rows of eligible
     * activities, grouped by (bucket, hash), newest group first, with the
     * cursor applied as a HAVING over the aggregate. With both bounds null
     * this is the whole of history and needs no correction; with a window it
     * is the windowed read groupStream() describes, ceiling-excluded.
     *
     * `$within` is the depth whose window found no floor: eligible history
     * holds fewer activities than that, so capping the eligible set at it
     * drops nothing. It matters on PostgreSQL. The planner multiplies the
     * selectivities of entity_type and entity_id as if they were unrelated,
     * so a quiet entity whose id is common across types reads as thousands
     * of rows: at a million activities it estimated 17,450 for five, hashed
     * a sequential scan of feed_activities, and spent 190ms compiling JIT
     * for a cost it would never pay (374ms in all; 0.4ms with the cap).
     * Only the uncursored read can cap: under a cursor the aggregate also
     * counts members above the ceiling, which the floor did not.
     *
     * @param  array{latest: string, rank: int, axis: string|null, hash: string|null, id: int|string|null, before?: bool}|null  $cursor
     * @return Collection<int, \stdClass> rows of bucket, hash, latest, members
     */
    protected function groupAggregate(Carbon $now, ?array $cursor, ?string $floor, ?string $ceiling, ?int $within = null): Collection
    {
        $activities = $this->activityModel()->getTable();
        [$publishedAt, $id] = $this->timeline();
        $groupings = $this->groupingModel()->getTable();

        $grammar = $this->groupingModel()->getConnection()->getQueryGrammar();
        $bucketColumn = $grammar->wrapTable($groupings).'.'.$grammar->wrap('bucket');
        $hashColumn = $grammar->wrapTable($groupings).'.'.$grammar->wrap('hash');
        $latest = 'max(fa.fa_published)';
        // The highest member id: for a group of one, the activity's own id,
        // so a group of one orders as the same row does in log().
        $lastId = 'max('.$grammar->wrapTable($groupings).'.'.$grammar->wrap('activity_id').')';

        $filtered = $this->filteredActivities($now)
            ->when($floor !== null, fn (ActivityBuilder $q) => $q->where($publishedAt, '>=', $floor))
            ->when($ceiling !== null, fn (ActivityBuilder $q) => $q->where($publishedAt, '<=', $ceiling))
            ->when($floor === null && $within !== null, fn (ActivityBuilder $q) => $q
                ->orderBy($publishedAt, 'desc')->orderBy($id, 'desc')->limit($within))
            ->select(["{$activities}.id as fa_id", "{$activities}.published_at as fa_published"]);

        $query = $this->groupingModel()->newQuery();
        if ($this->groupingModel()->getConnection()->getDriverName() === 'sqlite') {
            // SQLite preserves CROSS JOIN order. Start with the eligible
            // activities, even when its generic range estimate prefers an
            // entire bucket: unwindowed, that walked every winner in history
            // to find a quiet entity's five activities (2.4s at one million).
            $query->fromSub($filtered, 'fa')->crossJoin($groupings)
                ->whereColumn("{$groupings}.activity_id", 'fa.fa_id');
        } else {
            $query->joinSub($filtered, 'fa', fn (JoinClause $join) => $join->on('fa.fa_id', '=', "{$groupings}.activity_id"));
        }

        if ($floor !== null) {
            // Discard irrelevant axes before materialization. This matters on
            // MySQL/MariaDB: wide bucket/hash columns across eight axes can
            // exceed the memory temporary-table budget even for a small window.
            if (! config('storyfeed.grouping.curate', true)) {
                $query->whereIn("{$groupings}.bucket", ['repeat', 'composite']);
            } else {
                $query->where(fn ($q) => $q->where("{$groupings}.winner", true)->orWhere("{$groupings}.bucket", 'repeat'));
            }

            // Materialize membership BEFORE the winner OR. Merely keeping
            // the activity window as a derived table still lets a planner
            // start with every winner/repeat in history and join the window
            // afterwards. This relation contains only recent memberships.
            $recent = (clone $query)->select([
                "{$groupings}.activity_id", "{$groupings}.bucket",
                "{$groupings}.hash", "{$groupings}.winner", 'fa.fa_published',
            ])->distinct();
            $query = $this->groupingModel()->newQuery()->fromSub($recent, $groupings);
            $latest = 'max('.$grammar->wrapTable($groupings).'.'.$grammar->wrap('fa_published').')';

        }

        $query = $query
            ->where($this->winning())
            ->groupBy("{$groupings}.bucket", "{$groupings}.hash")
            ->select(["{$groupings}.bucket", "{$groupings}.hash"])
            ->selectRaw("{$latest} as latest")
            ->selectRaw("{$lastId} as last_id")
            ->selectRaw('count(*) as members')
            ->toBase();

        // Groups rank before solos at an identical timestamp, so a solo
        // cursor has already consumed every group in that tie.
        // A backward read (`before`) is the mirror image: the groups the
        // forward predicate would NOT have returned after this cursor, taken
        // nearest first. Unwindowed, so the caller passes no floor or ceiling.
        $before = $cursor['before'] ?? false;

        if ($cursor !== null && $cursor['rank'] === self::RANK_GROUP) {
            $query->havingRaw(
                $before
                    ? "({$latest} > ? or ({$latest} = ? and ({$lastId} > ? or ({$lastId} = ? and ({$bucketColumn} < ? or ({$bucketColumn} = ? and {$hashColumn} < ?))))))"
                    : "({$latest} < ? or ({$latest} = ? and ({$lastId} < ? or ({$lastId} = ? and ({$bucketColumn} > ? or ({$bucketColumn} = ? and {$hashColumn} > ?))))))",
                [$cursor['latest'], $cursor['latest'], $cursor['id'], $cursor['id'], $cursor['axis'], $cursor['axis'], $cursor['hash']],
            );
        } elseif ($cursor !== null) {
            // A solo cursor has consumed the groups at its timestamp, so
            // going back, they are all still ahead of it.
            $query->havingRaw($before ? "{$latest} >= ?" : "{$latest} < ?", [$cursor['latest']]);
        }

        if ($ceiling === null) {
            return $query
                ->orderByRaw($before ? "{$latest} asc" : "{$latest} desc")
                ->orderByRaw($before ? "{$lastId} asc" : "{$lastId} desc")
                ->orderBy("{$groupings}.bucket", $before ? 'desc' : 'asc')
                ->orderBy("{$groupings}.hash", $before ? 'desc' : 'asc')
                ->limit($this->limit + 1)
                ->get();
        }

        // Windowed under a cursor: drop every group with an eligible member
        // newer than the ceiling — its true latest is above the cursor, and
        // it has already been paged. Wrapping (rather than a HAVING
        // subquery) keeps the correlated reference on plain derived-table
        // columns, which every supported grammar accepts.
        $newer = $this->winningMembers($now)
            ->whereColumn("{$groupings}.bucket", 'windowed.bucket')
            ->whereColumn("{$groupings}.hash", 'windowed.hash')
            ->where("{$activities}.published_at", '>', $ceiling)
            ->selectRaw('1')
            ->toBase();

        return $this->groupingModel()->getConnection()->query()
            ->fromSub($query, 'windowed')
            ->whereNotExists($newer)
            ->orderBy('latest', 'desc')
            ->orderBy('last_id', 'desc')
            ->orderBy('bucket')
            ->orderBy('hash')
            ->limit($this->limit + 1)
            ->get();
    }

    /**
     * The true member count of each selected group, replacing the windowed
     * COUNT(*) — bounded to the page's groups, like every other phase-2 read.
     *
     * @param  Collection<int, FeedCandidate>  $groups
     * @return Collection<int, FeedCandidate>
     */
    protected function recountMembers(Carbon $now, Collection $groups): Collection
    {
        if ($groups->isEmpty()) {
            return $groups;
        }

        $groupings = $this->groupingModel()->getTable();

        $counts = $this->selectedGroupMembers($now, $groups)
            ->toBase()
            ->groupBy("{$groupings}.bucket", "{$groupings}.hash")
            ->select(["{$groupings}.bucket", "{$groupings}.hash"])
            ->selectRaw('count(*) as members')
            ->get()
            ->keyBy(fn (object $row) => $row->bucket."\x1f".$row->hash);

        return $groups->map(fn (FeedCandidate $group) => FeedCandidate::group(
            $group->latest,
            (string) $group->axis,
            (string) $group->hash,
            (int) ($counts->get($this->groupKey($group))->members ?? $group->count),
            $group->id,
        ));
    }

    /**
     * The grouping predicate, applied wherever the groupings table is in
     * play.
     *
     * live: `winner = true` is the curated answer, and a row with NO winner
     * stamped anywhere for its activity falls back to `repeat` — so adopters
     * upgrade into the winner column with no backfill cliff
     * (`storyfeed:curate` settles history incrementally). An app with
     * `grouping.curate => false` keeps explicit composite claims and reads
     * repeats for everything else, ignoring inferred winners an earlier
     * curation run stamped. Composite parent self-rows have no winner and
     * never count as members.
     */
    protected function winning(?string $bucket = null): Closure
    {
        $groupings = $this->groupingModel()->getTable();

        $curate = config('storyfeed.grouping.curate', true);

        $probe = $this->groupingModel()->getConnection()->query()
            ->selectRaw('1')->from("{$groupings} as w")
            ->whereColumn('w.activity_id', "{$groupings}.activity_id")
            ->where('w.winner', true)
            ->when(! $curate, fn (QueryBuilder $claim) => $claim->where('w.bucket', 'composite'))
            ->limit(1);

        // A selected bucket is already known. Factor the general OR into
        // that bucket's predicate so a (bucket, hash) lookup stays selective.
        if ($bucket === 'repeat') {
            if (! $curate) {
                return fn ($query) => $query->whereRaw('('.$probe->toSql().') is null', $probe->getBindings());
            }

            return fn ($query) => $query->where(fn ($winner) => $winner
                ->where("{$groupings}.winner", true)
                ->orWhereRaw('('.$probe->toSql().') is null', $probe->getBindings()));
        }
        if ($bucket !== null) {
            return fn ($query) => $query->where("{$groupings}.winner", true)
                ->when(! $curate, fn ($claim) => $claim->where("{$groupings}.bucket", 'composite'));
        }

        return function ($query) use ($groupings, $curate, $probe) {
            $query->where(fn ($winner) => $winner
                ->where("{$groupings}.winner", true)
                ->when(! $curate, fn ($claim) => $claim->where("{$groupings}.bucket", 'composite')))
                ->orWhere(fn ($fallback) => $fallback
                    ->where("{$groupings}.bucket", 'repeat')
                    // A scalar 1-or-null probe has the same truth table as
                    // NOT EXISTS. It also keeps MariaDB from materializing
                    // every historical winner for this bounded page.
                    ->whereRaw('('.$probe->toSql().') is null', $probe->getBindings()));
        };
    }

    /**
     * `winning()` re-expressed as the disjuncts of an ANTIJOIN — the shapes
     * whose ABSENCE makes an activity solo. Each returned closure narrows a
     * subquery already correlated to the activity; an activity is solo when
     * every one of them finds nothing.
     *
     * The rewrite rests on two equivalences, both exact:
     *
     * 1. `NOT EXISTS(P1 OR P2)` ≡ `NOT EXISTS(P1) AND NOT EXISTS(P2)`.
     *    Universally true, and what splits either mode's predicate in two.
     *
     * 2. In the live branch the second disjunct is
     *    `bucket = 'repeat' AND NOT EXISTS(w: eligible winner)` — but it is
     *    only ever evaluated alongside the first, `NOT EXISTS(eligible winner)`,
     *    which already guarantees this activity has no eligible winner
     *    (only composite claims when curation is off). So the nested
     *    subquery is TRUE by construction here and drops out, leaving a
     *    bare `bucket = 'repeat'`. The nested lookup is
     *    load-bearing inside `winning()`, where a row is judged on its own;
     *    it is redundant only under the negation, which is why this lives
     *    apart from `winning()` rather than replacing it.
     *
     * Kept beside `winning()` deliberately: these two must agree, and a
     * reader changing one has to see the other. Any new disjunct in
     * `winning()` needs its mirror image here or activities start vanishing
     * from the read path — the one thing this package promises never happens.
     *
     * @return list<Closure(QueryBuilder): QueryBuilder>
     */
    protected function notSolo(): array
    {
        $groupings = $this->groupingModel()->getTable();

        $curate = config('storyfeed.grouping.curate', true);

        return [
            fn (QueryBuilder $sub) => $sub->where("{$groupings}.winner", true)
                ->when(! $curate, fn (QueryBuilder $claim) => $claim->where("{$groupings}.bucket", 'composite')),
            fn (QueryBuilder $sub) => $sub->where("{$groupings}.bucket", 'repeat'),
        ];
    }

    /**
     * Activities carrying no winning grouping row at all (legacy, imported,
     * or awaiting the trickle). Their presence here is what keeps graceful
     * degradation true: the read path never hides an activity.
     *
     * @param  array{latest: string, rank: int, axis: string|null, hash: string|null, id: int|string|null, before?: bool}|null  $cursor
     * @return Collection<int, FeedCandidate>
     */
    protected function soloStream(Carbon $now, ?array $cursor, ?string $floor = null, ?string $ceiling = null, ?int $within = null): Collection
    {
        $activities = $this->activityModel()->getTable();
        [$publishedAt, $id] = $this->timeline();
        $groupings = $this->groupingModel()->getTable();

        $query = $this->filteredActivities($now)
            ->when($floor !== null, fn (ActivityBuilder $q) => $q->where($publishedAt, '>=', $floor));

        // The cap groupAggregate() takes, for the same misestimate (#162).
        // No floor at `$within` means eligible history at or below the
        // ceiling holds fewer activities than that, so the cap drops nothing;
        // it only tells PostgreSQL the read is small, which keeps a quiet
        // entity's 30-row probe under the JIT thresholds. Wrapped in a derived
        // table because MySQL refuses LIMIT inside IN.
        if ($floor === null && $within !== null) {
            $eligible = $this->filteredActivities($now)
                ->when($ceiling !== null, fn (ActivityBuilder $q) => $q->where($publishedAt, '<=', $ceiling))
                ->orderBy($publishedAt, 'desc')->orderBy($id, 'desc')->limit($within)
                ->toBase()->select("{$activities}.id as eligible_id");
            $query->whereIn("{$activities}.id", fn (QueryBuilder $in) => $in->fromSub($eligible, 'eligible')->select('eligible.eligible_id'));
        }

        // "Has no winning grouping row", SPLIT INTO ONE ANTIJOIN PER DISJUNCT
        // rather than one antijoin over `winning()`. See notSolo() for why the
        // split is exactly equivalent; this is the measured half of it.
        //
        // MEASURED ON MYSQL 8.4.11, 50k activities, page 1: 263ms -> 109ms,
        // taking the whole page from 689ms to 529ms (W103, 2026-09-09, see
        // docs/held/w103-groupstream.md). This query proves a NEGATIVE over
        // history, so it is at its most expensive when every activity IS
        // curated and it returns nothing — the healthy steady state, and the
        // read every page load pays for. The single `where($this->winning())`
        // form put an OR and a correlated subquery inside the antijoin, which
        // blocks a covering index: MySQL read ~5 grouping ROWS per activity
        // from the clustered index, 50,000 times. Split, each disjunct is a
        // covering index lookup on an existing index, and the first one that
        // matches short-circuits the rest.
        foreach ($this->notSolo() as $constraint) {
            $probe = $constraint($this->groupingModel()->getConnection()->query()
                ->selectRaw('1')->from($groupings)
                ->whereColumn("{$groupings}.activity_id", "{$activities}.id"))->limit(1);
            $query->whereRaw('('.$probe->toSql().') is null', $probe->getBindings());
        }

        $composites = $this->groupingModel()->getConnection()->query()
            ->selectRaw('1')->from("{$groupings} as composite_rows")
            ->whereColumn('composite_rows.activity_id', "{$activities}.id")
            ->where('composite_rows.bucket', 'composite')
            ->limit(1);

        // Backward (`before`): the mirror image, nearest first, unwindowed.
        $before = $cursor['before'] ?? false;
        $direction = $before ? 'asc' : 'desc';

        $query
            // Composite parents and members are never solo: the parent is
            // told by its cluster node, the members by their composite.
            ->whereRaw('('.$composites->toSql().') is null', $composites->getBindings())
            ->orderBy($publishedAt, $direction)
            ->orderBy($id, $direction)
            ->limit($this->limit + 1);

        if ($cursor !== null && $cursor['rank'] === self::RANK_SOLO) {
            $query->where(fn (ActivityBuilder $q) => $q
                ->where($publishedAt, $before ? '>' : '<', $cursor['latest'])
                ->orWhere(fn (ActivityBuilder $tie) => $tie
                    ->where($publishedAt, '=', $cursor['latest'])
                    ->where($id, $before ? '>' : '<', $cursor['id'])));
        } elseif ($cursor !== null) {
            // Every group at this timestamp is spent; solos in the tie remain.
            // Going back, the solos at it come after the group, so only the newer ones precede it.
            $query->where($publishedAt, $before ? '>' : '<=', $cursor['latest']);
        }

        return $query->get()->map(fn (Activity $activity) => FeedCandidate::solo(
            $this->normalizeTimestamp($activity->published_at),
            $activity,
        ));
    }

    /**
     * Phase 2 — members of the selected groups, newest first, capped per
     * group (per group and verb, `$byVerb`) by ROW_NUMBER() so one
     * 10k-member group cannot swamp a page.
     *
     * @param  Collection<int, FeedCandidate>  $groups
     * @return Collection<array-key, EloquentCollection<int, Activity>>
     */
    protected function fetchMembers(Carbon $now, Collection $groups): Collection
    {
        if ($groups->isEmpty()) {
            return Collection::make();
        }

        $activities = $this->activityModel()->getTable();
        $groupings = $this->groupingModel()->getTable();

        // Cap children independently for every selected group.
        $grammar = $this->activityModel()->getConnection()->getQueryGrammar();
        $groupKeys = $groups->mapWithKeys(fn (FeedCandidate $group) => [$this->groupKey($group) => $this->groupKey($group)])->all();
        [$groupOrdinal, $groupBindings] = $this->unitColumn($groups, $groupKeys);
        $partition = sprintf(
            'row_number() over (partition by %s order by %s desc, %s desc) as member_rank',
            $groupOrdinal,
            $grammar->wrapTable($activities).'.'.$grammar->wrap('published_at'),
            $grammar->wrapTable($activities).'.'.$grammar->wrap('id'),
        );

        $ranked = $this->selectedGroupMembers($now, $groups)
            ->select([
                "{$activities}.id as member_id",
                "{$activities}.published_at",
                "{$groupings}.".$this->groupingModel()->getKeyName().' as grouping_id',
            ])
            ->selectRaw($partition, $groupBindings);

        $rows = $this->activityModel()->getConnection()->query()
            ->fromSub($ranked, 'ranked')
            ->join("{$groupings} as selected_members", 'selected_members.'.$this->groupingModel()->getKeyName(), '=', 'ranked.grouping_id')
            ->select(['ranked.*', 'selected_members.bucket as group_bucket', 'selected_members.hash as group_hash'])
            ->where('member_rank', '<=', $this->childrenLimit())
            ->orderBy('published_at', 'desc')
            ->orderBy('member_id', 'desc')
            ->get();

        // Rank narrow identities, not wide activity/JSON rows. In MariaDB
        // the latter forces disk temporary tables for a dense Summary day.
        // Hydrate only capped members afterwards, retaining the ranked order.
        $activitiesById = $this->filteredActivities($now, bounded: true)->whereKey($rows->pluck('member_id')->all())
            ->select("{$activities}.*")
            ->get()->keyBy(fn (Activity $activity) => (string) $activity->getKey());
        $members = $this->activityModel()->newCollection();
        foreach ($rows as $row) {
            if ($activity = $activitiesById->get($row->member_id)) {
                // The same activity can appear in more than one winning
                // membership. Keep each row's aliases and model instance.
                $activity = clone $activity;
                $activity->setAttribute('group_bucket', $row->group_bucket);
                $activity->setAttribute('group_hash', $row->group_hash);
                $activity->setAttribute('member_rank', $row->member_rank);
                $members->push($activity);
            }
        }

        return $members->groupBy(fn (Activity $activity) => $activity->group_bucket."\x1f".$activity->group_hash);
    }

    /**
     * TRUE distinct counts per role per selected group — the source of the
     * payload's `distinct` block. They cannot be derived from `children`,
     * which is capped: a 200-actor group would otherwise report "and 22
     * more".
     *
     * One aggregate query for the whole page (#121). Its first branch
     * unpivots each member into one row per role with a cross join to the
     * role names, and keeps the distinct (group, role, entity) rows, because
     * multi-column COUNT(DISTINCT …) is not portable. The same rows count the
     * tombstones among them (the payload's `distinct_tombstoned`): a distinct
     * entity is tombstoned when its type is the tombstone alias, so it costs
     * a SUM, not another query.
     *
     * Its second branch counts, per featured role, the members whose featured
     * entity is filled (the payload's `distinct.featured`, and whether every
     * member features the same role), and how many of those are tombstones.
     * One query per role was measured at 30–40 ms of a 100 ms MySQL page at
     * 1M activities; see docs/journal/performance-timeline.md.
     *
     * @param  Collection<int, FeedCandidate>  $groups
     * @return array{distinct: array<string, array<string, int>>, tombstoned: array<string, array<string, int>>, featured: array<string, array<string, array{count: int, tombstoned: int}>>} groupKey => role => count
     */
    protected function countDistinctRoles(Carbon $now, Collection $groups): array
    {
        if ($groups->isEmpty()) {
            return ['distinct' => [], 'tombstoned' => [], 'featured' => []];
        }

        $activities = $this->activityModel()->getTable();
        $groupings = $this->groupingModel()->getTable();
        $connection = $this->activityModel()->getConnection();
        $grammar = $connection->getQueryGrammar();

        // Role names are package constants, inlined as literals: a bound
        // parameter in a FROM-less union has no type on PostgreSQL.
        $names = implode(' union all ', array_map(
            fn (string $role) => "select '{$role}' as role_name",
            ActivityRoles::GROUPABLE,
        ));

        // The member's entity in the joined role, as type and id columns.
        $column = function (array $roles, string $switch, string $suffix) use ($grammar, $activities): string {
            $case = 'case '.$switch;
            foreach ($roles as $role) {
                $case .= " when '{$role}' then ".$grammar->wrap("{$activities}.{$role}_{$suffix}");
            }

            return $case.' end';
        };

        $distinct = $this->selectedGroupMembers($now, $groups)
            ->crossJoinSub($names, 'roles')
            ->select([
                "{$groupings}.bucket as group_bucket",
                "{$groupings}.hash as group_hash",
            ])
            ->selectRaw("'distinct' as count_kind")
            ->selectRaw($grammar->wrap('roles.role_name').' as role_name')
            ->selectRaw($column(ActivityRoles::GROUPABLE, $grammar->wrap('roles.role_name'), 'type').' as entity_type')
            ->selectRaw($column(ActivityRoles::GROUPABLE, $grammar->wrap('roles.role_name'), 'id').' as entity_id')
            ->distinct()
            ->toBase();

        // The featured entity's type, read from whichever role the row features.
        $featured = $this->selectedGroupMembers($now, $groups)
            ->whereNotNull("{$activities}.featured")
            ->select([
                "{$groupings}.bucket as group_bucket",
                "{$groupings}.hash as group_hash",
            ])
            ->selectRaw("'featured' as count_kind")
            ->selectRaw($grammar->wrap("{$activities}.featured").' as role_name')
            ->selectRaw($column(ActivityRoles::PAYLOAD, $grammar->wrap("{$activities}.featured"), 'type').' as entity_type')
            ->selectRaw('null as entity_id')
            ->toBase();

        $rows = $connection->query()
            ->fromSub($distinct->unionAll($featured), 'd')
            ->whereNotNull('entity_type')
            ->groupBy('group_bucket', 'group_hash', 'count_kind', 'role_name')
            ->select(['group_bucket', 'group_hash', 'count_kind', 'role_name'])
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when entity_type = ? then 1 else 0 end) as tombstoned', [FeedTombstone::MORPH_ALIAS])
            ->get();

        $counts = [];
        $tombstoned = [];
        $featuredCounts = [];

        foreach ($rows as $row) {
            $key = $row->group_bucket."\x1f".$row->group_hash;
            $role = (string) $row->role_name;

            if ($row->count_kind === 'featured') {
                $featuredCounts[$key][$role] = ['count' => (int) $row->total, 'tombstoned' => (int) $row->tombstoned];
            } else {
                $counts[$key][$role] = (int) $row->total;
                $tombstoned[$key][$role] = (int) $row->tombstoned;
            }
        }

        return ['distinct' => $counts, 'tombstoned' => $tombstoned, 'featured' => $featuredCounts];
    }

    /**
     * The filtered activities belonging to the selected groups, joined to
     * their winning grouping row.
     *
     * @param  Collection<int, FeedCandidate>  $groups
     * @return ActivityBuilder<Activity>
     */
    protected function selectedGroupMembers(Carbon $now, Collection $groups): ActivityBuilder
    {
        $activities = $this->activityModel()->getTable();
        $groupings = $this->groupingModel()->getTable();

        // Factor winners into each selected bucket. A flat winner OR beside
        // the page's pair OR can choose every historical winner/bucket on
        // SQLite. Materializing wide grouping rows fixes that but spills
        // MariaDB's temporary tables at dense-day scale. These disjoint,
        // bucket-specific predicates can use the full hash indexes directly.
        return $this->filteredActivities($now, bounded: true)
            ->join($groupings, fn (JoinClause $join) => $join
                ->on("{$groupings}.activity_id", '=', "{$activities}.id"))
            ->where(function ($query) use ($groups, $groupings) {
                foreach ($groups->groupBy('axis') as $bucket => $members) {
                    $query->orWhere(fn ($pair) => $pair
                        ->where("{$groupings}.bucket", $bucket)
                        ->whereIn("{$groupings}.hash", $members->pluck('hash')->all())
                        ->where($this->winning((string) $bucket)));
                }
            });
    }

    /**
     * Every filtered activity joined to its winning grouping row(s) — the
     * membership relation both the page's phase-2 reads and the windowed
     * aggregate's ceiling exclusion are built on.
     *
     * @return ActivityBuilder<Activity>
     */
    protected function winningMembers(Carbon $now): ActivityBuilder
    {
        $activities = $this->activityModel()->getTable();
        $groupings = $this->groupingModel()->getTable();

        return $this->filteredActivities($now, bounded: true)
            ->join($groupings, fn (JoinClause $join) => $join
                ->on("{$groupings}.activity_id", '=', "{$activities}.id"))
            ->where($this->winning());
    }

    protected function groupKey(FeedCandidate $candidate): string
    {
        return $candidate->axis."\x1f".$candidate->hash;
    }

    protected function childrenLimit(): int
    {
        return (int) config('storyfeed.grouping.children_limit', 25);
    }

    /**
     * The (published_at, id) columns a timeline query orders, pages and
     * gates on: the participant row's copy when the read is involving()
     * scoped, so the entity index supplies the order (see InvolvingLookup).
     *
     * @return array{string, string}
     */
    protected function timeline(): array
    {
        $activities = $this->activityModel()->getTable();

        return $this->involving !== null
            ? InvolvingLookup::timeline()
            : ["{$activities}.published_at", "{$activities}.id"];
    }

    /**
     * @param  bool  $bounded  something else (group hashes, ids) already
     *                         narrows the query to a few rows
     * @return ActivityBuilder<Activity>
     */
    protected function filteredActivities(Carbon $now, bool $bounded = false): ActivityBuilder
    {
        $query = $this->activityModel()->newQuery()->published($now);

        // Filtering by a name nobody has used must match nothing — not
        // silently drop the filter and return the whole feed. Still joined
        // when the read orders on participants, so the timeline columns exist.
        foreach (array_keys($this->names) as $name) {
            if ($this->resolve($name) === null) {
                if ($this->involving !== null) {
                    (new InvolvingLookup('', '', true))->apply($query, Chronology::stamp($now), $bounded);
                }

                return $query->whereRaw('1 = 0');
            }
        }

        foreach ($this->roles as $role => $value) {
            $query->{$role}($this->resolve($value));
        }

        if ($this->involving !== null) {
            InvolvingLookup::for($this->resolve($this->involving), $this->involvingDeep)
                ->apply($query, Chronology::stamp($now), $bounded);
        }

        return $query
            ->when($this->verb, fn (ActivityBuilder $q, string $verb) => $q->verb($verb))
            ->tap(fn (ActivityBuilder $q) => $this->applyConstraints($q));
    }

    /**
     * The caller's query() callbacks, role types and verb restrictions.
     *
     * The nesting is the whole point of this method existing, and it is
     * UNCONDITIONAL. AND binds tighter than OR, so a callback whose first move
     * is a top-level `orWhere` lands as a sibling of everything
     * `filteredActivities()` already built, and SQL reads the whole read as
     * `(published and involving and theirs) or (their other thing)` — an escape
     * from the publish gate and the requested scope that nobody wrote and the
     * resulting page cannot show you. Wrapping the callbacks in their own group
     * makes it impossible: whatever boolean shape they compose inside the
     * parens, the group as a whole AND-s against the scope.
     *
     * The verb filter is applied AFTER the group for the same reason — it must
     * AND against the group, not join it as a sibling.
     *
     * The rule has no exceptions on purpose. An earlier version grouped only
     * when a verb allowlist was present, which meant the safety of your `query()`
     * callback depended on whether some OTHER part of the feed happened to call
     * only()/except() — the kind of asymmetry you cannot hold in your head.
     *
     * @param  ActivityBuilder<Activity>  $query
     */
    protected function applyConstraints(ActivityBuilder $query): void
    {
        if ($this->callbacks !== []) {
            $query->where(fn (ActivityBuilder $group) => $this->applyCallbacks($group));
        }

        foreach ($this->hidden as $hidden) {
            $this->applyHidden($query, $hidden);
        }

        foreach ($this->roleTypes as $filter) {
            $query->whereIn($query->qualifyColumn($filter['role'].'_type'), $filter['types']);
        }

        foreach ($this->involvingTypes as $filter) {
            $query->involvingType($filter['types'], deep: $filter['deep']);
        }

        $this->verbFilter?->applyTo($query);
    }

    /**
     * Leave out activities naming a hidden record, or a tombstone of its type,
     * in any role.
     *
     * Role ids are strings, so each side is a key list cast to that column's
     * type: PostgreSQL refuses `varchar = bigint`, which is why this is not
     * `whereHasMorph()`. And each role is spelled positively, because
     * `NOT (type = ? AND id IN (...))` is NULL, and drops the row, wherever
     * the role is empty.
     *
     * @param  ActivityBuilder<Activity>  $query
     * @param  array{class: class-string<Model>, alias: string, scope: Closure}  $hidden
     */
    protected function applyHidden(ActivityBuilder $query, array $hidden): void
    {
        $records = (new $hidden['class'])->newQuery();
        ($hidden['scope'])($records);
        $records = $records->toBase()->select(
            MorphKeyType::packageKey($records->getQuery()->getGrammar(), $records->getModel()->getQualifiedKeyName()),
        );

        $model = config('storyfeed.models.tombstone', FeedTombstone::class);
        /** @var FeedTombstone $tombstone */
        $tombstone = new $model;
        $tombstones = $tombstone->newQuery()->toBase()
            ->select(MorphKeyType::packageKey($tombstone->getConnection()->getQueryGrammar(), $tombstone->getQualifiedKeyName()))
            ->where('model_type', $hidden['alias']);
        $tomb = $tombstone->getMorphClass();

        foreach (ActivityRoles::STORED as $role) {
            $type = $query->qualifyColumn("{$role}_type");
            $id = $query->qualifyColumn("{$role}_id");

            $query->where(fn (ActivityBuilder $q) => $q
                ->whereNull($type)
                ->orWhereNotIn($type, [$hidden['alias'], $tomb])
                ->orWhere(fn (ActivityBuilder $q) => $q->where($type, $hidden['alias'])->whereNotIn($id, clone $records))
                ->orWhere(fn (ActivityBuilder $q) => $q->where($type, $tomb)->whereNotIn($id, clone $tombstones)));
        }
    }

    /**
     * Hand the candidate query to each `query()` callback, then make sure they
     * left it usable.
     *
     * A limit or offset here would truncate the candidate set BEFORE grouping,
     * curation and member counting see it — the hazard
     * `ActivityBuilder::involving()` warns about in its own comment. It is
     * refused rather than silently honoured, because the result would be a page
     * that looks fine and is wrong.
     *
     * Ordering is dropped instead of refused: this method returns an unordered
     * candidate set on purpose and each caller adds the ordering its stream and
     * cursor depend on, so a stray `orderBy` is meaningless rather than
     * mistaken.
     *
     * @param  ActivityBuilder<Activity>  $query
     */
    protected function applyCallbacks(ActivityBuilder $query): void
    {
        if ($this->callbacks === []) {
            return;
        }

        foreach ($this->callbacks as $callback) {
            $callback($query);
        }

        $base = $query->getQuery();

        if ($base->limit !== null || $base->offset !== null) {
            throw new InvalidArgumentException(
                'A query() callback set a limit or offset on the candidate activities, which '
                .'would truncate them before grouping and curation ran. Use FeedBuilder::limit() '
                .'to size the page instead.',
            );
        }

        $query->reorder();
    }

    /**
     * Cursor internals are NOT contract (docs/payload.md) — they encode the
     * position in the merged item stream, not a row offset.
     *
     * @return array{latest: string, rank: int, axis: string|null, hash: string|null, id: int|string|null, before: bool}|null
     */
    protected function cursorState(): ?array
    {
        $cursor = $this->decodedCursor();

        if ($cursor === null) {
            return null;
        }

        $parameters = $cursor->toArray();

        if (! isset($parameters['latest'], $parameters['rank'])) {
            return null;
        }

        // Normalized on the way in as well as out: a cursor minted before
        // timestamps carried microseconds says `12:00:00`, and the row it was
        // minted from now says `12:00:00.000000`. Same instant; SQLite compares
        // the text and would not agree.
        return [
            'latest' => $this->normalizeTimestamp($parameters['latest']),
            'rank' => (int) $parameters['rank'],
            'axis' => $parameters['axis'] ?? null,
            'hash' => $parameters['hash'] ?? null,
            'id' => $parameters['id'] ?? null,
            'before' => $cursor->pointsToPreviousItems(),
        ];
    }

    /** A cursor at the candidate; `$before` makes it page backward from there, as Laravel's does. */
    protected function encodeCursor(?FeedCandidate $candidate, bool $before = false): ?string
    {
        if ($candidate === null) {
            return null;
        }

        return (new Cursor([
            'latest' => $candidate->latest,
            'rank' => $this->rank($candidate),
            'axis' => $candidate->axis,
            'hash' => $candidate->hash,
            'id' => $candidate->id,
            ...$this->cursorScope(),
        ], ! $before))->encode();
    }

    /**
     * Timestamps arrive as driver strings (aggregates) or Carbon instances
     * (models); both must compare identically in the merge and round-trip
     * through the cursor into a SQL bind.
     */
    protected function normalizeTimestamp(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return Chronology::stamp($value instanceof CarbonInterface ? $value : (string) $value);
    }

    protected function decodedCursor(): ?Cursor
    {
        $cursor = $this->cursor === null ? null : Cursor::fromEncoded($this->cursor);

        if ($cursor !== null && ($cursor->toArray()['involving_deep'] ?? true) !== $this->involvingDeep) {
            throw new InvalidArgumentException('The feed cursor was issued with a different involving depth. Start from the first page.');
        }

        if ($cursor !== null && ($cursor->toArray()['involving_type_depths'] ?? []) !== $this->involvingTypeDepths()) {
            throw new InvalidArgumentException('The feed cursor was issued with a different involvingType depth. Start from the first page.');
        }

        return $cursor;
    }

    /**
     * Default cursors keep their existing shape. Older cursors included
     * distant relations too, so a missing marker means deep: true.
     *
     * @return array{involving_deep?: false, involving_type_depths?: list<bool>}
     */
    protected function cursorScope(): array
    {
        $scope = $this->involvingDeep ? [] : ['involving_deep' => false];
        $depths = $this->involvingTypeDepths();

        if ($depths !== []) {
            $scope['involving_type_depths'] = $depths;
        }

        return $scope;
    }

    /** @return list<bool> */
    protected function involvingTypeDepths(): array
    {
        $depths = array_column($this->involvingTypes, 'deep');

        // Like involving(), all-deep reads retain the legacy cursor shape.
        return in_array(false, $depths, true) ? $depths : [];
    }

    protected function activityModel(): Activity
    {
        $model = config('storyfeed.models.activity', Activity::class);

        return new $model;
    }

    protected function groupingModel(): Grouping
    {
        $model = config('storyfeed.models.grouping', Grouping::class);

        return new $model;
    }
}
