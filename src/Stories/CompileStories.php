<?php

namespace Storyfeed\Stories;

use Closure;
use Storyfeed\ActivityStreams\CoreType;
use Storyfeed\ActivityStreams\ObjectType;
use Storyfeed\Exceptions\StoryMisconfigured;
use Storyfeed\FeedHeadline;
use Storyfeed\FeedNoun;
use Storyfeed\Grouping\Group;
use Storyfeed\StoryfeedManager;

/**
 * Compiles modern story definitions into the internal registry arrays.
 *
 * The compiler rejects four authoring mistakes before traffic reaches the
 * read path:
 *
 *   1. A composite group with no `*.{verb}` singular entry — the second,
 *      unlisted registry a consumer only discovered from doctor output after
 *      following every documented step.
 *   2. An aggregate token the axis does not pin — the documented lie class,
 *      caught before any traffic exists rather than after.
 *   3. An unregistered axis, whose grammar would never resolve. The doctor can
 *      still diagnose historical cached entries after an axis is removed.
 *   4. Two ordinary stories authoring the same field/key. Every registry entry
 *      is claimed, and the error names both sources (`file:line` for
 *      the registrar and ad-hoc definitions, the class for Story classes).
 *      Action bindings retain their original owner. Explicit
 *      override() declarations replace only supplied fields in a second
 *      layer, whose competing owners still conflict.
 *
 * Output is closure-free unless a definition authored a closure headline
 * (the registrar allows it). Closure-free output is var_export-able into the
 * manifest; FeedHeadline and FeedNoun export themselves.
 *
 * @phpstan-type Compiled array{
 *     grammar: array<string, string|Closure|FeedHeadline>,
 *     aggregateGrammar: array<string, string|Closure|FeedHeadline>,
 *     actorlessGrammar: array<string, string|Closure|FeedHeadline>,
 *     icons: array<string, string>,
 *     glyphIntents: array<string, string>,
 *     rails: array<string, string>,
 *     nouns: array<string, string|FeedNoun>,
 *     objectTypes: array<string, ObjectType|string>,
 *     verbs: array<string, mixed>,
 *     missing: array<string, list<string>>,
 *     missingGrammar: array<string, string|Closure|FeedHeadline>,
 *     forget: array<string, bool>,
 *     retention: array<string, string>,
 *     casts: array<string, array<string, string|list<string>>>,
 *     keepLatest: array<string, array{per: list<string>, within: string|null}>,
 *     periods: array<string, string>,
 *     featured: array<string, string>,
 *     recordsChange: array<string, bool>,
 *     bursts: array<string, array{within: string, ceiling: string}>,
 *     queue: array<string, array{connection?: string, queue?: string, delay?: int, afterCommit?: bool, deleteWhenMissingModels?: bool, idempotent?: bool}>,
 *     middleware: array<string, array{middleware: list<string|Closure>, excluded: list<string>}>,
 *     actors: array<string, string>,
 *     actions: array<string, array{uses: string, request: bool, parts: array<string, string>|null}>,
 *     names: array<string, string>,
 *     wheres: array<string, array<string, list<string>>>,
 * }
 */
class CompileStories
{
    /** The registries a compile produces, in the order they are applied. */
    public const REGISTRIES = ['grammar', 'aggregateGrammar', 'actorlessGrammar', 'icons', 'glyphIntents', 'rails', 'nouns', 'objectTypes', 'verbs', 'missing', 'missingGrammar', 'forget', 'retention', 'casts', 'keepLatest', 'periods', 'featured', 'recordsChange', 'bursts', 'queue', 'middleware', 'actors', 'actions', 'names', 'wheres'];

    /**
     * @param  array<int, Verb>  $definitions
     * @return Compiled
     */
    public function __invoke(array $definitions, StoryfeedManager $storyfeed): array
    {
        $grammar = [];
        $aggregateGrammar = [];
        $actorlessGrammar = [];
        $icons = [];
        $glyphIntents = [];
        $rails = [];
        $nouns = [];
        $objectTypes = [];
        $verbs = [];
        $missing = [];
        $missingGrammar = [];
        $forget = [];
        $retention = [];
        $casts = [];
        $keepLatest = [];
        $periods = [];
        $featured = [];
        $recordsChange = [];
        $bursts = [];
        $queue = [];
        $middleware = [];
        $actors = [];
        $actions = [];
        $names = [];
        $wheres = [];

        /** @var array<string, string> $owners registry:key => the story that authored it */
        $owners = [];

        /** @var array<string, array{0: string, 1: string|null}> $defined type.verb => [the first source, the action that owns it] */
        $defined = [];

        /** @var array<string, string> $classVerbs a message class => its verb */
        $classVerbs = [];

        // Names keep their existing registration-order/uniqueness rules.
        foreach ($definitions as $definition) {
            foreach ($definition->names() as $key => $name) {
                $names[$name] = $key;
            }
        }

        // Validate ordinary owners before applying explicit supplied fields.
        // An overlay must neither hide an ordinary conflict nor depend on
        // which provider booted first. Each layer has its own owner map.
        $overrides = array_values(array_filter($definitions, fn (Verb $definition) => $definition->isOverride()));
        // Stable for same-source duplicates; disjoint explicit contributions
        // get the same serialized order regardless of provider boot order.
        usort($overrides, fn (Verb $a, Verb $b) => $a->source <=> $b->source);
        $definitions = [
            ...array_filter($definitions, fn (Verb $definition) => ! $definition->isOverride()),
            ...$overrides,
        ];
        $overriding = false;

        foreach ($definitions as $definition) {
            $verb = $definition->verb;
            $source = $definition->source;
            $override = $definition->isOverride();

            if ($override && ! $overriding) {
                $owners = [];
                $overriding = true;
            }

            if (($uses = $definition->action()) !== null && ! str_contains($uses, '@')
                && ($classVerbs[$uses] ??= $verb) !== $verb) {
                throw StoryMisconfigured::storyBoundTwice($uses, [$classVerbs[$uses], $verb]);
            }

            foreach ($definition->objectTypes as $alias) {
                $key = "{$alias}.{$verb}";

                if ($verb !== '*' && ! $override) {
                    $this->define($defined, $key, $source, $definition->action());
                }

                if (($template = $definition->template()) !== null) {
                    $this->claim($owners, 'grammar', $key, $source);
                    $grammar[$key] = $template;
                }

                if (($anonymous = $definition->anonymousTemplate()) !== null) {
                    $this->claim($owners, 'actorlessGrammar', $key, $source);
                    $actorlessGrammar[$key] = $anonymous;
                }

                if (($icon = $definition->iconToken()) !== null) {
                    $this->claim($owners, 'icons', $key, $source);
                    $icons[$key] = $icon;
                }

                if (($intent = $definition->glyphIntent()) !== null) {
                    $this->claim($owners, 'glyphIntents', $key, $source);
                    $glyphIntents[$key] = $intent;
                }

                if (($rail = $definition->railLead()) !== null) {
                    $this->claim($owners, 'rails', $key, $source);
                    $rails[$key] = $rail;
                }

                if (($noun = $definition->nounForms()) !== null) {
                    $nounKey = $this->nounKey($alias, $verb, $source);
                    $this->claim($owners, 'nouns', $nounKey, $source);
                    $nouns[$nounKey] = $noun;
                }

                // The roles a tombstone makes the activity redundant through,
                // on the same `type.verb` ladder: `->missing()` declares the
                // whole set, so it is one entry, never merged.
                if (($roles = $definition->missingRoles()) !== null) {
                    $this->claim($owners, 'missing', $key, $source);
                    $missing[$key] = $roles;
                }

                if (($missingTemplate = $definition->missingTemplate()) !== null) {
                    $this->claim($owners, 'missingGrammar', $key, $source);
                    $missingGrammar[$key] = $missingTemplate;
                }

                // Only what a definition said: one that says nothing leaves
                // the key to a wildcard, and `false` overrides one.
                if (($forgets = $definition->forgetsWhenMissing()) !== null) {
                    $this->claim($owners, 'forget', $key, $source);
                    $forget[$key] = $forgets;
                }

                // How long the verb's activities are kept: an ISO 8601
                // duration, or `forever`. Unsaid, the global window stands.
                if (($window = $definition->retention()) !== null) {
                    $this->claim($owners, 'retention', $key, $source);
                    $retention[$key] = $window;
                }

                // Keep declarations separate; the read ladder merges their data keys.
                if (($dataCasts = $definition->dataCasts()) !== null) {
                    foreach ($dataCasts as $dataKey => $cast) {
                        $castType = trim(strtolower(is_array($cast) ? $cast[0] : $cast));

                        if ($castType === 'encrypted' || str_starts_with($castType, 'encrypted:') || $castType === 'hashed') {
                            throw StoryMisconfigured::unsupportedDataCast($key, $dataKey, $castType);
                        }
                    }

                    if ($override) {
                        foreach (array_keys($dataCasts) as $dataKey) {
                            $this->claim($owners, 'casts', "{$key}:{$dataKey}", $source);
                        }
                    } else {
                        $this->claim($owners, 'casts', $key, $source);
                    }

                    $casts[$key] = $override ? [...($casts[$key] ?? []), ...$dataCasts] : $dataCasts;
                }

                // Which rows a publish supersedes: the roles it keys on and
                // the window, both scalars. Unsaid, every row is kept.
                if (($latest = $definition->latestKept()) !== null) {
                    $this->claim($owners, 'keepLatest', $key, $source);
                    $keepLatest[$key] = $latest;
                }

                // The calendar period its groups live in, as the Period's
                // value. Unsaid, a broader definition's, or a day.
                if (($burst = $definition->burstWindows()) !== null) {
                    $this->claim($owners, 'bursts', $key, $source);
                    $bursts[$key] = $burst;
                }

                if (($period = $definition->period()) !== null) {
                    $this->claim($owners, 'periods', $key, $source);
                    $periods[$key] = $period->value;
                }

                // The role its rows draw, or '' for none. Unsaid, a broader
                // definition's, or the object.
                if (($role = $definition->featured()) !== null) {
                    $this->claim($owners, 'featured', $key, $source);
                    $featured[$key] = $role;
                }

                // Whether its rows record their change in the result role.
                // Unsaid, a broader definition's, or not.
                if (($changes = $definition->changeRecorded()) !== null) {
                    $this->claim($owners, 'recordsChange', $key, $source);
                    $recordsChange[$key] = $changes;
                }

                // Where a queued publish goes: scalars, as a job's
                // `$connection` and `$queue` are. Unsaid, the call site's
                // and then the queue config's defaults stand.
                if (($queueing = $definition->queueing()) !== null) {
                    if ($override) {
                        foreach (array_keys($queueing) as $option) {
                            $this->claim($owners, 'queue', "{$key}:{$option}", $source);
                        }
                    } else {
                        $this->claim($owners, 'queue', $key, $source);
                    }

                    $queue[$key] = $override ? [...($queue[$key] ?? []), ...$queueing] : $queueing;
                }

                // Story middleware as declared: names, not classes, as
                // route:cache keeps them, so aliases and groups resolve when
                // the activity is published. The same declaration twice (a
                // `Story::middleware()` group around two lines for one key)
                // is one declaration, not a conflict.
                if (($declared = $definition->declaredMiddleware()) !== null) {
                    if ($override || ! isset($middleware[$key]) || $middleware[$key] !== $declared) {
                        $this->claim($owners, 'middleware', $key, $source);
                    }

                    $middleware[$key] = $declared;
                }

                // The types each constrained role may be, as morph aliases,
                // checked at every publish: route:cache keeps a route's
                // `wheres` the same way. Identical constraints from two lines
                // (a group around both) are one declaration.
                if (($constraints = $definition->wheres()) !== []) {
                    if ($override) {
                        foreach (array_keys($constraints) as $role) {
                            $this->claim($owners, 'wheres', "{$key}:{$role}", $source);
                        }
                    } elseif (! isset($wheres[$key]) || $wheres[$key] !== $constraints) {
                        $this->claim($owners, 'wheres', $key, $source);
                    }

                    $wheres[$key] = $override ? [...($wheres[$key] ?? []), ...$constraints] : $constraints;
                }

                // A fixed actor. An action that takes the request chooses its
                // actor at each publish, so what the blank one gave is moot.
                if (! $definition->takesRequest() && ($actor = $definition->actorGiven()) !== null) {
                    if (! is_string($actor)) {
                        throw StoryMisconfigured::compiledModelActor($source);
                    }

                    $this->claim($owners, 'actors', $key, $source);
                    $actors[$key] = $actor;
                }

                // `verb → Class@method`, as route:cache stores `action.uses`,
                // so nothing downstream reflects over a Story class again.
                if (($uses = $definition->action()) !== null) {
                    $this->claim($owners, 'actions', $key, $source);
                    $actions[$key] = [
                        'uses' => $uses,
                        'request' => $definition->takesRequest(),
                        'parts' => $definition->takesRequest() ? $definition->compiledParts() : null,
                    ];
                }

                if (($objectType = $definition->objectActivityStreamsType()) !== null) {
                    if ($alias === '*') {
                        throw StoryMisconfigured::wildcardObjectType($source);
                    }

                    $this->claim($owners, 'objectTypes', $alias, $source);
                    $objectTypes[$alias] = $objectType;
                }
            }

            // `order.*` is a wildcard KEY, not a verb: declaring `*` would put
            // it in storyfeed:verbs and let it satisfy verbs.strict.
            if ($verb !== '*') {
                // AS2 activity type belongs to the VERB, not type.verb.
                // Ordinary declarations retain their existing convention.
                if ($override && $definition->activityType() !== null) {
                    $this->claim($owners, 'verbs', $verb, $source);
                }

                // Registered even when $type is null, reusing the verb
                // registry's own fallback. Without this, strict mode throws
                // UnknownVerb for every story-authored verb whose vocabulary
                // is not also in an enum — a guaranteed day-one bug report.
                // A definition without a type never erases one another
                // definition of the verb declared.
                $verbs[$verb] = $definition->activityType()
                    ?? $verbs[$verb]
                    ?? StoryfeedManager::DEFAULT_VERBS[$verb]
                    ?? CoreType::Activity->value;
            }

            foreach ($definition->groupList() as $group) {
                $this->compileGroup($group, $definition, $storyfeed, $aggregateGrammar, $grammar, $owners);
            }

            $this->assertCompositeHasParentGrammar($definition, $grammar);
        }

        return [
            'grammar' => $grammar,
            'aggregateGrammar' => $aggregateGrammar,
            'actorlessGrammar' => $actorlessGrammar,
            'icons' => $icons,
            'glyphIntents' => $glyphIntents,
            'rails' => $rails,
            'nouns' => $nouns,
            'objectTypes' => $objectTypes,
            'verbs' => $verbs,
            'missing' => $missing,
            'missingGrammar' => $missingGrammar,
            'forget' => $forget,
            'retention' => $retention,
            'casts' => $casts,
            'keepLatest' => $keepLatest,
            'periods' => $periods,
            'featured' => $featured,
            'recordsChange' => $recordsChange,
            'bursts' => $bursts,
            'queue' => $queue,
            'middleware' => $middleware,
            'actors' => $actors,
            'actions' => $actions,
            'names' => $names,
            'wheres' => $wheres,
        ];
    }

    /**
     * What `storyfeed:cache` refuses and a request lets pass: two stories
     * with one name, where the last would win silently, as `route:cache`
     * refuses two routes with one name
     * (Illuminate/Routing/AbstractRouteCollection.php,
     * addToSymfonyRoutesCollection()). And one key with two names, since a
     * row's name is looked up from its key and only one could be it.
     *
     * The same name on the same key twice is one name, not a duplicate:
     * lines for one key merge into one verb.
     *
     * @param  array<int, Verb>  $definitions
     */
    public function assertNamesCacheable(array $definitions): void
    {
        /** @var array<string, array{0: string, 1: string}> $byName name => [key, source] */
        $byName = [];

        /** @var array<string, array{0: string, 1: string}> $byKey key => [name, source] */
        $byKey = [];

        foreach ($definitions as $definition) {
            foreach ($definition->names() as $key => $name) {
                $this->assertNameCacheable($byName, $byKey, $name, $key, $definition->source);
            }
        }
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $byName
     * @param  array<string, array{0: string, 1: string}>  $byKey
     */
    protected function assertNameCacheable(array &$byName, array &$byKey, string $name, string $key, string $source): void
    {
        if (isset($byName[$name]) && $byName[$name][0] !== $key) {
            throw StoryMisconfigured::duplicateName($name, $key, $source, ...$byName[$name]);
        }

        if (isset($byKey[$key]) && $byKey[$key][0] !== $name) {
            throw StoryMisconfigured::keyNamedTwice($key, $name, $source, ...$byKey[$key]);
        }

        $byName[$name] ??= [$key, $source];
        $byKey[$key] ??= [$name, $source];
    }

    /**
     * The noun registry speaks three keys: `type.verb`, `type`, and `*`.
     * A fallback definition (`order.*`) is the type's noun; `*.*` is the
     * global one. There is no `*.verb` noun — a noun describes a KIND of
     * thing, and a verb only refines it — so an unscoped verb can't have one.
     */
    protected function nounKey(string $alias, string $verb, string $source): string
    {
        return match (true) {
            $verb === '*' => $alias,
            $alias === '*' => throw StoryMisconfigured::unscopedNoun($source, $verb),
            default => "{$alias}.{$verb}",
        };
    }

    /**
     * @param  array<string, string|Closure|FeedHeadline>  $aggregateGrammar
     * @param  array<string, string|Closure|FeedHeadline>  $grammar
     * @param  array<string, string>  $owners
     */
    protected function compileGroup(
        Group $group,
        Verb $definition,
        StoryfeedManager $storyfeed,
        array &$aggregateGrammar,
        array &$grammar,
        array &$owners,
    ): void {
        $verb = $definition->verb;
        $source = $definition->source;
        $template = $group->template();

        // Derived from the axis's compiled recipe — the same derivation the
        // doctor check and the presenter's fallback guard already use.
        $allowed = $storyfeed->aggregateTokens($group->axis);

        if ($allowed === null) {
            throw StoryMisconfigured::unknownAxis($source, $group->axis, array_keys($storyfeed->registeredAxes()));
        }

        if ($template !== null) {
            if (is_string($template)) {
                preg_match_all('/:[a-z]+/', $template, $matches);

                foreach (array_diff(array_unique($matches[0]), $allowed) as $token) {
                    throw StoryMisconfigured::unpinnedToken($source, $group->axis, $token, $allowed);
                }
            }

            foreach ($this->groupKeys($group, $definition, $storyfeed) as $key) {
                $this->claim($owners, 'aggregateGrammar', $key, $source);
                $aggregateGrammar[$key] = $template;
            }
        }

        if ($group->parentTemplate() !== null) {
            $this->claim($owners, 'grammar', "*.{$verb}", $source);
            $grammar["*.{$verb}"] = $group->parentTemplate();
        }
    }

    /**
     * The aggregate keys a group headline compiles to: what the sentence for
     * a collapsed row is filed under, so the feed finds it again.
     *
     * Written on a verb, it is filed under the verb (`repeat.place`). Written
     * inside `Story::for(Order::class)`, or in a Story class about orders
     * (a resource class method such as `OrderStory::place()`, or a message
     * class such as `OrderWasPlaced`), it is about orders, so it is filed
     * under orders too (`repeat.order.place`), which the read path tries
     * first. Filed under the verb alone, `ReservationWasPlaced` would share
     * the drawer, and three reservations would read "Dana placed 3 orders".
     *
     * A grouping that can gather several types (everything one person did,
     * say) has no one type to file under, so a type's headline for it throws
     * rather than being filed somewhere untrue. Row-backed axes (composite,
     * batch) keep `axis.verb`; their
     * headline belongs to the verb already.
     *
     * Verb::make()/for() keep `axis.verb`.
     *
     * @return list<string>
     */
    protected function groupKeys(Group $group, Verb $definition, StoryfeedManager $storyfeed): array
    {
        $verb = $definition->verb;
        $method = $this->classMethod($definition);

        $axis = $storyfeed->axis($group->axis);

        // Row-backed headlines belong to the verb.
        if ((! $definition->isTypeScoped() && $method === null) || $axis?->isRowBacked() === true) {
            return ["{$group->axis}.{$verb}"];
        }

        if ($verb === '*') {
            throw StoryMisconfigured::typeScopedFallbackGroup($definition->source, $definition->objectTypes[0]);
        }

        if (! $storyfeed->pinsType($group->axis, 'object')) {
            throw $method === null
                ? StoryMisconfigured::typeScopedGroup($definition->source, $group->axis, $verb, $definition->objectTypes[0])
                : StoryMisconfigured::classGroupSpansTypes($method, $group->axis, $verb, $definition->objectTypes[0]);
        }

        return array_map(fn (string $alias) => "{$group->axis}.{$alias}.{$verb}", $definition->objectTypes);
    }

    /**
     * The Story class method that wrote a definition's group headlines, for
     * one about a type: `App\Stories\OrderStory@place` from a resource
     * class, `App\Stories\OrderWasPlaced@groups` from a message class;
     * null for anything else.
     */
    protected function classMethod(Verb $definition): ?string
    {
        $action = $definition->action();

        if ($action === null || in_array('*', $definition->objectTypes, true)) {
            return null;
        }

        return str_contains($action, '@') ? $action : "{$action}@groups";
    }

    /**
     * A composite parent carries no object of its own, so `{type}.{verb}` never
     * resolves for it and it needs `*.{verb}`. Accept that entry from ANY
     * source — this story's parentHeadline(), another story declaring
     * objectType '*', or an unscoped fluent declaration — because all three are
     * legitimate and the point is only that it exists.
     *
     * @param  array<string, string|Closure|FeedHeadline>  $grammar
     */
    protected function assertCompositeHasParentGrammar(Verb $definition, array $grammar): void
    {
        $composite = array_filter(
            $definition->groupList(),
            fn (Group $group) => $group->axis === 'composite',
        );

        if ($composite === []) {
            return;
        }

        if (! array_key_exists("*.{$definition->verb}", $grammar)) {
            throw StoryMisconfigured::missingParentGrammar($definition->source, $definition->verb);
        }
    }

    /**
     * A verb an action or a message class defines is defined there
     * whole, as a route bound to a controller is: any other definition of
     * the same `type.verb`, whatever it says, is a conflict naming both.
     * Lines in the file may still share a key between them, each saying a
     * different part, as they always could.
     *
     * @param  array<string, array{0: string, 1: string|null}>  $defined
     */
    protected function define(array &$defined, string $key, string $source, ?string $action): void
    {
        $defined[$key] ??= [$source, null];
        $defined[$key][1] ??= $action;

        if ($defined[$key][0] !== $source && $defined[$key][1] !== null) {
            throw StoryMisconfigured::verbDefinedTwice($key, $defined[$key][0], $source);
        }
    }

    /**
     * @param  array<string, string>  $owners
     */
    protected function claim(array &$owners, string $registry, string $key, string $source): void
    {
        $claim = "{$registry}:{$key}";

        if (isset($owners[$claim]) && $owners[$claim] !== $source) {
            throw StoryMisconfigured::conflictingStories($key, $owners[$claim], $source);
        }

        $owners[$claim] = $source;
    }
}
