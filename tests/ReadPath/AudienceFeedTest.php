<?php

use Illuminate\Database\Eloquent\Relations\Relation;
use Storyfeed\Contracts\HasAudienceIdentity;
use Storyfeed\Exceptions\FeedMisconfigured;
use Storyfeed\Facades\Story as StoryFacade;
use Storyfeed\Facades\Storyfeed;
use Storyfeed\FeedBuilder;
use Storyfeed\FeedEntity;
use Storyfeed\Grouping\Axis;
use Storyfeed\Grouping\Group;
use Storyfeed\Models\Activity;
use Storyfeed\Models\Party;
use Storyfeed\Stories\StoryManifest;
use Storyfeed\Stories\Verb;
use Storyfeed\StoryfeedManager;
use Workbench\App\Models\Customer;
use Workbench\App\Models\User;

/*
 * Audience feeds: the same log through a lens. Verb-restricted, staff
 * identities replaced, bodies stripped unless the verb shares them.
 */

class AudienceStaff extends User implements HasAudienceIdentity
{
    protected $table = 'users';

    public function feedIdentityFor(string $audience): ?array
    {
        return $this->email === 'opted@example.com' ? ['label' => 'Your technician', 'id' => 'tech-1'] : null;
    }
}

class AudienceJob extends Customer
{
    protected $table = 'customers';

    public function toFeed(): FeedEntity
    {
        return FeedEntity::make($this->name, body: 'Internal job notes');
    }
}

beforeEach(function () {
    Relation::morphMap(['staff' => AudienceStaff::class, 'job' => AudienceJob::class]);
    StoryFacade::fallback()->headline(':actor did it');
});

function audienceStaff(string $name, string $email): AudienceStaff
{
    return AudienceStaff::create(['name' => $name, 'email' => $email]);
}

it('refuses to read an audience feed without only()', function () {
    Storyfeed::feed()->audience('customer')->get();
})->throws(FeedMisconfigured::class, 'only()');

it('refuses an audience feed with except() alone', function () {
    Storyfeed::feed()->except(['note'])->audience('customer')->page();
})->throws(FeedMisconfigured::class, 'only()');

it('accepts only() before or after audience()', function () {
    expect(Storyfeed::feed()->audience('customer')->only(['comment'])->get())->toBeEmpty()
        ->and(Storyfeed::feed()->only(['comment'])->audience('customer')->get())->toBeEmpty();
});

it('never shows an internal verb on the customer feed', function () {
    $job = AudienceJob::create(['name' => 'Job 1']);
    $staff = audienceStaff('Real Tech', 'opted@example.com');
    Storyfeed::activity('note', $job)->actor($staff)->publish();
    Storyfeed::activity('comment', $job)->actor($staff)->publish();

    $verbs = Storyfeed::feed()->log()->only(['comment', 'deliver'])->audience('customer')->get()->toArray();

    expect(array_column($verbs, 'verb'))->toBe(['comment']);
});

it('replaces staff with their opted-in identity or the fallback party', function () {
    $job = AudienceJob::create(['name' => 'Job 1']);
    $customer = Customer::create(['name' => 'Cathy Customer']);
    Storyfeed::activity('comment', $job)->actor(audienceStaff('Real Tech', 'opted@example.com'))->publishedAt(now()->subMinutes(3))->publish();
    Storyfeed::activity('comment', $job)->actor(audienceStaff('Hidden Person', 'hidden@example.com'))->publishedAt(now()->subMinutes(2))->publish();
    Storyfeed::activity('comment', $job)->actor($customer)->publishedAt(now()->subMinute())->publish();

    $nodes = Storyfeed::feed()->log()->only(['comment'])
        ->audience('customer', fallback: Party::make('Support team'))->get()->toArray();

    expect($nodes[0]['actor']['label'])->toBe('Cathy Customer')
        ->and($nodes[0]['actor']['type'])->toBe($customer->getMorphClass())
        ->and($nodes[1]['actor']['label'])->toBe('Support team')
        ->and($nodes[1]['actor']['type'])->toBe((new Party)->getMorphClass())
        ->and($nodes[2]['actor'])->toMatchArray(['type' => 'storyfeed.identity', 'id' => 'tech-1', 'label' => 'Your technician', 'link' => null, 'data' => []])
        ->and(Storyfeed::feed()->log()->only(['comment'])->audience('customer')->get()->toArray()[1]['actor'])->toBeNull();
});

it('leaks no staff type, id or name anywhere in the payload, groups and entity map included', function () {
    $job = AudienceJob::create(['name' => 'Job 1']);
    Storyfeed::axes([Axis::make('inbox')->key(fn (Activity $activity) => (string) $activity->object_id)->fallback()], merge: false);
    $a = audienceStaff('Zelda Secretname', 'opted@example.com');
    $b = audienceStaff('Quentin Hiddenname', 'hidden@example.com');
    foreach ([$a, $b, $a] as $i => $staff) {
        Storyfeed::activity('comment', $job)->actor($staff)->publishedAt(now()->subSeconds(5 - $i))->publish();
    }

    $feed = fn () => Storyfeed::feed()->only(['comment'])->audience('customer', fallback: ['label' => 'Our team']);
    $page = $feed()->get()->toArray();
    $map = $feed()->inlineEntities(false)->page()->toArray();
    $json = json_encode([$page, $map]);

    expect($page[0]['kind'])->toBe('group')
        ->and(array_column($page[0]['sample']['actors'], 'label'))->toContain('Your technician', 'Our team')
        ->and($map['entities'])->not->toBeEmpty()
        ->and($json)->not->toContain('Secretname')->not->toContain('Hiddenname')
        ->not->toContain('"staff"')->not->toContain('opted@')
        ->and(collect([...$page[0]['sample']['actors'], ...array_column($page[0]['children'], 'actor'), ...array_values($map['entities'])])
            ->where('type', '!=', 'job')->pluck('id')->filter()->unique()->sort()->values()->all())->toBe(['tech-1']);
});

it('strips bodies and data unless the verb shares them with the audience', function () {
    StoryFacade::verb('deliver')->sharesBodiesWith('customer');
    $job = AudienceJob::create(['name' => 'Job 1']);
    Storyfeed::activity('comment', $job)->data(['secret' => 1])->publishedAt(now()->subMinute())->publish();
    Storyfeed::activity('deliver', $job)->data(['eta' => 'today'])->publish();

    $nodes = Storyfeed::feed()->log()->only(['comment', 'deliver'])->audience('customer')->get()->toArray();
    $staff = Storyfeed::feed()->log()->get()->toArray();

    expect($nodes[0]['verb'])->toBe('deliver')
        ->and($nodes[0]['object']['body'])->not->toBeNull()
        ->and($nodes[0]['data'])->toBe(['eta' => 'today'])
        ->and($nodes[1]['object']['body'])->toBeNull()
        ->and($nodes[1]['data'])->toBeNull()
        ->and($staff[1]['object']['body'])->not->toBeNull()
        ->and($staff[1]['data'])->toBe(['secret' => 1]);
});

it('leaves the staff feed unchanged', function () {
    $job = AudienceJob::create(['name' => 'Job 1']);
    Storyfeed::activity('comment', $job)->actor(audienceStaff('Real Tech', 'hidden@example.com'))->publish();

    $node = Storyfeed::feed()->get()->toArray()[0];

    expect($node['actor']['type'])->toBe('staff')->and($node['actor']['label'])->toBe('Real Tech');
});

it('works inside a named feed and reports one with no allowlist', function () {
    Storyfeed::feeds([
        'portal' => fn (FeedBuilder $feed) => $feed->only(['comment'])->audience('customer'),
        'leaky' => fn (FeedBuilder $feed) => $feed->except(['note'])->audience('customer'),
    ]);

    $codes = collect(Storyfeed::doctor(['feeds'])->toArray()['findings'])->where('code', 'feeds.audience_unrestricted');

    expect(Storyfeed::feed('portal')->declaredAudience())->toBe('customer')
        ->and($codes->pluck('subject.feed')->all())->toBe(['leaky']);
});

it('round-trips sharesBodiesWith through the cached manifest', function () {
    $define = fn () => defineStories(Verb::make('job.deliver')->headline(':actor delivered :object')->sharesBodiesWith('customer', 'member'));
    $define();
    $manifest = app(StoryManifest::class);

    try {
        $this->artisan('storyfeed:cache')->assertSuccessful();
        app()->forgetInstance(StoryfeedManager::class);
        Storyfeed::clearResolvedInstances();
        $define();

        expect($manifest->apply(app(StoryfeedManager::class)))->toBeTrue()
            ->and(Storyfeed::registeredBodyAudiences())->toBe(['job.deliver' => ['customer', 'member']])
            ->and(Storyfeed::sharesBodiesWith('job', 'deliver', 'member'))->toBeTrue()
            ->and(Storyfeed::sharesBodiesWith('job', 'deliver', 'guest'))->toBeFalse();
    } finally {
        $manifest->delete();
    }
});

it('renders headlines from replaced entities and carries no staff name or binding', function () {
    $job = AudienceJob::create(['name' => 'Estimate #1017']);
    StoryFacade::verb('deliver')->headline(':actor delivered :object');
    StoryFacade::for('job')->verb('call')->headline(fn ($context) => $context->actor()?->label().' called about '.$context->object()?->label());
    StoryFacade::verb('comment')->headline(':actor commented on :object')->grouped(Group::on('inbox')->headline(':actors commented :count times'));
    Storyfeed::axes([Axis::make('inbox')->key(fn (Activity $activity) => $activity->verb === 'comment' ? (string) $activity->object_id : null)->fallback()], merge: false);

    $real = audienceStaff('Zelda Secretname', 'opted@example.com');
    $hidden = audienceStaff('Quentin Hiddenname', 'hidden@example.com');
    Storyfeed::activity('deliver', $job)->actor($real)->bind('who', 'Zelda Secretname')->publishedAt(now()->subMinutes(9))->publish();
    Storyfeed::activity('call', $job)->actor($hidden)->publishedAt(now()->subMinutes(8))->publish();
    foreach ([$real, $hidden, $real] as $i => $staff) {
        Storyfeed::activity('comment', $job)->actor($staff)->publishedAt(now()->subSeconds(5 - $i))->publish();
    }

    $nodes = Storyfeed::feed()->only(['deliver', 'call', 'comment'])->audience('customer', fallback: ['label' => 'Our team'])->get()->toArray();
    $byVerb = collect($nodes)->keyBy('verb');
    $json = json_encode($nodes);

    expect($json)->not->toContain('Secretname')->not->toContain('Hiddenname')
        ->and($byVerb['deliver']['headline'])->toBe('Your technician delivered Estimate #1017')
        ->and($byVerb['deliver']['bindings'])->toBeNull()
        ->and($byVerb['call']['headline'])->toBeNull()
        ->and($byVerb['comment']['kind'])->toBe('group')
        ->and($byVerb['comment']['headline'])->toContain('Your technician')->toContain('Our team')
        ->and($byVerb['comment']['children'][0]['headline'])->toBe('Your technician commented on Estimate #1017')
        ->and($byVerb['comment']['children'][1]['headline'])->toBe('Our team commented on Estimate #1017');

    // The staff feed keeps its closure text and stored bindings.
    $staff = collect(Storyfeed::feed()->get()->toArray())->keyBy('verb');
    expect($staff['call']['headline'])->toContain('Quentin Hiddenname')
        ->and($staff['deliver']['bindings'])->toBe(['who' => 'Zelda Secretname']);
});
