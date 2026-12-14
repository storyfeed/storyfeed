<?php

use Illuminate\Support\Facades\DB;
use Storyfeed\Facades\Story;
use Storyfeed\Facades\Storyfeed;
use Storyfeed\Grouping\Axis;
use Storyfeed\Grouping\Group;
use Storyfeed\Models\Grouping;
use Workbench\App\Models\Customer;
use Workbench\App\Models\Delivery;
use Workbench\App\Models\User;

/*
 * The point of the Axis formalization: a NEW axis needs zero package
 * edits. One registration drives the strategy, curation, the payload,
 * aggregate grammar, and doctor's token validation end to end.
 */

it('drives a custom axis through the whole pipeline from one registration', function () {
    // "Activity in one context/project" — collapse when 2+ distinct actors
    // act in the same context on the same day, whatever they did.
    Storyfeed::axes([
        Axis::make('scene')
            ->key('v:ca!:cid!:d')
            ->eligibleWhenDistinct('actor', min: 2),
    ], merge: false);

    Storyfeed::axes([
        Axis::make('repeat')->key('aa:aid:v:oa:ta:tid:d')->fallback(),
    ]);

    Story::verb('comment')->grouped(Group::on('scene')->headline(':actors commented in :context'));

    $project = Customer::create(['name' => 'Brand Refresh']);

    foreach (['Bob', 'Sally'] as $name) {
        $user = User::create(['name' => $name, 'email' => strtolower($name).'@example.com']);

        Storyfeed::activity()
            ->actor($user)
            ->verb('comment', Delivery::create(['tracking_number' => "N-{$name}"]))
            ->context($project)
            ->publish();
    }

    // Strategy wrote the custom bucket; curation stamped it.
    expect(Grouping::query()->where('bucket', 'scene')->count())->toBe(2)
        ->and(Grouping::query()->where('bucket', 'scene')->where('winner', true)->count())->toBe(2);

    $items = Storyfeed::feed()->get()->toArray();

    // The payload carries the custom axis (renderers must treat unknown
    // axes as generic groups — contract), with the aggregate headline and
    // the derived :context pin honoured.
    expect($items)->toHaveCount(1)
        ->and($items[0]['axis'])->toBe('scene')
        ->and($items[0]['count'])->toBe(2)
        ->and($items[0]['headline_template'])->toBe(':actors commented in :context')
        ->and($items[0]['sample']['objects'])->toHaveCount(2); // the collapsed dimension, listed
});

it('treats registration order as curation priority', function () {
    // Reverse the built-in priority: object above actors.
    $defaults = Storyfeed::registeredAxes();

    Storyfeed::axes([
        $defaults['object'], $defaults['actors'], $defaults['targets'], $defaults['repeat'],
    ], merge: false);

    $project = Customer::create(['name' => 'Concur']);
    $doc = Delivery::create(['tracking_number' => 'Aut Beatae.docx']);

    // Bob revises the doc twice; Sally and Ann once each — actors AND
    // object are both eligible for Bob's rows. With object registered
    // first, Bob's pair now wins object (the inverse of CurationTest's
    // 'actors beat object' expectation under default order).
    $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);
    Storyfeed::activity()->actor($bob)->verb('revise', $doc)->for($project)->publish();
    Storyfeed::activity()->actor($bob)->verb('revise', $doc)->for($project)->publish();

    foreach (['Sally', 'Ann'] as $name) {
        $user = User::create(['name' => $name, 'email' => strtolower($name).'@example.com']);
        Storyfeed::activity()->actor($user)->verb('revise', $doc)->for($project)->publish();
    }

    $axes = collect(Storyfeed::feed()->limit(10)->get()->toArray())->pluck('axis');

    expect($axes)->toContain('object');
});

it('uses the newest member verb on a custom axis that groups different verbs', function () {
    Storyfeed::axes([
        Axis::make('scene')->key('ca!:cid!:d')->eligibleWhenMembers(2),
    ], merge: false);

    $context = Customer::create(['name' => 'Release']);
    $first = Storyfeed::activity('open', 'Checklist')->context($context)
        ->publishedAt(now()->subMinutes(2))->publish();
    $latest = Storyfeed::activity('approve', 'Checklist')->context($context)
        ->publishedAt(now()->subMinute())->publish();

    $node = Storyfeed::feed()->get()->toArray()[0];

    expect($node['kind'])->toBe('group')
        ->and($node['axis'])->toBe('scene')
        ->and($node['count'])->toBe(2)
        ->and($node['verb'])->toBe('approve')
        ->and($node['published_at'])->toBe($latest->published_at->toISOString())
        ->and(array_column($node['children'], 'id'))->toBe([$latest->uid, $first->uid])
        ->and(array_column($node['children'], 'verb'))->toBe(['approve', 'open']);
});

it('inserts custom axes at an explicit priority with before:', function () {
    Storyfeed::axes([
        Axis::make('scene')->key('v:ca!:cid!:d')->eligibleWhenDistinct('actor', min: 2),
    ], before: 'actors');

    // No registry re-declaration needed — the built-ins keep their config
    // thresholds; the custom axis simply outranks them.
    expect(array_keys(Storyfeed::registeredAxes()))
        ->toBe(['scene', 'actors', 'actors_target', 'targets', 'object', 'repeat', 'composite', 'batch', 'context']);

    expect(fn () => Storyfeed::axes([Axis::make('x')->key('v:d')], before: 'nope'))
        ->toThrow(InvalidArgumentException::class, 'nope');
});

it('decides eligibility the same while counting a cluster only up to its minimum', function () {
    Storyfeed::axes([
        Axis::make('scene')->key('ca!:cid!:d')->eligibleWhenDistinct('actor', min: 2),
        Axis::make('crowd')->key('v:ca!:cid!:d')->eligibleWhenMembers(3),
    ], merge: false);
    Storyfeed::axes([Axis::make('repeat')->key('aa:aid:v:oa:ta:tid:d')->fallback()]);

    $project = Customer::create(['name' => 'Brand Refresh']);
    $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);
    $sally = User::create(['name' => 'Sally', 'email' => 'sally@example.com']);
    $comment = fn (User $actor) => Storyfeed::activity()->actor($actor)->verb('note', 'Draft')->context($project)->publish();
    $winners = fn (string $axis) => Grouping::query()->where('bucket', $axis)->where('winner', true)->count();

    // Bob twice: two members but one distinct actor, so the scene is not eligible.
    $comment($bob);
    $comment($bob);
    expect($winners('scene'))->toBe(0);

    // Sally makes two distinct actors, though Bob's rows come first: a limit applied before DISTINCT would see only Bob.
    DB::enableQueryLog();
    $comment($sally);
    $counts = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'count(*)'))->values();
    DB::disableQueryLog();

    expect($winners('scene'))->toBe(3)
        // Each rule's count reads no further than its minimum: two distinct actors, three members.
        ->and($counts->filter(fn (string $sql) => str_contains($sql, 'distinct'))->reject(fn (string $sql) => str_contains($sql, 'limit 2'))->all())->toBe([])
        ->and($counts->contains(fn (string $sql) => str_contains($sql, 'distinct') && str_contains($sql, 'limit 2')))->toBeTrue()
        ->and($counts->contains(fn (string $sql) => ! str_contains($sql, 'distinct') && str_contains($sql, 'limit 3')))->toBeTrue();

    // More actors past the minimum keep the cluster eligible.
    $comment(User::create(['name' => 'Ana', 'email' => 'ana@example.com']));
    expect($winners('scene'))->toBe(4);
});
