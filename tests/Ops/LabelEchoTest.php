<?php

use Storyfeed\Diagnostics\Severity;
use Storyfeed\Facades\Story;
use Storyfeed\Facades\Storyfeed;
use Workbench\App\Models\Customer;

/*
 * Delivery is labelled "Delivery #{tracking}" without the database; a
 * Customer is labelled by its name, so only from a record.
 */

it('flags a template word the label already says, and suggests removing it', function () {
    Story::for('delivery')->verb('ship')->headline(':actor shipped delivery :object to :target');

    $finding = Storyfeed::doctor(['echo'])->withCode('echo.label')->sole();

    expect($finding->severity)->toBe(Severity::Warning)
        ->and($finding->subject)->toBe(['key' => 'delivery.ship', 'template' => ':actor shipped delivery :object to :target', 'word' => 'delivery', 'label' => 'Delivery #'])
        ->and($finding->message)->toContain('Remove `delivery` from the template')
        ->and($finding->message)->toContain('`:actor shipped :object to :target`');
});

it('matches stems, and suggests the kind-only headline when the echo is the verb', function () {
    Customer::create(['name' => 'Booking desk']);
    Story::for('customer')->verb('book')->headline(':actor booked :object');

    $finding = Storyfeed::doctor(['echo'])->withCode('echo.label')->sole();

    expect($finding->subject['word'])->toBe('booked')
        ->and($finding->subject['label'])->toBe('Booking desk')
        ->and($finding->message)->toContain('kind-only headline')
        ->and($finding->message)->not->toContain('Remove `booked`');
});

it('checks actorless headlines too', function () {
    Story::for('delivery')->verb('ship')->anonymousHeadline('A delivery :object shipped');

    expect(Storyfeed::doctor(['echo'])->withCode('echo.label')->sole()->message)->toStartWith('Actorless headline `delivery.ship`');
});

it('is quiet for clean templates and for what it cannot label', function () {
    Story::for('delivery')->verb('ship')->headline(':actor shipped :object');
    // Short words never match: "on" is in no stem list.
    Story::for('delivery')->verb('scan')->headline(':actor scanned :object on arrival');
    // A customer with no record has no label to compare.
    Story::for('customer')->verb('book')->headline(':actor booked :object');
    // Wildcards and closures name no one label.
    Story::verb('deliver')->headline(':actor delivered delivery :object');
    Story::for('delivery')->verb('note')->headline(fn () => 'Delivery noted');
    // No :object, nothing to echo.
    Story::for('delivery')->verb('open')->headline(':actor opened a delivery');

    expect(Storyfeed::doctor(['echo'])->all())->toBeEmpty();
});

it('joins -y, -ies and -ied to their stem', function () {
    Story::for('delivery')->verb('deliver')->headline(':actor delivered :object');

    $finding = Storyfeed::doctor(['echo'])->withCode('echo.label')->sole();

    expect($finding->subject)->toMatchArray(['key' => 'delivery.deliver', 'word' => 'delivered', 'label' => 'Delivery #'])
        ->and($finding->message)->toContain('kind-only headline');
});

it('compares stems against a label read from a record', function (string $template, string $label, ?string $word) {
    Customer::create(['name' => $label]);
    Story::for('customer')->verb('act')->headline($template);

    $findings = Storyfeed::doctor(['echo'])->withCode('echo.label');

    expect($findings->map(fn ($finding) => $finding->subject['word'])->all())->toBe($word === null ? [] : [$word]);
})->with([
    'replied over Reply' => [':actor replied to :object', 'Reply #12', 'replied'],
    'body over Bodies' => [':actor edited the body of :object', 'Bodies of work', 'body'],
    'played over Playlist, a control' => [':actor played :object', 'Playlist #4', null],
]);
