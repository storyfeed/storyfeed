<?php

namespace Storyfeed\Facades;

use Illuminate\Support\Facades\Facade;
use Storyfeed\StoryfeedManager;
use Storyfeed\Testing\StoryfeedFake;

/**
 * @method static string|\Closure|null actorlessTemplate(?string $type, string $verb)
 * @method static string|null actorlessTemplateKey(?string $type, string $verb)
 * @method static array<string, string|\Closure|\Storyfeed\FeedHeadline> registeredActorlessGrammar()
 * @method static \Storyfeed\Models\Activity|null publish(\Storyfeed\Stories\Story $story)
 * @method static \Storyfeed\Models\Activity|null publishNow(\Storyfeed\Stories\Story $story)
 * @method static \Storyfeed\PendingActivity route(string|\BackedEnum $name, \Illuminate\Database\Eloquent\Model|string|null $object = null)
 * @method static bool hasNamedStory(string|list<string> $name)
 * @method static string|null namedStory(string $name)
 * @method static string|null storyNameFor(?string $type, string $verb)
 * @method static array<string, string> storyNames()
 * @method static \Storyfeed\PendingActivity activity(string|\Storyfeed\Contracts\FeedVerb|\BackedEnum|null $verb = null, \Illuminate\Database\Eloquent\Model|string|null $object = null)
 * @method static \Storyfeed\Models\Activity record(string|\Storyfeed\Contracts\FeedVerb|\BackedEnum $verb, \Illuminate\Database\Eloquent\Model|string|null $object = null, \Illuminate\Database\Eloquent\Model|string|null $actor = null, \Illuminate\Database\Eloquent\Model|string|null $target = null, \Illuminate\Database\Eloquent\Model|string|null $context = null, array<string, mixed> $data = [], \DateTimeInterface|string|null $publishedAt = null, iterable<int, \Illuminate\Database\Eloquent\Model> $objects = [], \Illuminate\Database\Eloquent\Model|string|null $origin = null, \Illuminate\Database\Eloquent\Model|string|null $result = null, \Illuminate\Database\Eloquent\Model|string|null $instrument = null, bool $anonymous = false, \DateTimeInterface|string|null $startsAt = null, \DateTimeInterface|string|null $endsAt = null, \Illuminate\Database\Eloquent\Model|string|null $location = null, \Illuminate\Database\Eloquent\Model|string|null $generator = null, array<string, mixed> $meta = [], array<string, string|int|float|\Stringable> $bind = [], ?bool $idempotent = null)
 * @method static \Storyfeed\PendingActivity anonymous()
 * @method static mixed context(\Illuminate\Database\Eloquent\Model|string $context, ?callable $callback = null)
 * @method static mixed actor(\Illuminate\Database\Eloquent\Model|string $actor, ?callable $callback = null)
 * @method static \Storyfeed\StoryfeedManager parties(list<string> $names, bool $merge = true)
 * @method static list<string>|null declaredParties()
 * @method static void requireFeedableMorphMap(bool $require = true)
 * @method static bool requiresFeedableMorphMap()
 * @method static bool isRecording()
 * @method static \Storyfeed\StoryfeedManager stopRecording()
 * @method static \Storyfeed\StoryfeedManager startRecording()
 * @method static mixed withoutRecording(callable $callback)
 * @method static mixed recording(callable $callback)
 * @method static \Storyfeed\StoryfeedManager withoutStorage()
 * @method static bool usesStorage()
 * @method static void assertPublished(string|\Storyfeed\Contracts\FeedVerb|\BackedEnum|\Closure $verb, ?\Illuminate\Database\Eloquent\Model $object = null)
 * @method static void assertNotPublished(string|\Storyfeed\Contracts\FeedVerb|\BackedEnum|\Closure $verb, ?\Illuminate\Database\Eloquent\Model $object = null)
 * @method static void assertPublishedCount(int $count, string|\Storyfeed\Contracts\FeedVerb|\BackedEnum|\Closure|null $verb = null)
 * @method static void assertNothingPublished()
 * @method static void assertQueued(string|\Storyfeed\Contracts\FeedVerb|\BackedEnum|\Closure $verb, ?\Illuminate\Database\Eloquent\Model $object = null)
 * @method static void assertNotQueued(string|\Storyfeed\Contracts\FeedVerb|\BackedEnum|\Closure $verb, ?\Illuminate\Database\Eloquent\Model $object = null)
 * @method static void assertQueuedCount(int $count, string|\Storyfeed\Contracts\FeedVerb|\BackedEnum|\Closure|null $verb = null)
 * @method static void assertNothingQueued()
 * @method static \Illuminate\Support\Collection<int, \Storyfeed\Models\Activity> queued(string|\Storyfeed\Contracts\FeedVerb|\BackedEnum|\Closure|null $verb = null)
 * @method static \Illuminate\Support\Collection<int, \Storyfeed\Models\Activity> published(string|\Storyfeed\Contracts\FeedVerb|\BackedEnum|\Closure|null $verb = null)
 * @method static \Storyfeed\FeedBuilder feed(?string $preset = null)
 * @method static \Storyfeed\ComposedFeed compose()
 * @method static \Storyfeed\Contracts\FeedSource source(?string $name = null)
 * @method static \Storyfeed\StoryfeedManager extend(string $driver, \Closure $callback)
 * @method static string|\Storyfeed\FeedNoun|null noun(?string $type, string $verb)
 * @method static array<string, string|\Storyfeed\FeedNoun> registeredNouns()
 * @method static \Storyfeed\StoryfeedManager verbs(array<array-key, \Storyfeed\ActivityStreams\ActivityType|string>|class-string $verbs, bool $merge = true)
 * @method static string|\Closure|null template(?string $type, string $verb)
 * @method static string|\Closure|null missingTemplate(?string $type, string $verb)
 * @method static string|null icon(?string $type, string $verb)
 * @method static string|null glyphIntent(?string $type, string $verb)
 * @method static string|null rail(?string $type, string $verb)
 * @method static array<string, string|list<string>> dataCasts(?string $type, string $verb)
 * @method static \Storyfeed\ActivityStreams\ActivityType|string|null activityType(string $verb)
 * @method static string activityTypeValue(string $verb)
 * @method static \Storyfeed\ActivityStreams\ObjectType|string|null objectType(string $alias)
 * @method static string objectTypeValue(string $alias)
 * @method static array<string, string|\Closure|\Storyfeed\FeedHeadline> registeredGrammar()
 * @method static array<string, string> registeredIcons()
 * @method static array<string, string> registeredGlyphIntents()
 * @method static array<string, string> registeredRails()
 * @method static bool sharesBodiesWith(?string $type, string $verb, string $audience)
 * @method static array<string, list<string>> registeredBodyAudiences()
 * @method static array<string, \Storyfeed\ActivityStreams\ActivityType|string> registeredVerbs()
 * @method static array<string, \Storyfeed\ActivityStreams\ObjectType|string> registeredObjectTypes()
 * @method static \Storyfeed\FeedableRegistration<TModel> feedable<TModel of \Illuminate\Database\Eloquent\Model>(class-string<TModel> $class)
 * @method static list<\Storyfeed\Models\FeedTombstone> tombstone(string $type, iterable<int|string>|int|string $ids, bool $force = false)
 * @method static void deleteFromFeed(\Illuminate\Database\Eloquent\Model $model)
 * @method static void forceDeleteFromFeed(\Illuminate\Database\Eloquent\Model $model)
 * @method static \Storyfeed\StoryfeedManager guessFeedLabelsUsing((\Closure(\Illuminate\Database\Eloquent\Model): ?string)|null $guesser)
 * @method static void resolveActorUsing(\Closure $resolver)
 * @method static void resolveContextUsing(\Closure $callback)
 * @method static \Illuminate\Database\Eloquent\Model|null resolveActor()
 * @method static \Storyfeed\StoryfeedManager axes(array<int, \Storyfeed\Grouping\Axis> $axes, bool $merge = true, ?string $before = null)
 * @method static \Storyfeed\StoryfeedManager bundleables(array<int, string> $aliases, bool $merge = true)
 * @method static \Storyfeed\StoryfeedManager checks(array<int, class-string<\Storyfeed\Contracts\DiagnosticCheck>|\Storyfeed\Contracts\DiagnosticCheck> $checks, bool $merge = true)
 * @method static \Storyfeed\StoryfeedManager feeds(array<int|string, \Closure|\Storyfeed\Feed|class-string<\Storyfeed\Feed>> $feeds, bool $merge = true)
 * @method static array<string, \Storyfeed\FeedDefinition> registeredFeeds()
 * @method static \Storyfeed\StoryfeedManager healers(list<class-string<\Storyfeed\Contracts\FeedHealer>|\Storyfeed\Contracts\FeedHealer> $healers, bool $merge = true)
 * @method static array<string, \Storyfeed\Contracts\FeedHealer> registeredHealers()
 * @method static list<string> feedNames()
 * @method static string|null feedNameFor(string $class)
 * @method static \Storyfeed\FeedDefinition feedDefinition(string $preset)
 * @method static \Storyfeed\StoryfeedManager useCompiledStories(array{grammar: array<string, string>, aggregateGrammar: array<string, string|\Closure|\Storyfeed\FeedHeadline>, icons: array<string, string>, glyphIntents?: array<string, string>, rails?: array<string, string>, verbs: array<string, mixed>} $compiled, list<string> $stories = [])
 * @method static void compileStories()
 * @method static array{grammar: array<string, string>, aggregateGrammar: array<string, string|\Closure|\Storyfeed\FeedHeadline>, icons: array<string, string>, glyphIntents: array<string, string>, rails: array<string, string>, verbs: array<string, mixed>} compiledStories()
 * @method static array<int, \Storyfeed\Stories\Verb> storyDefinitions()
 * @method static array<string, string> storyActions()
 * @method static array<string, string> storyActors()
 * @method static list<\Storyfeed\Stories\Verb|\Storyfeed\Stories\PendingResource|\Storyfeed\Stories\BoundStory> registeredStories()
 * @method static bool hasStory(string $class)
 * @method static string|null boundVerb(string $class)
 * @method static string storyVerb(string $class)
 * @method static array<string, string|\Closure|\Storyfeed\FeedHeadline> registeredAggregateGrammar()
 * @method static string|\Closure|null aggregateTemplate(?string $axis, string $verb, ?string $objectType = null)
 * @method static array<int, string>|null aggregateTokens(string $axis)
 * @method static bool pinsType(string $axis, string $role)
 * @method static array<string, \Storyfeed\Grouping\Axis> registeredAxes()
 * @method static \Storyfeed\Grouping\Axis|null axis(string $name)
 * @method static array<int, string> aggregateAxes()
 * @method static array<int, string> rowBackedBuckets()
 * @method static array<int, string> uncuratedBuckets()
 * @method static \Storyfeed\Grouping\Axis|null fallbackAxis()
 * @method static array<int, string> axesApplicableTo(array<int, string> $filledRoles)
 * @method static array<int, array{0: string, 1: string}> possibleAggregatePairs(array<string, array<int, string>> $roleMap)
 * @method static string|null templateKey(?string $type, string $verb)
 * @method static string|null iconKey(?string $type, string $verb)
 * @method static string|null glyphIntentKey(?string $type, string $verb)
 * @method static string|null railKey(?string $type, string $verb)
 * @method static string|null aggregateTemplateKey(?string $axis, string $verb, ?string $objectType = null)
 * @method static bool declaredVerb(string $verb)
 * @method static bool isBundleable(?string $alias)
 * @method static \Storyfeed\Models\Party party(string $name)
 * @method static \Storyfeed\Diagnostics\Report doctor(array<int, string> $only = [])
 * @method static array<int, string> checkNames()
 *
 * @see StoryfeedManager
 */
class Storyfeed extends Facade
{
    /**
     * Record activities in memory instead of persisting them.
     *
     *   Storyfeed::fake();
     *   // ... exercise the code under test
     *   Storyfeed::assertPublished('confirm', $delivery);
     *
     * Lives on the facade rather than the manager because the facade caches
     * its resolved root — swapping only the container binding would leave
     * the cached instance in place.
     */
    public static function fake(): StoryfeedFake
    {
        $fake = (new StoryfeedFake)->inheritFrom(static::getFacadeRoot());

        static::swap($fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return StoryfeedManager::class;
    }
}
