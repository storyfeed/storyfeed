<?php

use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\AssertionFailedError;
use Storyfeed\Exceptions\FeedMisconfigured;
use Storyfeed\Facades\Storyfeed;
use Storyfeed\FeedBuilder;
use Storyfeed\Sources\ArraySource;
use Storyfeed\Testing\FeedAudience;
use Workbench\App\Models\Courier;
use Workbench\App\Models\Customer;
use Workbench\App\Models\Delivery;
use Workbench\App\Models\User;

/**
 * hide() leaves out activities naming a record the audience may not read,
 * judged live by the app's own scope. A delivery whose status is `internal`
 * stands in for a note marked internal.
 */
beforeEach(function () {
    $this->ines = User::create(['name' => 'Ines', 'email' => 'ines@example.com']);
    $this->customer = Customer::create(['name' => 'Port Migration']);
    $this->internal = fn (Builder $delivery) => $delivery->where('status', 'internal');
});

function hiddenIds(FeedBuilder $feed): array
{
    return array_column($feed->log()->get()->toArray(), 'id');
}

it('hides the record in every role and keeps every other row', function () {
    $private = Delivery::create(['tracking_number' => 'private', 'status' => 'internal']);
    $public = Delivery::create(['tracking_number' => 'public']);

    $created = Storyfeed::activity()->actor($this->ines)->verb('create', $private)->publish();
    $reply = Storyfeed::activity()->actor($this->ines)->verb('create', $this->customer)->to($private)->publish();
    $kept = Storyfeed::activity()->actor($this->ines)->verb('create', $public)->to($this->customer)->publish();
    $other = Storyfeed::activity()->actor($this->ines)->verb('update', $this->customer)->publish();
    $bare = Storyfeed::activity()->anonymously()->action('sync')->publish();

    $shown = hiddenIds(Storyfeed::feed()->hide(Delivery::class, $this->internal));

    expect($shown)->toBe([$bare->uid, $other->uid, $kept->uid])
        ->not->toContain($created->uid)
        ->not->toContain($reply->uid);
});

it('reads the flag live, so a record marked private after it was recorded leaves the feed', function () {
    $delivery = Delivery::create(['tracking_number' => 'later']);
    $activity = Storyfeed::activity()->actor($this->ines)->verb('create', $delivery)->publish();
    $feed = fn () => hiddenIds(Storyfeed::feed()->hide(Delivery::class, $this->internal));

    expect($feed())->toBe([$activity->uid]);

    $delivery->update(['status' => 'internal']);

    expect($feed())->toBe([]);
});

it('fails closed for a deleted record of the hidden type only', function () {
    $delivery = Delivery::create(['tracking_number' => 'public, then deleted']);
    $gone = Customer::create(['name' => 'Gone']);
    Storyfeed::activity()->actor($this->ines)->verb('create', $delivery)->publish();
    $customerRow = Storyfeed::activity()->actor($this->ines)->verb('create', $gone)->publish();

    $delivery->delete();
    $gone->delete();

    expect(hiddenIds(Storyfeed::feed()->hide(Delivery::class, $this->internal)))->toBe([$customerRow->uid])
        ->and(hiddenIds(Storyfeed::feed()))->toHaveCount(2);
});

it('narrows group counts and children', function () {
    $deliveries = collect(range(1, 3))->map(fn (int $n) => Delivery::create(['tracking_number' => "public-{$n}"]));
    $private = Delivery::create(['tracking_number' => 'private', 'status' => 'internal']);

    foreach ($deliveries->push($private) as $delivery) {
        Storyfeed::activity()->actor($this->ines)->verb('create', $delivery)->to($this->customer)->publish();
    }

    $group = Storyfeed::feed()->hide(Delivery::class, $this->internal)->live()->get()->toArray()[0];

    expect($group['kind'])->toBe('group')
        ->and($group['count'])->toBe(3)
        ->and(collect($group['children'])->pluck('object.id'))->not->toContain((string) $private->getKey());
});

it('accepts a model, a class or a morph alias, and refuses anything else', function () {
    $private = Delivery::create(['tracking_number' => 'private', 'status' => 'internal']);
    Storyfeed::activity()->actor($this->ines)->verb('create', $private)->publish();

    foreach ([Delivery::class, new Delivery, 'delivery'] as $type) {
        expect(hiddenIds(Storyfeed::feed()->hide($type, $this->internal)))->toBe([]);
    }

    expect(fn () => Storyfeed::feed()->hide('missing-alias', $this->internal))
        ->toThrow(InvalidArgumentException::class, 'hide() cannot resolve type [missing-alias]');
});

it('cannot be read from a source with no stored history', function () {
    expect(fn () => Storyfeed::feed()->source(new ArraySource([]))->hide(Delivery::class, $this->internal)->get())
        ->toThrow(FeedMisconfigured::class, 'hide()');
});

it('lets a named feed hide a type and pins it with FeedAudience', function () {
    $internal = $this->internal;
    Storyfeed::feeds([
        'customer' => fn (FeedBuilder $feed) => $feed->only(['create'])->hide(Delivery::class, $internal),
        'staff' => fn (FeedBuilder $feed) => $feed->only(['create']),
    ]);
    $private = Delivery::create(['tracking_number' => 'private', 'status' => 'internal']);
    Storyfeed::activity()->actor($this->ines)->verb('create', $private)->publish();

    FeedAudience::assertHides('customer', [Delivery::class, 'delivery']);

    expect(hiddenIds(Storyfeed::feed('customer')))->toBe([])
        ->and(hiddenIds(Storyfeed::feed('staff')))->toHaveCount(1)
        ->and(fn () => FeedAudience::assertHides('staff', Delivery::class))
        ->toThrow(AssertionFailedError::class, 'does not hide these types');
});

it('hides a string-keyed record', function () {
    $private = Courier::create(['name' => 'internal']);
    $public = Courier::create(['name' => 'public']);
    Storyfeed::activity()->actor($this->ines)->verb('create', $private)->publish();
    $kept = Storyfeed::activity()->actor($this->ines)->verb('create', $public)->publish();

    expect(hiddenIds(Storyfeed::feed()->hide(Courier::class, fn (Builder $courier) => $courier->where('name', 'internal'))))
        ->toBe([$kept->uid]);
});
