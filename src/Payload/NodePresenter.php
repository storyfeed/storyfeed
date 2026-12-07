<?php

namespace Storyfeed\Payload;

use Closure;
use Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Storyfeed\Contracts\HasAudienceIdentity;
use Storyfeed\FeedContext;
use Storyfeed\FeedHeadline;
use Storyfeed\FeedLink;
use Storyfeed\FeedMedia;
use Storyfeed\FeedNoun;
use Storyfeed\Grouping\Anchor;
use Storyfeed\Grouping\Group;
use Storyfeed\Models\Activity;
use Storyfeed\Models\FeedTombstone;
use Storyfeed\Models\Party;
use Storyfeed\Models\Snapshot;
use Storyfeed\Sources\Entry;
use Storyfeed\StoryfeedManager;
use Storyfeed\Support\ActivityContextFactory;
use Storyfeed\Support\ActivityRoles;
use Storyfeed\Support\Avatar;
use Storyfeed\Support\Bindings;
use Storyfeed\Support\Chronology;
use Storyfeed\Support\FeedItem;
use Storyfeed\Support\LinkResolver;
use Storyfeed\Support\ModelHydrator;
use Storyfeed\Support\MorphResolver;
use Storyfeed\Support\TombstoneRules;
use Throwable;
use WeakMap;

/**
 * Builds Payload v1 nodes (docs/payload.md) from hydrated activities.
 *
 * Entities are self-describing: label/data/body come from the snapshot,
 * while the URL and media are regenerated live via the model's static
 * feedMedia() resolver — wrapped so one broken link never breaks the feed.
 * Missing snapshots degrade to placeholder entities; activities are never
 * withheld.
 */
class NodePresenter
{
    /**
     * The page's tombstones, by key, loaded in one query by forPage(). Null
     * off a page, where each is a single lookup; never shared between pages,
     * for the reason the identity map isn't.
     *
     * @var array<string, FeedTombstone|null>|null
     */
    protected ?array $tombstones = null;

    /** @var WeakMap<Snapshot, array<string, mixed>>|null */
    protected ?WeakMap $snapshotFields = null;

    /** @var array<class-string<Activity>, list<string>> */
    protected array $roleGetters = [];

    /** @var array<string, true> */
    protected array $roleColumns = [];

    /** @var array<class-string, bool> whether a model class overrides how attributes are read */
    private array $customReaders = [];

    /** @var array<class-string, array<string, bool>> columns a model class reads with no accessor */
    private array $plainColumns = [];

    /**
     * The groups a feed asked for by groupBy(), keyed by axis.
     *
     * @var array<string, Group>
     */
    protected array $groups = [];

    /** @var array<string, bool> */
    protected array $outboundRoleCasts = [];

    /**
     * The most entities a group's sample lists carry for this feed (#247),
     * or null for `grouping.sample_limits`. Applied after the headline and
     * pinned roles are read, so counts, names and headlines are unchanged.
     */
    protected ?int $sampleCap = null;

    /**
     * The most members a group presents as `children` for this feed (#251),
     * or null for every loaded member. A presentation cap: the members are
     * still loaded and read for counts, samples and the headline; only the
     * dropped ones are never presented.
     */
    protected ?int $childrenCap = null;

    /** The audience this page is read by (`FeedBuilder::audience()`), or null for the staff feed. */
    protected ?string $audience = null;

    /** @var Model|array<string, mixed>|null who stands in for a HasAudienceIdentity model that opts out */
    protected Model|array|null $audienceFallback = null;

    /**
     * Models the host already loaded, offered to each page's identity map
     * (#243). Offered, not trusted: the map uses one only when it already
     * carries what a resolver asks for.
     *
     * @var list<Model>
     */
    protected array $models = [];

    /**
     * Each activity's resolved headline, so a closure runs once per page
     * though a group reads its members' render-time bindings too.
     *
     * @var WeakMap<Activity, array{0: string|null, 1: string|null, 2: array<string, string>}>|null
     */
    private ?WeakMap $headlines = null;

    /** @var WeakMap<Snapshot, array<string, FeedContext>>|null headline closures' role contexts, shared by the members that name one entity (#258) */
    private ?WeakMap $contexts = null;

    /**
     * Each activity's attributes as presentation read them, read through
     * Eloquent once per page (#268): a node reads `verb` and `object_type`
     * many times over and each read pays for the cast bookkeeping again.
     * Never handed out; the models stay as they are.
     *
     * @var WeakMap<Activity, array<string, mixed>>|null
     */
    private ?WeakMap $fields = null;

    /** @var WeakMap<GroupSlice, array<string, string>>|null a group headline closure's render-time bindings */
    private ?WeakMap $groupBound = null;

    /**
     * Each entity's decoration (#242): the resolver's media, its link, its
     * media slots and its resolved body, built once per page however many
     * places the entity appears in. Null off a page, where nothing is shared.
     *
     * @var array<string, array{media: FeedMedia|null, link: array<string, mixed>|null, slots: array<string, mixed>, body: array<int, mixed>|null, ref: string, key: string|null}>|null
     */
    private ?array $decorations = null;

    /**
     * The page's media map (#242): each distinct `{link, media}` pair, keyed
     * by the `media_ref` its entities carry. Null off a page.
     *
     * @var array<string, array{link: array<string, mixed>|null, media: array<string, mixed>}>|null
     */
    private ?array $mediaMap = null;

    /**
     * The page's entity map (#246): each distinct entity, whole, keyed by the
     * `entity_ref` it carries. Null off a page.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $entityMap = null;

    /**
     * @param  string|null  $feed  the registered name of the feed this page was
     *                             read through, or null for an ad-hoc builder
     */
    public function __construct(
        protected StoryfeedManager $storyfeed,
        protected ?string $feed = null,
        protected ?ModelHydrator $hydrator = null,
        protected ?LinkResolver $links = null,
    ) {}

    /**
     * The same presenter, told which feed it is presenting.
     *
     * A copy rather than a setter because the presenter is resolved from the
     * container: were an app to bind it as a singleton, a setter would leak
     * one page's feed name into the next page rendered in the same process —
     * a queued digest rendering the reader feed after the editorial feed
     * would resolve editorial URLs. A copy cannot.
     */
    public function forFeed(?string $feed): static
    {
        $presenter = clone $this;
        $presenter->feed = $feed;
        $presenter->contexts = null;
        $presenter->fields = null;

        return $presenter;
    }

    /**
     * The same presenter, presenting for an audience: HasAudienceIdentity
     * entities replaced, bodies and data stripped unless the verb shares
     * them. A copy, for the reason forFeed() is.
     *
     * @param  Model|array<string, mixed>|null  $fallback
     */
    public function forAudience(?string $audience, Model|array|null $fallback = null): static
    {
        $presenter = clone $this;
        $presenter->audience = $audience;
        $presenter->audienceFallback = $fallback;

        return $presenter;
    }

    /**
     * The same presenter, capping every group's sample lists at $cap
     * entities (#247), or at `grouping.sample_limits` when null. A copy, for
     * the reason forFeed() is.
     */
    public function withSamples(?int $cap): static
    {
        $presenter = clone $this;
        $presenter->sampleCap = $cap;

        return $presenter;
    }

    /**
     * The same presenter, presenting at most $cap of each group's members
     * as `children` (#251), or every loaded member when null. A copy, for
     * the reason forFeed() is.
     */
    public function withChildren(?int $cap): static
    {
        $presenter = clone $this;
        $presenter->childrenCap = $cap;

        return $presenter;
    }

    /**
     * The same presenter, offering every page it builds the models the host
     * already loaded (#243), so hydration can use one instead of querying
     * for it. A copy, for the reason forFeed() is: a list set on a
     * singleton-bound presenter would offer one read's models to the next.
     *
     * @param  list<Model>  $models
     */
    public function withModels(array $models): static
    {
        $presenter = clone $this;
        $presenter->models = $models;

        return $presenter;
    }

    /**
     * The same presenter, told which groups its feed asked for: a Group's
     * own headline is its axis's headline in this feed, ahead of the one
     * the Stories registered. A copy, for the reason forFeed() is.
     *
     * @param  array<string, Group>  $groups  keyed by axis
     */
    public function withGroups(array $groups): static
    {
        $presenter = clone $this;
        $presenter->groups = $groups;

        return $presenter;
    }

    /**
     * The same presenter, holding a fresh identity map seeded with every
     * (type, id) the page carries — what lets FeedContext::model() load a
     * whole class in one query the first time any resolver asks for it.
     *
     * A copy, for the reason forFeed() is: an identity map that outlived the
     * build would hand one page's models to the next page rendered in the
     * same process, and a singleton-bound presenter would do exactly that.
     * Seeded from the loaded members, so a group's capped children and the
     * sample drawn from them are covered; nothing beyond the page is.
     *
     * A presenter that was never given a page still works — entity() falls
     * back to a private, unseeded map, which makes model() a single lookup.
     * Correct, only not amortised; the seam FeedPage::items() exists to close.
     *
     * The page's LinkResolver rides along for the same reason and with the
     * same lifetime: it is what makes a resolver that throws for a whole
     * class reported once for this page rather than once per entity on it
     * (issue #9), and a memo that outlived the page would report the second
     * page's failures not at all.
     *
     * @param  Collection<int, GroupSlice>  $slices
     */
    public function forPage(Collection $slices): static
    {
        $hydrator = new ModelHydrator;
        $tombstoneIds = [];

        foreach ($slices as $slice) {
            foreach ($slice->members as $activity) {
                $roles = $this->roleFields($activity);
                foreach (ActivityRoles::PAYLOAD as $role) {
                    $type = $roles["{$role}_type"] ?? null;
                    $id = $roles["{$role}_id"] ?? null;
                    $hydrator->seed($type, $id);

                    // A composed entry's instance is already in hand: held, not
                    // queried, so its class's relations batch with the rest.
                    if (! $activity->exists && $activity->relationLoaded('cached'.ucfirst($role))
                        && ($model = ModelHydrator::carried($activity->getRelation('cached'.ucfirst($role)))) !== null) {
                        $hydrator->remember($model);
                    }

                    if ($type === FeedTombstone::MORPH_ALIAS && $id !== null) {
                        $tombstoneIds[(string) $id] = true;
                    }
                }
            }
        }

        foreach ($this->models as $model) {
            $hydrator->offer($model);
        }

        $presenter = clone $this;
        $presenter->hydrator = $hydrator;
        $presenter->links = new LinkResolver;
        $presenter->tombstones = self::loadTombstones(array_keys($tombstoneIds));
        $presenter->snapshotFields = new WeakMap;
        $presenter->contexts = new WeakMap;
        $presenter->fields = new WeakMap;
        $presenter->decorations = [];
        $presenter->mediaMap = [];
        $presenter->entityMap = [];

        return $presenter;
    }

    /** @return array<string, mixed> */
    public function node(GroupSlice $slice): array
    {
        return $slice->isGroup()
            ? $this->groupNode($slice)
            : $this->activityNode($slice->members->first());
    }

    /** @return array<string, mixed> */
    public function activityNode(Activity $activity): array
    {
        [$template, $headline, $bound] = $this->headline($activity);
        [$tombstoned, $redundant] = $this->tombstoneFact($activity);
        $type = $this->objectType($activity);
        [$missingTemplate, $missingHeadline, $missingBound] = $redundant && $this->field($activity, 'verb') !== null
            ? $this->render($this->storyfeed->missingTemplate($type, $this->field($activity, 'verb')), $activity, $type)
            : [null, null, []];

        return $this->forAudienceHeadlines([
            'kind' => 'activity',
            'id' => $this->field($activity, 'uid'),
            'verb' => $this->field($activity, 'verb'),
            'published_at' => Chronology::iso($this->field($activity, 'published_at')),
            // Additive (2026-10-09): the time range the activity describes,
            // AS2's `startTime` / `endTime`, beside `published_at` and never
            // instead of it. Either may be null on its own: a range open at
            // one end. See docs/payload.md, time ranges.
            'starts_at' => Chronology::iso($this->field($activity, 'starts_at')),
            'ends_at' => Chronology::iso($this->field($activity, 'ends_at')),
            'headline_template' => $template,
            'headline' => $headline,
            // Additive (2026-11-12): literal values for the template's bound
            // tokens (`->bind('recipient', $name)`), name => text, or null.
            // A renderer draws each as plain text, exactly as given, and
            // never tokenizes it. `headline` already has them filled in.
            // Render-time bindings (a closure's `FeedHeadline::bind()`)
            // merge in, and win on a name conflict; nothing is stored.
            'bindings' => self::bindingsField([...Bindings::of($activity), ...$missingBound, ...$bound]),
            // Renamed from `icon` (2026-09-07, pre-freeze): a verb-resolved GLYPH
            // token, not Activity Streams' `icon` — which is an image and lives at
            // `entity.media.icon`. One word must not mean two things in one
            // document. See docs/payload.md, `glyph`.
            // A verbless item (composed with a headline alone) has no glyph.
            'glyph' => $this->field($activity, 'verb') === null ? null : $this->storyfeed->icon($type, $this->field($activity, 'verb')),
            // Additive (2026-09-09): the glyph's INTENT — an app-owned word
            // (`success`, `danger`, whatever the renderer's palette speaks)
            // resolved on the same ladder as the token but from its own
            // registry, so `*.finalize` can carry it once. A sibling key, not
            // a field inside `glyph`: `glyph` is a frozen string and every
            // renderer reads it as one. Null for every app that has not opted
            // in. Core names no intents and no colours; the AS2 document has
            // no term for it and never carries it. See docs/payload.md,
            // `glyph_intent`.
            'glyph_intent' => $this->field($activity, 'verb') === null ? null : $this->storyfeed->glyphIntent($type, $this->field($activity, 'verb')),
            // Additive (2026-12-07): which fact the row leads with on the
            // feed's rail, 'actor' (the face) or 'activity' (the glyph), as
            // the verb's ->rail() or a composed entry's said. Null: the
            // feed's own rail applies.
            'rail' => $this->railLead($activity, $type),
            ...$this->activityEntities($activity),
            // Additive (2026-10-09, #76): the role whose entity the row draws
            // as its body. `object` unless the activity or its verb said
            // otherwise; null draws no entity body. A featured role that is
            // empty draws none either; the row is never hidden.
            'featured' => self::featured($activity),
            'data' => $this->sharesBodies($activity) ? $this->field($activity, 'data') : null,
            // Additive (2026-09-23): the roles whose entity was deleted, and
            // whether one of them is constitutive for this verb, so the
            // activity is redundant as news though still true as history.
            // A fact, never wording: the renderer chooses between "Dana
            // placed a removed order" and "an order Dana placed was later
            // removed". See docs/payload.md, tombstones.
            'tombstoned' => $tombstoned,
            'redundant' => $redundant,
            // Additive (2026-09-23): what the verb says the activity reads as
            // once it is redundant (`->missingHeadline()`), the same pair as
            // `headline_template` / `headline`. Null unless `redundant` is
            // true and the verb declares one. `headline_template` never
            // swaps, so a renderer may show either reading, and one that
            // knows nothing of these keys is untouched. App-authored grammar,
            // like any headline: core still writes no wording for a
            // tombstone. See docs/payload.md, tombstones.
            'missing_headline_template' => $missingTemplate,
            'missing_headline' => $missingHeadline,
        ]);
    }

    /**
     * An audience node's finished text, rendered only from what the audience
     * sees. A closure's finished text was written from the real entities, so
     * it is dropped; every template is filled from the node's replaced
     * entities instead. Bindings are app-supplied text nobody can trace back
     * to an entity, so an audience node carries none.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function forAudienceHeadlines(array $node): array
    {
        if ($this->audience === null) {
            return $node;
        }

        $node['bindings'] = null;
        $node['headline'] = $node['headline_template'] === null ? null
            : FeedItem::of([...$node, 'headline' => null])->headline()->toString();

        if (array_key_exists('missing_headline', $node)) {
            $node['missing_headline'] = $node['missing_headline_template'] === null ? null
                : FeedItem::of([...$node, 'headline_template' => $node['missing_headline_template'], 'headline' => null])->headline()->toString();
        }

        return $node;
    }

    /**
     * Resolve [headline_template, headline] for an activity. String grammar
     * entries are frontend-tokenizable templates. A closure entry runs here,
     * and its result is read by what it contains: a string naming a role
     * token is a template (names stay tokens, so they stay links), and one
     * without is finished text in `headline`, with the template null.
     *
     * Optional segments (`[ with :target]`) are resolved against this
     * activity's roles, so the template that reaches the payload never
     * contains a bracket.
     *
     * The third element is the render-time bindings a closure returned with
     * its FeedHeadline, name => text, stored nowhere.
     *
     * @return array{0: string|null, 1: string|null, 2: array<string, string>}
     */
    protected function headline(Activity $activity): array
    {
        $this->headlines ??= new WeakMap;

        return $this->headlines[$activity] ??= $this->resolveHeadline($activity);
    }

    /** @return array{0: string|null, 1: string|null, 2: array<string, string>} */
    private function resolveHeadline(Activity $activity): array
    {
        // A composed or source item's own headline wins over the feed file.
        if (is_string($own = $activity->getAttributes()[Entry::HEADLINE] ?? null)) {
            return $this->render($own, $activity);
        }

        if ($this->field($activity, 'verb') === null) {
            return [null, null, []];
        }

        // Inspect recorded identity, not the relation: an unresolved/deleted
        // participant is not a genuinely absent actor. Party identities stay normal.
        $type = $this->objectType($activity);
        $entry = $this->field($activity, 'actor_type') === null && $this->field($activity, 'actor_id') === null
            ? $this->storyfeed->actorlessTemplate($type, $this->field($activity, 'verb'))
            : null;
        $entry ??= $this->storyfeed->template($type, $this->field($activity, 'verb'));

        return $this->render($entry, $activity, $type);
    }

    /**
     * [template, finished text] for one grammar entry and one activity: a
     * closure runs, and optional segments resolve against its roles. The
     * third element is the closure's render-time bindings.
     *
     * @return array{0: string|null, 1: string|null, 2: array<string, string>}
     */
    protected function render(string|Closure|null $entry, Activity $activity, ?string $type = null): array
    {
        $bound = [];

        if ($entry instanceof Closure) {
            try {
                $result = $entry(ActivityContextFactory::make($activity, $this->feed, $this->hydrator, $type, $this->contexts ??= new WeakMap, fn (string $key): mixed => $this->field($activity, $key)));
                $bound = $result instanceof FeedHeadline ? $result->bindings() : [];
                $entry = $result instanceof FeedHeadline ? $result->toTemplate() : (string) $result;
            } catch (Throwable $e) {
                report($e);

                return [null, null, []];
            }

            if (! FeedHeadline::hasRoleTokens($entry)) {
                return [null, Bindings::fill($entry, [...Bindings::of($activity), ...$bound]), $bound];
            }
        }

        if ($entry === null) {
            return [null, null, []];
        }

        return [
            FeedHeadline::resolveSegments(FeedHeadline::forCount($entry, 1), fn (string $role): bool => $this->field($activity, "{$role}_type") !== null),
            null,
            $bound,
        ];
    }

    /**
     * Resolve [headline_template, headline] for a group.
     *
     * Aggregate grammar is keyed "axis.verb" and adds the :actors / :count /
     * :others tokens. Without an entry the group falls back to the head
     * member's SINGULAR template — but only when that template's tokens are
     * all pinned by the axis, or the noun rung can honestly pluralise the
     * ones that are not. An unchecked singular fallback is the lie class
     * arriving through the back door: "Bob Callahan uploaded — to Analytics
     * Dashboard" rendered over ten uploads by two people. Unsafe fallbacks
     * yield a null template — the renderer's
     * generic group treatment beats a wrong sentence. `storyfeed:doctor` and
     * HeadlineCoverage surface the missing entry.
     *
     * @param  array<string, int>  $distinct  the node's published distinct
     *                                        block, keyed by PLURAL role
     * @return array{0: string|null, 1: string|null}
     */
    protected function aggregateHeadline(GroupSlice $slice, array $distinct): array
    {
        $head = $slice->members->first();

        // The object type qualifies the key only when the axis pins it —
        // otherwise the group may hold several object types and the key would
        // name whichever member came first.
        $objectType = $this->storyfeed->axis((string) $slice->axis)?->pinsType('object') === true && $head !== null
            ? $this->objectType($head)
            : null;

        // A feed's own groupBy() headline, then a composite entry's own,
        // then the Stories'.
        $own = $head?->getAttributes()[Entry::COMPOSITE_HEADLINE] ?? null;

        $entry = ($this->groups[(string) $slice->axis] ?? null)?->template()
            ?? ($slice->axis === 'composite' && is_string($own) ? $own : null)
            ?? $this->storyfeed->aggregateTemplate((string) $slice->axis, (string) ($head === null ? null : $this->field($head, 'verb')), $objectType);

        if ($entry instanceof FeedHeadline) {
            $entry = $entry->toTemplate();
        }

        if ($entry === null) {
            return $this->safeSingularFallback($slice, $distinct);
        }

        if ($entry instanceof Closure) {
            try {
                $result = $entry($slice);

                if ($result instanceof FeedHeadline) {
                    $this->groupBound ??= new WeakMap;
                    $this->groupBound[$slice] = $result->bindings();
                    $text = $result->toTemplate();

                    return FeedHeadline::hasRoleTokens($text)
                        ? [$text, null]
                        : [null, Bindings::fill($text, [...$this->groupBindings($slice), ...$result->bindings()])];
                }

                return [null, (string) $result];
            } catch (Throwable $e) {
                report($e);

                return [null, null];
            }
        }

        return [$entry, null];
    }

    /**
     * The head member's singular template, admitted when every token it uses
     * is homogeneous across the group (pinned by the axis) — and, failing
     * that, handed to the noun rung, which can still rescue it by turning an
     * unpinned role into a count of things.
     *
     * Closure entries pre-render from ONE member and cannot be inspected,
     * so they are never safe for a group.
     *
     * @param  array<string, int>  $distinct
     * @return array{0: string|null, 1: string|null}
     */
    protected function safeSingularFallback(GroupSlice $slice, array $distinct): array
    {
        $first = $slice->members->first();

        $entry = $this->storyfeed->template($this->objectType($first), $this->field($first, 'verb'));

        if (! is_string($entry)) {
            return [null, null];
        }

        $pinned = $this->storyfeed->aggregateTokens((string) $slice->axis) ?? [];

        // A bound token every member fills with the same text is shared, as
        // a pinned role is; one they differ on is left unpinned, and refused.
        foreach (array_keys($this->groupBindings($slice)) as $name) {
            $pinned[] = ":{$name}";
        }

        preg_match_all('/:[a-z]+/', $entry, $matches);

        $unpinned = array_values(array_diff(array_unique($matches[0]), $pinned));

        if ($unpinned === []) {
            return [$entry, null];
        }

        return $this->pluralisedFallback($slice, $entry, $unpinned, $distinct);
    }

    /**
     * THE NOUN RUNG (2026-08-27).
     *
     * An unpinned role is not unknowable — it is PLURALISABLE. The repeat
     * axis pins actor, verb, object TYPE and target, so ":actor reworded
     * :object in the clause library" over nine activities was thrown away
     * whole for the sake of one token, and the reader got "Clause reworded ·
     * 9 times". Every member agrees that Jasper reworded SOMETHING; the
     * something is a plurality of clauses; so the sentence is available and
     * true:
     *
     *     ":actor reworded clauses in the clause library"
     *
     * WHAT COMES BACK IS A TEMPLATE, NOT A HEADLINE. Only the unpinned
     * tokens are substituted; `:actor` stays a token, because it is a real
     * entity the renderer turns into a LINK and pre-rendering it here would
     * destroy that. It rides home through the existing [$template, null]
     * channel: no payload shape change, no new node key, no renderer change.
     *
     * THE COUNT IS `distinct`, NEVER THE MEMBER COUNT — AND IT IS NOT
     * PRINTED (2026-09-05). The rung shipped saying "7 clauses", the most
     * truthful number available: nine activities across seven clauses, and
     * "9 clauses" would assert two clauses into existence. Then production
     * put "updated 2 terms sheets" directly above a disclosure reading "Show
     * all 5", and two readers who knew the mechanism both read it as a bug.
     * Nothing on the screen says one number counts sheets and the other
     * counts acts. On the same screen the fully-pinned row — "updated
     * Acme Retainer — Terms of Engagement" over "Show all 9" — read
     * perfectly, with no number in the sentence at all. So the distinct
     * count survives only to SELECT THE PLURAL FORM (FeedNoun::form()), which is
     * still a truth about the world and still locale-sensitive, and the
     * sentence carries no number for the disclosure to disagree with.
     * Authored templates are untouched: an author who writes `:count` gets
     * the act count the renderer already formats, at the end of the clause
     * where an author would put it. A substitution mid-sentence cannot.
     *
     * WHERE IT DECLINES, AND WHY EACH REFUSAL IS THE RIGHT ANSWER:
     *
     *  - The count is 1. Then the role is shared in fact, and the renderer
     *    can NAME it from `sample` (FeedPresenter::groupRole). "1 clause"
     *    where the clause could have been named is a regression, not a
     *    fallback, so the token is left alone rather than substituted.
     *  - The count is 0. The role is ABSENT, not plural. A template naming a
     *    role its activities never carry is an authoring bug that the
     *    `roles` doctor check exists to surface; "0 items" would paper over
     *    precisely what it is watching for.
     *  - The axis does not pin the role's KIND. Two objects in one group can
     *    then be a clause and a spreadsheet, and "7 clauses" would be a lie
     *    of kind in place of a lie of number. This is also what keeps the
     *    rung off the `actors` axis, where "3 items commented on Concur" is
     *    plainly worse than the label it would replace — that group wants an
     *    AUTHORED aggregate template naming `:actors`, and should keep
     *    reading as unfinished until it gets one.
     *  - The token is not a role at all (`:verb`, or anything invented).
     *    Nothing can be counted, so nothing is claimed.
     *  - The token is not a bare noun slot (2026-10-11, #163). A token
     *    right after `,` `:` or `(` is an appositive — "added a menu item,
     *    :object" names the item the sentence already counted — and one
     *    followed by `'s` is a possessive. A plural noun in either place
     *    reads "a menu item, items" or "items's price": a wrong sentence,
     *    not a bland one.
     *  - The slice carries no true distinct counts. The in-page count is
     *    capped at `grouping.children_limit` and would understate; a floor
     *    is fine for a sample list that says "and N others", and not fine
     *    for a number the sentence asserts outright.
     *
     * Failing any of these, the rung returns null and the ladder falls to
     * the verb label. That is the bar the OUTPUT has to clear: a bland
     * sentence reads as finished, while "Clause reworded · 9 times" reads as
     * unfinished, so a sentence worse than the label is worse than nothing.
     *
     * @param  list<string>  $unpinned
     * @param  array<string, int>  $distinct
     * @return array{0: string|null, 1: string|null}
     */
    protected function pluralisedFallback(GroupSlice $slice, string $entry, array $unpinned, array $distinct): array
    {
        if ($slice->distinct === []) {
            return [null, null];
        }

        $first = $slice->members->first();
        $axis = (string) $slice->axis;
        $phrases = [];

        foreach ($unpinned as $token) {
            $role = ltrim($token, ':');

            if (! isset(self::GROUP_ROLES[$role])) {
                return [null, null];
            }

            $count = $distinct[self::GROUP_ROLES[$role][0]] ?? 0;

            if ($count === 0) {
                return [null, null];
            }

            if ($count === 1) {
                continue;
            }

            // An axis that does not pin the role's type still licenses one
            // noun when every member shares that type (#236). Only a slice
            // carrying all its members can vouch for that.
            // Shared, not pinned, speaks only through a noun the app wrote
            // for that type: a generic "items" for people is worse than the label.
            if (! $this->storyfeed->pinsType($axis, $role) && (! $this->sharesType($slice, $role)
                || ! array_key_exists((string) $this->field($first, "{$role}_type"), $this->storyfeed->registeredNouns()))) {
                return [null, null];
            }

            if (! $this->isNounSlot($entry, $token)) {
                return [null, null];
            }

            // The type is pinned or shared, so the head member's alias
            // is every member's alias — the licence for one noun to speak
            // for all of them. The count picks the form; it is never printed.
            $phrase = FeedNoun::form(
                $this->storyfeed->noun($this->field($first, "{$role}_type"), (string) $this->field($first, 'verb')),
                $count,
            );

            // A noun that can look like a token would be re-substituted by
            // the renderer, which tokenises the string we hand it. Refuse
            // rather than mangle the author's words.
            if (preg_match('/:[a-z]+/', $phrase) === 1) {
                return [null, null];
            }

            $phrases[$token] = $phrase;
        }

        foreach ($phrases as $token => $phrase) {
            // `(?![a-z])` so substituting :object cannot eat the ":object"
            // inside ":objects", and a callback so a phrase containing `$`
            // is never read as a backreference.
            $entry = (string) preg_replace_callback(
                '/'.preg_quote($token, '/').'(?![a-z])/',
                fn (): string => $phrase,
                $entry,
            );
        }

        return [$entry, null];
    }

    /** Whether every member of a fully loaded slice holds the role with one type. */
    protected function sharesType(GroupSlice $slice, string $role): bool
    {
        if ($slice->members->count() < $slice->count) {
            return false;
        }

        $types = $slice->members->map(fn (Activity $member) => $this->field($member, "{$role}_type"))->unique();

        return $types->count() === 1 && $types->first() !== null;
    }

    /**
     * Whether every occurrence of the token stands where a plural noun can
     * go: not after `,` `:` or `(` (an appositive or a parenthetical), and
     * not before `'s` (a possessive).
     */
    protected function isNounSlot(string $entry, string $token): bool
    {
        $quoted = preg_quote($token, '/');

        return preg_match('/[,:(]\s*'.$quoted.'(?![a-z])/', $entry) !== 1
            && preg_match('/'.$quoted.'(?![a-z])[\'’]s\b/u', $entry) !== 1;
    }

    /**
     * The bindings a group can name for all its members: those every member
     * holds with the same text. A slice that does not carry all of its
     * members cannot know that, and names none.
     *
     * @return array<string, string>
     */
    protected function groupBindings(GroupSlice $slice): array
    {
        if ($slice->members->count() < $slice->count) {
            return [];
        }

        // Each member's own bindings: stored, then its headline's
        // render-time values, which win, as on the member's node.
        return Bindings::intersect($slice->members->map(
            fn (Activity $member): array => [...Bindings::of($member), ...$this->headline($member)[2]],
        ));
    }

    /**
     * @param  array<string, string>  $bindings
     * @return array<string, string>|null
     */
    protected static function bindingsField(array $bindings): ?array
    {
        return $bindings === [] ? null : $bindings;
    }

    /** role => [plural sample key, snapshot relation] */
    protected const GROUP_ROLES = [
        'actor' => ['actors', 'cachedActor'],
        'object' => ['objects', 'cachedObject'],
        'target' => ['targets', 'cachedTarget'],
        'context' => ['contexts', 'cachedContext'],
        'origin' => ['origins', 'cachedOrigin'],
        'result' => ['results', 'cachedResult'],
        'instrument' => ['instruments', 'cachedInstrument'],
        'location' => ['locations', 'cachedLocation'],
        'generator' => ['generators', 'cachedGenerator'],
    ];

    /** @return array<string, mixed> */
    public function groupNode(GroupSlice $slice): array
    {
        $members = $slice->members;
        $first = $members->first();

        [$sample, $distinct, $distinctTombstoned] = $this->samples($members, $slice->distinct, $slice->tombstoned);
        [$sample['featured'], $distinct['featured'], $distinctTombstoned['featured']] = $this->featuredSample($slice);

        [$template, $headline] = $this->aggregateHeadline($slice, $distinct);
        $template = $template === null ? null : FeedHeadline::forCount($template, $slice->count);

        // Optional segments: a role no member holds is empty for the group.
        $template = $template === null ? null : FeedHeadline::resolveSegments(
            $template,
            fn (string $role): bool => ($distinct[self::GROUP_ROLES[$role][0]] ?? 0) > 0,
        );

        /*
         * PINNED ROLES ALSO ANSWER THE SINGULAR TOKEN (2026-08-26).
         *
         * A group used to carry roles ONLY as sample lists, on the sound
         * reasoning that a group is many activities. But an axis that PINS a
         * role collapses it to exactly one entity by construction — and
         * `aggregateTokens()` already says so, which is how
         * `safeSingularFallback()` admits a singular template containing
         * `:actor` for a repeat group in the first place.
         *
         * So the registry promised a token the node did not carry, and every
         * renderer had to discover that for itself. Two did: the Vue renderer
         * quietly reconstructs the singular from `sample[0]`, and an
         * admin-panel renderer rendered ":actor" as "Someone" — a shrug with the
         * authority of a fact — on a vault row summarising client link opens.
         * A promise the payload does not keep is the payload's bug.
         *
         * ADDITIVE: these keys are new on group nodes and unchanged on
         * activity nodes, so a renderer that ignores them behaves exactly as
         * before. The guard is deliberately belt-and-braces — pinned by the
         * registry AND one distinct entity in fact — because a custom axis
         * declares its own pins and a mis-declared one must degrade to the
         * list rather than name one member for all of them.
         */
        $pinnedTokens = $this->storyfeed->aggregateTokens((string) $slice->axis) ?? [];
        $singulars = [];

        foreach (self::GROUP_ROLES as $role => [$key, $relation]) {
            $singulars[$role] = in_array(":{$role}", $pinnedTokens, true)
                && count($sample[$key]) === 1
                && $distinct[$key] === 1
                    ? $sample[$key][0]
                    : null;
        }

        // A1, refined (#93): the group features a role only when every
        // member features it AND it is one entity, which the axis pinning it
        // guarantees. The row then draws that entity once; otherwise kits
        // draw the strip from `sample.featured`.
        $common = $this->commonFeatured($slice);
        $featured = $common !== null && ($singulars[$common] ?? null) !== null ? $common : null;

        // A feed that draws fewer children than it loaded (#251) presents
        // only those it sends: the dropped members are never decorated.
        $presented = $this->childrenCap === null ? $members : $members->take($this->childrenCap);
        $children = $presented->map(fn (Activity $a) => $this->activityNode($a))->values()->all();

        // A feed that draws fewer samples than it was dealt (#247): cut the
        // lists, never the keys. Group-node shape is contract, so a capped
        // role is an empty list, and `distinct` still counts every entity.
        if ($this->sampleCap !== null) {
            $sample = array_map(fn (array $entities): array => array_slice($entities, 0, $this->sampleCap), $sample);
        }

        [$tombstoned, $redundant] = $this->groupTombstoneFact($slice, $distinct, $distinctTombstoned);

        // Every inferred Live row names one verb.
        $verb = $this->field($first, 'verb');

        $node = [
            'kind' => 'group',
            // Namespaced and versioned across axes and persisted burst hashes,
            // and reversible: FeedBuilder::members() reads the group back from it.
            'id' => (new Anchor((string) $slice->axis, (string) $slice->hash))->encode(),
            'axis' => $slice->axis,
            'count' => $slice->count,
            'verb' => $verb,
            'published_at' => Chronology::iso($this->field($first, 'published_at')),
            'headline_template' => $template,
            'headline' => $headline,
            // Additive (2026-11-12): the bindings every member holds with
            // the same value, or null. See activityNode().
            // A group headline closure's own render-time bindings win.
            'bindings' => self::bindingsField([...$this->groupBindings($slice), ...($this->groupBound[$slice] ?? [])]),
            'glyph' => $this->storyfeed->icon($this->objectType($first), $verb),
            'glyph_intent' => $this->storyfeed->glyphIntent($this->objectType($first), $verb),
            'rail' => $this->railLead($first, $this->objectType($first)),
            ...$singulars,
            'featured' => $featured,
            'sample' => $sample,
            'distinct' => $distinct,
            'children' => $children,
            'children_truncated' => $slice->count > count($children),
            // Additive (2026-09-23): the activity node's tombstone fact, for
            // the group as a whole, and how many of each role's distinct
            // entities are tombstones, keyed as `distinct` is, so "5 orders,
            // 2 since removed" is written without guessing.
            'tombstoned' => $tombstoned,
            'redundant' => $redundant,
            'distinct_tombstoned' => $distinctTombstoned,
        ];

        return $this->forAudienceHeadlines($node);
    }

    /**
     * Every role's sample (distinct entities from the loaded members, each
     * role capped by `grouping.sample_limits`, default 3) and its true
     * distinct counts, floored by the in-page count when a caller built
     * the slice without them.
     *
     * A role the axis pins collapses to exactly one entry BY CONSTRUCTION —
     * all members share it — so no axis-conditional logic exists here, and
     * the collapsed dimensions ("which projects? which tasks?") are finally
     * nameable via the plural tokens.
     *
     * @param  Collection<int, Activity>  $members
     * @param  array<string, int>  $distinct  keyed by role
     * @param  array<string, int>  $tombstoned  keyed by role
     * @return array{0: array<string, list<array<string, mixed>|null>>, 1: array<string, int>, 2: array<string, int>}
     */
    protected function samples(Collection $members, array $distinct, array $tombstoned): array
    {
        $sample = [];
        $counts = [];
        $distinctTombstoned = [];

        $identities = [];
        foreach ($members as $member) {
            $roles = $this->roleFields($member);
            foreach (self::GROUP_ROLES as $role => [$key, $relation]) {
                $type = $roles["{$role}_type"] ?? null;
                if ($type === null) {
                    continue;
                }
                $id = $roles["{$role}_id"] ?? null;
                $identity = $type.':'.$id;
                if (isset($identities[$role]['seen'][$identity])) {
                    continue;
                }
                $identities[$role]['seen'][$identity] = true;
                $identities[$role][$type === FeedTombstone::MORPH_ALIAS ? 'removed' : 'live'][] = [$member, $type, $id];
            }
        }

        foreach (self::GROUP_ROLES as $role => [$key, $relation]) {
            $seen = $identities[$role]['seen'] ?? [];
            $live = $identities[$role]['live'] ?? [];
            $removed = $identities[$role]['removed'] ?? [];
            $limit = config("storyfeed.grouping.sample_limits.{$role}", 3);

            // Live entities first, tombstones after, each in member order:
            // "Dana, Sam and a former customer" over "a former customer, a
            // former customer and Dana". Curation, not contract.
            $sample[$key] = array_map(
                fn (array $entry) => $this->entityOn($entry[0], $entry[1], $entry[2], $entry[0]->{$relation}),
                array_slice([...$live, ...$removed], 0, is_int($limit) && $limit > 0 ? $limit : 3),
            );

            // True totals from the aggregate query; the in-page unique count
            // is the floor when a caller built the slice without them.
            $counts[$key] = max($distinct[$role] ?? 0, count($seen));
            $distinctTombstoned[$key] = max(
                $tombstoned[$role] ?? 0,
                count($removed),
            );
        }

        return [$sample, $counts, $distinctTombstoned];
    }

    /**
     * A strip tile per sampled member (#93): each member's featured entity,
     * newest first, one entry per member activity, so an entity may repeat.
     * A member that features nothing, or a role it left empty, contributes
     * no entry. Capped by `grouping.sample_limits.featured`, default 3.
     * The count is the members across the whole group whose featured entity
     * is filled; tiles a kit leaves undrawn are counted from `count`.
     *
     * @return array{0: list<array<string, mixed>|null>, 1: int, 2: int}
     */
    protected function featuredSample(GroupSlice $slice): array
    {
        $limit = config('storyfeed.grouping.sample_limits.featured', 3);
        $limit = is_int($limit) && $limit > 0 ? $limit : 3;
        $entries = [];
        $seen = 0;
        $removed = 0;

        foreach ($slice->members as $member) {
            $role = self::featured($member);
            if ($role === null) {
                continue;
            }

            $roles = $this->roleFields($member);
            $type = $roles["{$role}_type"] ?? null;
            if ($type === null) {
                continue;
            }

            $seen++;
            $removed += $type === FeedTombstone::MORPH_ALIAS ? 1 : 0;

            if (count($entries) < $limit) {
                $entries[] = $this->entityOn($member, $type, $roles["{$role}_id"] ?? null, $member->{'cached'.ucfirst($role)});
            }
        }

        return [
            $entries,
            max(array_sum(array_column($slice->featured, 'count')), $seen),
            max(array_sum(array_column($slice->featured, 'tombstoned')), $removed),
        ];
    }

    /**
     * The role every member of the group features, filled, or null. From
     * the aggregate when the read counted it; otherwise from the members,
     * and only when every member is loaded.
     */
    protected function commonFeatured(GroupSlice $slice): ?string
    {
        if ($slice->featured !== []) {
            return count($slice->featured) === 1 && array_values($slice->featured)[0]['count'] === $slice->count
                ? (string) array_key_first($slice->featured)
                : null;
        }

        if ($slice->members->count() !== $slice->count) {
            return null;
        }

        $roles = $slice->members->map(function (Activity $member): ?string {
            $role = self::featured($member);

            return $role !== null && ($this->roleFields($member)["{$role}_type"] ?? null) !== null ? $role : null;
        })->unique();

        return $roles->count() === 1 ? $roles->first() : null;
    }

    /**
     * The role an activity features: its `featured` column, or the object
     * when the row has none (a source item, or an install that has not run
     * the migration). A value that names no payload role reads as the object.
     */
    protected static function featured(Activity $activity): ?string
    {
        $attributes = $activity->getAttributes();

        if (! array_key_exists('featured', $attributes)) {
            return 'object';
        }

        $role = $attributes['featured'];

        return $role === null ? null : (in_array($role, ActivityRoles::PAYLOAD, true) ? $role : 'object');
    }

    /** The activity entity() is presenting for, which decides whether an audience sees its body. */
    private ?Activity $entityActivity = null;

    /**
     * entity(), for an entity appearing on this activity.
     *
     * @return array<string, mixed>|null
     */
    private function entityOn(Activity $activity, ?string $type, int|string|null $id, ?Snapshot $snapshot): ?array
    {
        $previous = $this->entityActivity;
        $this->entityActivity = $activity;

        try {
            return $this->entity($type, $id, $snapshot);
        } finally {
            $this->entityActivity = $previous;
        }
    }

    /** @return array<string, mixed>|null */
    protected function entity(?string $type, int|string|null $id, ?Snapshot $snapshot): ?array
    {
        if ($type === null) {
            return null;
        }

        if ($this->audience !== null && ($identity = $this->audienceIdentity($type, $id, $snapshot)) !== false) {
            return $identity === null ? null : $this->identityEntity($identity);
        }

        $entity = $this->presentEntity($type, $id, $snapshot);

        if ($this->audience !== null && $entity['body'] !== null && ($this->entityActivity === null || ! $this->sharesBodies($this->entityActivity))) {
            $entity['body'] = null;
        }

        return $this->mapEntity($entity);
    }

    /**
     * Whether this page's audience sees the activity's bodies and data:
     * always on the staff feed, else only when its verb shares them.
     */
    protected function sharesBodies(Activity $activity): bool
    {
        if ($this->audience === null) {
            return true;
        }

        $verb = $this->field($activity, 'verb');

        return is_string($verb) && $this->storyfeed->sharesBodiesWith($this->objectType($activity), $verb, $this->audience);
    }

    /**
     * What an audience sees in place of the entity: false when its model does
     * not implement HasAudienceIdentity (it passes through), else the identity
     * it opts into, the fallback, or null for no entity. A model that cannot be
     * loaded is never shown: it is replaced as though it opted out.
     *
     * @return array<string, mixed>|Model|false|null
     */
    private function audienceIdentity(string $type, int|string|null $id, ?Snapshot $snapshot): array|Model|false|null
    {
        $class = MorphResolver::classFor($type);

        if ($class === null || ! is_subclass_of($class, HasAudienceIdentity::class)) {
            return false;
        }

        $model = $snapshot === null ? null : ModelHydrator::carried($snapshot);
        $model ??= $id === null ? null : ($this->hydrator ?? new ModelHydrator(true))->model($type, $id);
        $model ??= $id === null ? null : MorphResolver::feedable($type, $id);
        $identity = $model instanceof HasAudienceIdentity ? $model->feedIdentityFor((string) $this->audience) : null;

        return $identity ?? $this->audienceFallback;
    }

    /**
     * The entity an audience sees for an opted-in identity or the fallback:
     * nothing of the original but what the identity names.
     *
     * @param  array<string, mixed>|Model  $identity
     * @return array<string, mixed>|null
     */
    private function identityEntity(array|Model $identity): ?array
    {
        if ($identity instanceof Model) {
            if ($identity instanceof Party) {
                $identity = ['type' => $identity->getMorphClass(), 'id' => $identity->key, 'label' => $identity->name];
            } else {
                $label = method_exists($identity, 'toFeed') ? $identity->toFeed()->label : null;
                $identity = ['type' => $identity->getMorphClass(), 'id' => $identity->getKey(), 'label' => $label];
            }
        }

        $type = is_string($identity['type'] ?? null) ? $identity['type'] : 'storyfeed.identity';
        $id = isset($identity['id']) && (is_string($identity['id']) || is_int($identity['id'])) ? (string) $identity['id'] : null;
        $label = is_string($identity['label'] ?? null) ? $identity['label'] : null;
        $media = is_array($identity['media'] ?? null) ? [...Avatar::EMPTY, ...$identity['media']] : null;
        $slots = Avatar::fill($media, $type, $id, $label);

        $ref = '';
        if ($this->mediaMap !== null) {
            $entry = ['link' => null, 'media' => $slots];
            $ref = 'm'.substr(hash('xxh128', (string) json_encode($entry, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16);
            $this->mediaMap[$ref] ??= $entry;
        }

        return $this->mapEntity([
            'type' => $type,
            'id' => $id,
            'label' => $label,
            'link' => null,
            'data' => [],
            'media' => $slots,
            'media_ref' => $this->mediaMap === null ? null : $ref,
            'entity_ref' => null,
            'body' => null,
            'tombstone' => null,
        ]);
    }

    /**
     * The entity with its `entity_ref`, entered in the page's entity map.
     *
     * @param  array<string, mixed>|null  $entity
     * @return array<string, mixed>|null
     */
    private function mapEntity(?array $entity): ?array
    {
        if ($entity === null || $this->entityMap === null) {
            return $entity;
        }

        // A content hash over everything the entity serializes, as
        // `media_ref` is over its pair: the same entity on one page shares
        // one entry, and two versions of it can't collide.
        $entity['entity_ref'] = 'e'.substr(hash('xxh128', (string) json_encode($entity, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16);
        $this->entityMap[$entity['entity_ref']] ??= $entity;

        return $entity;
    }

    /** @return array<string, mixed> */
    private function presentEntity(string $type, int|string|null $id, ?Snapshot $snapshot): array
    {

        $data = $this->snapshotJson($snapshot, 'data') ?? [];
        $snapshotLabel = $this->snapshotPlain($snapshot, 'label');
        $meta = $this->snapshotJson($snapshot, 'meta');

        $decoration = $this->decorate($type, $id, $snapshot, $snapshotLabel, $data, $meta);
        $media = $decoration['media'];
        $label = $media->label ?? $snapshotLabel;
        $id = $id === null ? null : (string) $id;

        $entity = [
            'type' => $type,
            'id' => $id,
            'label' => $label,
            // Replaced `url`, `attributes` and `modal` (2026-10-09, #79): the
            // FeedLink owns the place a tap goes. An entity with no model
            // behind it (a source's lightweight `['type', 'label', 'url']`)
            // carries its href in the snapshot.
            'link' => $decoration['link'],
            'data' => $data,
            // Additive (2026-09-05): the typed image slots. Never null since
            // #92: every entity has an avatar, declared or derived.
            // A party's colour follows its key, which a source files it under
            // too, not the row id the database gave it.
            // An entity with no model behind it carries the media it declared
            // in the snapshot, as it carries its href.
            'media' => $decoration['slots'],
            // Additive (2026-11-13, #242): the key of this entity's `{link,
            // media}` pair in the page's top-level `media` map, or null off a
            // page. Identical decorations share one key, so a renderer that
            // reads the map builds each distinct picture once.
            'media_ref' => $this->mediaMap === null ? null : $decoration['ref'],
            // Additive (2026-11-14, #246): the key of this whole entity in the
            // page's top-level `entities` map, or null off a page. Filled
            // below, once everything it hashes over is in place.
            'entity_ref' => null,
            // Omit only absent body fields: old snapshots keep their shape,
            // while an explicitly empty string remains authored content. The
            // body: what the snapshot stored, then what the resolver resolved.
            // Stored first because it is the entity as the app decided it, and
            // resolved second because it is the entity as it stands right now.
            // ORDER IS NOT CONTRACT beyond that — arrangement is a renderer's,
            // and a renderer that draws them another way is not wrong. A
            // resolved body that throws is reported and left out; the stored
            // body and the rest of the entity still arrive.
            'body' => self::bodyOrNull([...($this->snapshotJson($snapshot, 'body') ?? []), ...$this->decoratedBody($decoration, $type)]),
            // Additive (2026-09-23): what a deleted entity left behind, or
            // null. Distinct from DEGRADED (a live entity with no snapshot
            // yet: `label: null`, `tombstone: null`) and from ANONYMOUS (no
            // entity at all: the role is null). See docs/payload.md.
            'tombstone' => $type === FeedTombstone::MORPH_ALIAS && $id !== null
                ? $this->tombstone($id)?->toPayload()
                : null,
            ...array_filter([
                'content' => $this->snapshotPlain($snapshot, 'content'),
                'mediaType' => $this->snapshotPlain($snapshot, 'media_type'),
                'attributedTo' => $this->snapshotPlain($snapshot, 'attributed_to'),
            ], fn ($value) => $value !== null),
        ];

        return $entity;
    }

    /**
     * The entity's decoration: the app's resolver, then the link, slots and
     * resolved body it yields. On a page each distinct entity is decorated
     * once (#242), so a picture signed for the group preview is not signed
     * again for its sample, its child row or the next group that names it.
     * The key is everything the resolver is handed, so two snapshots of one
     * entity at different versions stay two decorations.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>|null  $meta
     * @return array{media: FeedMedia|null, link: array<string, mixed>|null, slots: array<string, mixed>, body: array<int, mixed>|null, ref: string, key: string|null}
     */
    private function decorate(string $type, int|string|null $id, ?Snapshot $snapshot, ?string $label, array $data, ?array $meta): array
    {
        $key = null;
        if ($this->decorations !== null) {
            $key = json_encode([$type, $id === null ? null : (string) $id, $snapshot === null, $label, $data, $meta], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            if (isset($this->decorations[$key])) {
                return $this->decorations[$key];
            }
        }

        // No snapshot ⇒ no link regeneration: the contract promises degraded
        // entities arrive with link: null, and calling the app's resolver
        // with empty data makes every naive implementation warn.
        $links = $this->links ?? new LinkResolver;
        $media = $snapshot === null ? null : $links->resolve(new FeedContext(
            type: $type,
            key: $id,
            label: $label,
            data: $data,
            feed: $this->feed,
            hydrator: $this->hydrator ?? new ModelHydrator,
            routeKey: $meta['route_key'] ?? null,
            model: ModelHydrator::carried($snapshot),
        ));

        $link = self::link($media?->link, $meta);
        $resolvedLabel = $media->label ?? $label;
        $slots = Avatar::fill(
            $media?->media() ?? self::storedMedia($meta), $type,
            $type === Entry::partyAlias() && is_string($data['key'] ?? null) ? $data['key'] : $id,
            $resolvedLabel, tombstone: $type === FeedTombstone::MORPH_ALIAS,
        );

        $ref = '';
        if ($this->mediaMap !== null) {
            $entry = ['link' => $link, 'media' => $slots];
            $ref = 'm'.substr(hash('xxh128', (string) json_encode($entry, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16);
            $this->mediaMap[$ref] ??= $entry;
        }

        $decoration = [
            'media' => $media,
            'link' => $link,
            'slots' => $slots,
            'body' => null,
            'ref' => $ref,
            'key' => $key,
        ];

        if ($key !== null) {
            $this->decorations[$key] = $decoration;
        }

        return $decoration;
    }

    /**
     * The resolver's body for a decoration, resolved where the entity reads
     * it (after the stored body) and once per page for each decoration.
     *
     * @param  array{media: FeedMedia|null, body: array<int, mixed>|null, key: string|null}  $decoration
     * @return array<int, mixed>
     */
    private function decoratedBody(array $decoration, string $type): array
    {
        if ($decoration['body'] !== null) {
            return $decoration['body'];
        }

        $body = ($this->links ?? new LinkResolver)->body($decoration['media'], $type);

        if ($decoration['key'] !== null && isset($this->decorations[$decoration['key']])) {
            $this->decorations[$decoration['key']]['body'] = $body;
        }

        return $body;
    }

    /**
     * The page's media map (#242), keyed by `media_ref`: every distinct
     * `{link, media}` pair the presented nodes carry. Empty off a page.
     *
     * @return array<string, array{link: array<string, mixed>|null, media: array<string, mixed>}>
     */
    public function mediaMap(): array
    {
        return $this->mediaMap ?? [];
    }

    /**
     * The page's entity map (#246), keyed by `entity_ref`: every distinct
     * entity the presented nodes carry, exactly as they carry it inline.
     * Empty off a page.
     *
     * @return array<string, array<string, mixed>>
     */
    public function entityMap(): array
    {
        return $this->entityMap ?? [];
    }

    /**
     * The entity's `link`: the resolver's, else a static href from the
     * snapshot, else null.
     *
     * @param  array<array-key, mixed>|null  $meta
     * @return array{href: string, modal: bool, attributes: array<string, mixed>}|null
     */
    private static function link(?FeedLink $link, ?array $meta): ?array
    {
        if ($link?->href !== null) {
            return ['href' => $link->href, 'modal' => $link->modal, 'attributes' => $link->attributes];
        }

        $url = $meta['url'] ?? null;

        return is_string($url) && $url !== '' ? ['href' => $url, 'modal' => false, 'attributes' => []] : null;
    }

    /**
     * The media an entity with no model behind it declared, or null.
     *
     * @param  array<array-key, mixed>|null  $meta
     * @return array<string, mixed>|null
     */
    private static function storedMedia(?array $meta): ?array
    {
        $media = $meta['media'] ?? null;

        return is_array($media) ? [...Avatar::EMPTY, ...$media] : null;
    }

    /** @return array<string, array<string, mixed>|null> */
    protected function activityEntities(Activity $activity): array
    {
        $roles = $this->roleFields($activity);
        $entities = [];
        foreach (ActivityRoles::PAYLOAD as $role) {
            $type = $roles["{$role}_type"] ?? null;
            $entities[$role] = $type === null ? null : $this->entityOn(
                $activity, $type, $roles["{$role}_id"] ?? null, $this->field($activity, 'cached'.ucfirst($role)),
            );
        }

        return $entities;
    }

    /**
     * Plain recorded role identities need no Eloquent cast dispatch. Read
     * their current attributes together; custom accessors/casts still go
     * through the model for every read. Only accessor metadata is remembered.
     *
     * @return array<string, mixed>
     */
    protected function roleFields(Activity $activity): array
    {
        $class = $activity::class;
        if ($this->roleColumns === []) {
            foreach (ActivityRoles::PAYLOAD as $role) {
                $this->roleColumns["{$role}_type"] = true;
                $this->roleColumns["{$role}_id"] = true;
            }
        }
        $columns = $this->roleColumns;
        if (! isset($this->roleGetters[$class])) {
            $this->roleGetters[$class] = array_values(array_filter(array_keys($columns),
                fn (string $column) => ! $this->plainColumn($activity, $column)));
        }
        $attributes = $activity->getAttributes();
        $getters = $this->roleGetters[$class];
        foreach (array_intersect_key($activity->getCasts(), $columns) as $column => $cast) {
            if (! $this->readsRaw($cast)) {
                $getters[] = $column;
            }
        }
        foreach (array_unique($getters) as $column) {
            $attributes[$column] = $activity->{$column};
        }

        return $attributes;
    }

    /**
     * One attribute of an activity, read once per page. A column with no
     * cast, accessor or custom reader is read raw, as roleFields() reads
     * role identities; everything else goes through the model once.
     */
    protected function field(Activity $activity, string $key): mixed
    {
        $this->fields ??= new WeakMap;
        if (isset($this->roleColumns[$key])) {
            return $this->roleFields($activity)[$key] ?? null;
        }
        $row = $this->fields[$activity] ??= ['' => [$activity->getAttributes(), $activity->getCasts()]];
        if (array_key_exists($key, $row)) {
            return $row[$key];
        }

        [$attributes, $casts] = $row[''];
        $value = match (true) {
            array_key_exists($key, $attributes) && $this->plainColumn($activity, $key) && ($this->readsRaw($casts[$key] ?? null)
                // Eloquent hands a null back unchanged through these casts.
                || ($attributes[$key] === null && in_array($casts[$key], ['array', 'json', 'datetime', 'immutable_datetime'], true))) => $attributes[$key],
            default => $activity->getAttribute($key),
        };
        $row[$key] = $value;
        $this->fields[$activity] = $row;

        return $value;
    }

    /** Whether a column with this cast (or none) reads back its stored value: no cast, or one that only shapes writes. */
    private function readsRaw(?string $cast): bool
    {
        return $cast === null || ! ($this->outboundRoleCasts[$cast] ??= ! is_subclass_of(explode(':', $cast, 2)[0], CastsInboundAttributes::class));
    }

    /** Whether the model's class reads this column with no accessor or custom reader. */
    private function plainColumn(Activity $activity, string $column): bool
    {
        $class = $activity::class;
        $this->customReaders[$class] ??= (new \ReflectionMethod($class, 'getAttribute'))->getDeclaringClass()->getName() !== Model::class
            || (new \ReflectionMethod($class, 'getAttributeValue'))->getDeclaringClass()->getName() !== Model::class
            || (new \ReflectionMethod($class, 'getAttributeFromArray'))->getDeclaringClass()->getName() !== Model::class;

        return $this->plainColumns[$class][$column] ??= ! $this->customReaders[$class] && ! $activity->hasAnyGetMutator($column);
    }

    /**
     * Current plain snapshot values; custom models and casts keep their reader.
     *
     * @return string|null
     */
    protected function snapshotPlain(?Snapshot $snapshot, string $field): mixed
    {
        if ($snapshot === null) {
            return null;
        }
        // An inbound-only cast (`label`'s FitsColumn) changes writes, never reads.
        if ($snapshot::class === Snapshot::class && $this->readsRaw($snapshot->getCasts()[$field] ?? null)) {
            $attributes = $snapshot->getAttributes();
            if (array_key_exists($field, $attributes)) {
                return $attributes[$field];
            }
        }

        return $snapshot->{$field};
    }

    /**
     * Decode only the JSON slot being read, at its original point in entity
     * construction. Resolver calls stay fresh and may change a later slot.
     * Raw values invalidate the memo; custom snapshot models retain getters.
     * Object identity preserves separate hydration versions of the same id.
     *
     * @return array<array-key, mixed>|null
     */
    protected function snapshotJson(?Snapshot $snapshot, string $field): ?array
    {
        if ($snapshot === null) {
            return null;
        }
        if ($this->snapshotFields === null || $snapshot::class !== Snapshot::class
            || ($snapshot->getCasts()[$field] ?? null) !== 'array') {
            return $snapshot->{$field};
        }
        $raw = $snapshot->getAttributes()[$field] ?? null;
        $fields = $this->snapshotFields[$snapshot] ?? [];
        if (isset($fields[$field]) && $fields[$field]['raw'] === $raw) {
            return $fields[$field]['value'];
        }
        $value = $snapshot->{$field};
        $fields[$field] = ['raw' => $raw, 'value' => $value];
        $this->snapshotFields[$snapshot] = $fields;

        return $value;
    }

    /** A composed entry's own rail lead wins over the verb's. */
    protected function railLead(Activity $activity, ?string $type): ?string
    {
        if (is_string($own = $activity->getAttributes()[Entry::RAIL] ?? null)) {
            return $own;
        }

        $verb = $this->field($activity, 'verb');

        return is_string($verb) ? $this->storyfeed->rail($type, $verb) : null;
    }

    /**
     * The object type the registries are asked about: for a tombstoned
     * object, the deleted model's own alias, so `order.place` still finds
     * its headline, glyph and tombstone rule once the order is gone.
     */
    protected function objectType(Activity $activity): ?string
    {
        if ($this->field($activity, 'object_type') === FeedTombstone::MORPH_ALIAS && $this->field($activity, 'object_id') !== null) {
            return $this->tombstone($this->field($activity, 'object_id'))?->formerType() ?? $this->field($activity, 'object_type');
        }

        return $this->field($activity, 'object_type');
    }

    /**
     * [the tombstoned roles, whether one is constitutive] for one activity.
     *
     * @return array{0: list<string>, 1: bool}
     */
    protected function tombstoneFact(Activity $activity): array
    {
        $roles = $this->roleFields($activity);
        $tombstoned = array_values(array_filter(
            ActivityRoles::PAYLOAD,
            fn (string $role): bool => ($roles["{$role}_type"] ?? null) === FeedTombstone::MORPH_ALIAS,
        ));

        if ($tombstoned === []) {
            return [[], false];
        }

        $constitutive = app(TombstoneRules::class)->constitutiveRoles($this->objectType($activity), (string) $this->field($activity, 'verb'));

        return [$tombstoned, array_intersect($tombstoned, $constitutive) !== []];
    }

    /**
     * The same fact for a group. `tombstoned` names every role with a
     * tombstone among the group's distinct entities; `redundant` holds only
     * when the whole group is: every loaded member is redundant, and some
     * constitutive role is tombstoned for EVERY distinct entity it holds,
     * which the true counts can vouch for beyond the loaded members.
     *
     * Read from every loaded member, never from the presented children, so
     * a children cap (#251) cannot change it.
     *
     * @param  array<string, int>  $distinct
     * @param  array<string, int>  $distinctTombstoned
     * @return array{0: list<string>, 1: bool}
     */
    protected function groupTombstoneFact(GroupSlice $slice, array $distinct, array $distinctTombstoned): array
    {
        $tombstoned = [];

        foreach (self::GROUP_ROLES as $role => [$key]) {
            if (($distinctTombstoned[$key] ?? 0) > 0) {
                $tombstoned[] = $role;
            }
        }

        if ($tombstoned === [] || $slice->members->isEmpty()
            || $slice->members->contains(fn (Activity $member): bool => ! $this->tombstoneFact($member)[1])) {
            return [$tombstoned, false];
        }

        $first = $slice->members->first();
        $constitutive = app(TombstoneRules::class)->constitutiveRoles($this->objectType($first), (string) $this->field($first, 'verb'));

        foreach ($constitutive as $role) {
            $key = self::GROUP_ROLES[$role][0] ?? null;

            if ($key !== null && ($distinct[$key] ?? 0) > 0 && ($distinctTombstoned[$key] ?? 0) === $distinct[$key]) {
                return [$tombstoned, true];
            }
        }

        return [$tombstoned, false];
    }

    /** One tombstone, from the page's map when there is one. */
    protected function tombstone(int|string $id): ?FeedTombstone
    {
        $id = (string) $id;

        if ($this->tombstones !== null && array_key_exists($id, $this->tombstones)) {
            return $this->tombstones[$id];
        }

        return self::loadTombstones([$id])[$id] ?? null;
    }

    /**
     * Every tombstone with one of these keys, in one query; a key with no
     * row maps to null. A failure is reported and every key reads as
     * missing: the entity still renders, with `tombstone: null`.
     *
     * @param  list<int|string>  $ids
     * @return array<string, FeedTombstone|null>
     */
    protected static function loadTombstones(array $ids): array
    {
        $map = array_fill_keys(array_map(strval(...), $ids), null);

        if ($map === []) {
            return [];
        }

        try {
            $model = config('storyfeed.models.tombstone', FeedTombstone::class);

            foreach ($model::query()->whereKey(array_keys($map))->get() as $tombstone) {
                $map[(string) $tombstone->getKey()] = $tombstone;
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $map;
    }

    /**
     * Null rather than an empty list, which is the shape this contract uses
     * for every addition: a nullable sibling present on every node, null until
     * the app says otherwise. `media` reads the same way, and a renderer that
     * already writes `?? []` for one writes it for both.
     *
     * @param  list<array<string, mixed>>  $forms
     * @return list<array<string, mixed>>|null
     */
    private static function bodyOrNull(array $forms): ?array
    {
        return $forms === [] ? null : $forms;
    }
}
