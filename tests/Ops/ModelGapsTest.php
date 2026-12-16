<?php

use Storyfeed\ActivityContext;
use Storyfeed\Diagnostics\Severity;
use Storyfeed\Facades\Story;
use Storyfeed\Facades\Storyfeed;
use Workbench\App\Models\Customer;
use Workbench\App\Models\Delivery;
use Workbench\App\Models\User;

/*
 * Model gaps (guide rule 13): facts kept only in an activity's data(), and
 * changes a verb promised to record but didn't.
 */

beforeEach(function () {
    $this->ines = User::create(['name' => 'Ines', 'email' => 'ines@example.com']);
});

it('reports data keys no headline or body shows, and keeps the shown ones and ids', function () {
    Story::for('delivery')->verb('pay')->headline(
        fn (ActivityContext $activity) => $activity->get('settles') ? ':actor marked :object as paid' : ':actor recorded a payment on :object',
    );

    Storyfeed::activity()->actor($this->ines)->verb('pay', Delivery::create(['tracking_number' => 'TN-1']))
        ->data([
            'settles' => true,                                    // read by the headline
            'amount' => 4200,                                     // shown nowhere
            'method' => 'card',                                   // shown nowhere
            'workspace_id' => 7,                                  // an id for links and scope
            'receipt' => ['$body' => 'Acme/Receipt', 'total' => 42], // a body a renderer draws
        ])
        ->publish();

    $finding = Storyfeed::doctor(['gaps'])->withCode('gaps.data_only')->sole();

    expect($finding->severity)->toBe(Severity::Warning)
        ->and($finding->subject)->toBe(['pair' => 'delivery.pay', 'keys' => 'amount, method', 'rows' => 1])
        ->and($finding->message)->toContain('stores `amount`, `method` only on the activity')
        ->and($finding->message)->toContain('or drop them from `data()`');
});

it('counts a key as shown when any sampled row shows it', function () {
    // The headline reads `note` only when it is filled.
    Story::for('delivery')->verb('flag')->headline(
        fn (ActivityContext $activity) => $activity->get('note') === null ? ':actor flagged :object' : ':actor flagged :object: '.$activity->get('note'),
    );
    $delivery = Delivery::create(['tracking_number' => 'TN-2']);

    Storyfeed::activity()->actor($this->ines)->verb('flag', $delivery)->data(['note' => 'Damaged'])->publish();
    Storyfeed::activity()->actor($this->ines)->verb('flag', $delivery)->data(['urgent' => true])->publish();

    expect(Storyfeed::doctor(['gaps'])->withCode('gaps.data_only')->sole()->subject['keys'])->toBe('urgent');
});

it('reports a recordsChange() verb recorded without a result, naming what it features instead', function () {
    Story::for('delivery')->verb('reschedule')->recordsChange();
    Story::verb('move')->recordsChange()->withoutFeature();
    $delivery = Delivery::create(['tracking_number' => 'TN-3']);

    Storyfeed::activity()->actor($this->ines)->verb('reschedule', $delivery)->publish();
    Storyfeed::activity()->actor($this->ines)->verb('reschedule', $delivery)->publish();
    Storyfeed::activity()->actor($this->ines)->verb('move', $delivery)->publish();

    $findings = Storyfeed::doctor(['gaps'])->withCode('gaps.change_unrecorded')->keyBy(fn ($finding) => $finding->subject['pair']);

    expect($findings->keys()->sort()->values()->all())->toBe(['delivery.move', 'delivery.reschedule'])
        ->and($findings['delivery.reschedule']->subject)->toBe(['pair' => 'delivery.reschedule', 'activities' => 2, 'featured' => 'object'])
        ->and($findings['delivery.reschedule']->message)->toContain("can't show what changed until the app records the change")
        ->and($findings['delivery.reschedule']->message)->toContain('feature the object instead')
        ->and($findings['delivery.move']->message)->toContain('feature no role, so they draw no body');
});

it('is quiet for a recordsChange() verb with its result filled, and for verbs that never declared it', function () {
    Story::for('delivery')->verb('reschedule')->recordsChange()->featuringResult();
    $delivery = Delivery::create(['tracking_number' => 'TN-4']);

    Storyfeed::activity()->actor($this->ines)->verb('reschedule', $delivery)->resulting(Customer::create(['name' => 'New slot']))->publish();
    // Same verb on another type, which declared nothing.
    Storyfeed::activity()->actor($this->ines)->verb('reschedule', Customer::create(['name' => 'Port Migration']))->publish();

    expect(Storyfeed::doctor(['gaps'])->all())->toBeEmpty();
});
