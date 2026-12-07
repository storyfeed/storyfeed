<?php

use Storyfeed\Facades\Story as StoryFacade;
use Storyfeed\Facades\Storyfeed;
use Storyfeed\Grouping\Axis;
use Storyfeed\Models\Activity;
use Storyfeed\Sources\Entry;
use Storyfeed\Stories\StoryManifest;
use Storyfeed\Stories\Verb;
use Storyfeed\StoryfeedManager;
use Storyfeed\Support\FeedItem;
use Workbench\App\Models\User;

/*
 * `rail` (additive, 2026-12-07): which fact a row leads with on the feed's
 * rail — the actor's face or the activity's glyph. Null leaves the feed's own.
 */

it('emits the verb rail on activity and group nodes', function () {
    StoryFacade::fallback()->headline(':actor did it');
    StoryFacade::verb('comment')->rail('actor');
    $sally = User::create(['name' => 'Sally', 'email' => 's@example.com']);

    Storyfeed::activity()->actor($sally)->verb('comment')->publishedAt(now()->subMinute())->publish();
    $single = Storyfeed::feed()->get()->toArray()[0];

    Storyfeed::axes([Axis::make('inbox')->key(fn (Activity $activity) => (string) $activity->actor_id)->fallback()], merge: false);

    foreach (range(1, 3) as $i) {
        Storyfeed::activity()->actor($sally)->verb('comment')->publishedAt(now()->subSeconds(4 - $i))->publish();
    }
    $group = Storyfeed::feed()->get()->toArray()[0];

    expect($single['kind'])->toBe('activity')
        ->and($single['rail'])->toBe('actor')
        ->and(FeedItem::of($single)->rail())->toBe('actor')
        ->and($group['kind'])->toBe('group')
        ->and($group['rail'])->toBe('actor');
});

it('emits null for a verb with no rail', function () {
    Storyfeed::activity()->actor(User::create(['name' => 'S', 'email' => 's@example.com']))->verb('ping')->publish();

    $node = Storyfeed::feed()->get()->toArray()[0];

    expect($node)->toHaveKey('rail')->and($node['rail'])->toBeNull()
        ->and(Storyfeed::rail(null, 'ping'))->toBeNull();
});

it('rejects anything but actor or activity', function () {
    Verb::make('post.comment')->rail('face');
})->throws(InvalidArgumentException::class, "'actor' or 'activity'");

it('rejects a bad entry rail', function () {
    Entry::make()->rail('face');
})->throws(InvalidArgumentException::class, "'actor' or 'activity'");

it('lets an entry rail win over the verb', function () {
    StoryFacade::verb('post')->rail('actor');

    $node = Storyfeed::compose()
        ->add(fn (Entry $entry) => $entry->by('Tomás')->action('post', ['type' => 'note', 'label' => 'N'])->rail('activity')->publishedAt(now()))
        ->get()->toArray()[0];

    expect($node['rail'])->toBe('activity');
});

it('round-trips through the cached manifest', function () {
    $define = fn () => defineStories(Verb::make('delivery.confirm')->headline(':actor confirmed :object')->rail('activity'));
    $define();
    $manifest = app(StoryManifest::class);

    try {
        $this->artisan('storyfeed:cache')->assertSuccessful();
        app()->forgetInstance(StoryfeedManager::class);
        Storyfeed::clearResolvedInstances();
        $define();

        expect($manifest->apply(app(StoryfeedManager::class)))->toBeTrue()
            ->and(Storyfeed::registeredRails())->toBe(['delivery.confirm' => 'activity'])
            ->and(Storyfeed::rail('delivery', 'confirm'))->toBe('activity');
    } finally {
        $manifest->delete();
    }
});
