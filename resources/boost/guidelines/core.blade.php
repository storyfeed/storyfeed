## Storyfeed

Storyfeed records activity feeds for Laravel: an app publishes activities explicitly ("who did what to what") and reads them back as a timeline, grouped rows or per-actor summaries, all from one JSON payload contract. Core is headless; `storyfeed/ui` renders it in Blade. Storyfeed is pre-1.0, so check https://docs.storyfeed.dev before relying on a remembered API. The `storyfeed-development` skill covers grouping, bodies, parties, composed feeds, `keepLatest()` and testing with `Storyfeed::fake()` in more depth.

### Conventions

- Payload v1 is stable and evolves additively within payload major 1, independently of the package version. Read the normative contract at https://docs.storyfeed.dev/reference/payload-contract; ignore unknown keys and pass opaque cursors unchanged. A page's `prev_cursor` is null on the first page and points towards newer nodes on later pages.

- Models that appear in activities implement `Storyfeed\Contracts\Feedable` and use `Storyfeed\Concerns\InteractsWithFeed`; `toFeed()` returns a `FeedEntity`.
- Headlines, icons and group headlines live in `routes/feed.php` (created by `php artisan storyfeed:install`), never inline where the activity is published.
- Verbs are free-form strings in the base form (`place`, `complete`, `reprice`); the headline turns them into prose.
- Roles follow Activity Streams 2.0: `actor`, `object`, `target`, `context`, `origin`, `result`, `instrument`.
- An activity with no actor is anonymous (who did it is unknown). A named non-model participant such as Stripe is a party, not a null actor. Parties are stored in `feed_entities` under the morph alias `storyfeed.entity` (from `storyfeed.morph_alias`), with a `kind` column (`party`; `record` is reserved for non-model objects and nothing writes it yet). Compare with `$party->getMorphClass()`, never a literal alias: an install that kept its tables from before 0.23 pins `storyfeed.party` and `feed_parties`.
- Do not add morph aliases to an existing app just for Storyfeed: it registers only its own alias, and the morph map is app-wide, so aliasing a model such as `User` re-keys its rows in every polymorphic table (Spatie roles included). Migrate those type columns first if you add one.
- Run `php artisan storyfeed:doctor` to check definitions against what is recorded.

### Composing feed entries

Before adding any verb, follow https://docs.storyfeed.dev/cookbook/composing-feed-entries (the `storyfeed-development` skill has the same procedure). First drafts miss these rules most often:

- A headline is one clause: who did what to which record. Amounts, dates, times, reasons and channels go in a body; only a part payment's amount is a headline binding.
- A label is the record's name: type word and printed number (`Invoice INV-0042`), or its name. Never another participant (`Tom Becker (guest of Ines Duarte)`), a status, or a time for a record with an owner or number.
- Every key in `data()` appears in a headline or a body, or is removed: `data()` is never drawn, but every payload carries it. A fact that belongs to a record is that record's `toFeed()` body, featured with `featuringResult()` or the role it fills.
- The actor is whoever acted: the person on duty at a shared device (the device is the `generator`), never the account that paired it or connected an integration. Work the app does on its own is one declared party, the app's name; never `Scheduler`, `Website` or `Door`.
- A verb is one word, the action alone: `log`, `expect`, `pay`, never `log_mail` or `pay_part`. Every new record is `create`, comments and notes included; the per-type headline gives the wording (`Story::for(Comment::class)->verb('create')->headline(':actor commented on :target')`).
- One action on many records is one activity with `objects()`, never `publish()` in a loop; the type's headline and `noun()` word it. Composite headlines are keyed by verb alone, so declare `composite()` only for a verb no other type uses. A group headline names every role its members share.
- Each audience reads its own named feed. Every feed for anyone but full-access staff lists its verbs with `only()` and its types with `objectType()`, names the rest in `except()`, and scopes a person with `involvingDirectly()`, never `involving()` alone. A record one audience may not read (a note flagged internal) is one model with a flag, never a second verb or model: the feed leaves it out with `->hide(Note::class, fn ($note) => $note->internal())`, the model's own scope, which reads the flag live in every role. Never filter it by hand in `query()`.

### Feedable models

@verbatim
<code-snippet name="A Feedable model" lang="php">
use Illuminate\Database\Eloquent\Model;
use Storyfeed\Concerns\InteractsWithFeed;
use Storyfeed\Contracts\Feedable;
use Storyfeed\FeedEntity;

class Order extends Model implements Feedable
{
    use InteractsWithFeed;

    public function toFeed(): FeedEntity
    {
        return FeedEntity::make()->label("Order #{$this->reference}");
    }
}
</code-snippet>
@endverbatim

### Publishing activities

Storyfeed is a side effect, never the source. Dispatch your own domain event where the transition succeeds, have it implement `Storyfeed\Contracts\PublishesToFeed`, and return the activity (without `->publish()`) from `toFeedActivity()`; core's listener publishes it. Business listeners subscribe to your event. Never put business logic (access, billing, subscriptions, mail, notification routing) in a listener on `Storyfeed\Events\ActivityPublished` or `ActivityDeleted`: those don't fire while recording is off, under `Storyfeed::fake()`, or for an idempotent duplicate. Use them for feed presentation only. Publish inline with the builder below only for imports, backfills, commands and one-offs.

`by()` sets the actor (defaulting to the signed-in user), `action($verb, $object)` sets the verb and object, and `to()` sets the target. `data()` stores values frozen at publication. Put user-entered text in a headline with `bind()`, never by concatenating it into the template: `->bind('recipient', $name)` fills `:recipient` exactly as entered, with no segments, tokens or markup read from it, and travels in the payload's `bindings`. For a value known only when the feed is read (nothing stored), return `FeedHeadline::make(':actor sent :object to :recipient')->bind('recipient', $name)` from a headline closure; render-time values merge with stored ones and win on a name conflict.

@verbatim
<code-snippet name="Publish an activity" lang="php">
use Storyfeed\Facades\Storyfeed;

Storyfeed::activity()
    ->by($customer)
    ->action('place', $order)
    ->to($shop)
    ->publish();

// Equivalent, with named arguments:
Storyfeed::record(verb: 'place', object: $order, actor: $customer, target: $shop);
</code-snippet>
@endverbatim

`->queue()` publishes on a worker instead, carrying the signed-in user and any `Storyfeed::actor()` or `Storyfeed::context()` scope. When the app has its own unique index on activities, call `->idempotent()` (or declare `Story::verb('follow')->idempotent()` in routes/feed.php): a duplicate insert then counts as done. Without such an index `idempotent()` does nothing, and doctor warns (`idempotent.no_index`), so `publish()` returns the unsaved activity and a retried job finishes. Never guard a publish with an `exists()` pre-check, which races.

### Headlines in routes/feed.php

Role tokens (`:actor`, `:object`, `:target`, …) become linked labels. Square brackets mark an optional segment that is dropped when its role is empty.

@verbatim
<code-snippet name="Define a headline" lang="php">
use App\Models\Order;
use Storyfeed\Facades\Story;

Story::for(Order::class)
    ->verb('place')
    ->headline(':actor placed :object[ with :target]')
    ->icon('shopping-bag');
</code-snippet>
@endverbatim

A verb's `rail('actor')` or `rail('activity')` says which fact its rows lead with on the feed's rail: the actor's face for a person's (or the system's) own voice or action, such as a comment, or the activity's glyph for what happened to the record. Nodes carry it as `rail`, null when unset, so the feed's own rail applies. Any other value throws. A composed `Entry::rail()` wins over the verb's, and `Storyfeed::rail($type, $verb)` resolves it.

### Grouping

Related activities collapse into one row. Give each group axis its own headline with `grouped()`. `:count` is the number of activities in the group.

Live prefers many actors on one object, then many actors on one target, before a person's rows across things. For comments whose object is the new comment and target is the document, use `actorsOnTarget()` (or `Group::byActorsOnTarget()`). It pins `:target`, while the objects stay in samples/children. Declare this headline on the verb: the target axis may mix object types.

@verbatim
<code-snippet name="Group headlines" lang="php">
use App\Models\Order;
use Storyfeed\Facades\Story;
use Storyfeed\Grouping\GroupBuilder;

Story::for(Order::class)->verb('place')->grouped(
    fn (GroupBuilder $group) => $group->repeat(':actor placed :count orders with :target'),
);

// The targets axis may mix types and goes on the verb alone:
Story::verb('place')->grouped(
    fn (GroupBuilder $group) => $group->targets(':actor ordered across :targets'),
);

Story::verb('comment')->grouped(
    fn (GroupBuilder $group) => $group->actorsOnTarget(':actors commented on :target'),
);
</code-snippet>
@endverbatim

A composed feed (`Storyfeed::compose()`) groups only when it asks: `groupBy(Group::byContext())` folds the entries that name one `context()` into one group node, in kept order (`inOrder()`) and for dateless entries too. The group pins `:context`; entries with no context read solo. Read its members past the first page with `members($node['id'])` on the same composed feed.

@verbatim
<code-snippet name="Group composed entries by context" lang="php">
use Storyfeed\Facades\Storyfeed;
use Storyfeed\Grouping\Group;
use Storyfeed\Sources\Entry;

Storyfeed::compose()
    ->addMany($release->changes, fn (Change $change, Entry $entry) => $entry
        ->action('ship', $change)
        ->context($release)
        ->publishedAt($release->published_at))
    ->groupBy(Group::byContext()->headline(':context shipped :count changes'))
    ->cursorPaginate();
</code-snippet>
@endverbatim

An entry with `Entry::objects()` instead of `object()` is a composite, as `Storyfeed::activity()->objects()` records one: one `composite` group node in every read mode, with one member per object. Members may be models, party names or entity arrays. `object()` and `objects()` together throw. The entry's own `headline()` is the group's and may name `:actor`, `:target`, `:context`, the plurals and `:count`, never `:object`.

@verbatim
<code-snippet name="Compose a composite entry" lang="php">
Storyfeed::compose()
    ->add(fn (Entry $entry) => $entry
        ->by($user)
        ->action('upload')
        ->objects($files)
        ->on($campaign)
        ->headline(':actor uploaded :count files to :target'))
    ->get();
</code-snippet>
@endverbatim

### Reading the feed

`Storyfeed::feed()` returns a builder. `get()` returns a collection of nodes (`FeedItem` readers); `cursorPaginate()` and `simplePaginate()` return Laravel paginators with the nodes in `data`, plus `payload_version`, `sync_token` and a `media` map: each distinct entity `{link, media}` once, keyed by the `media_ref` every entity carries. Entities keep their inline `link` and `media` unless `storyfeed.payload.inline_media` is `false`; the map is filled only then, and is empty (`[]`) by default so nothing is sent twice. Paginators also carry an `entities` map, each distinct entity once, whole, keyed by the `entity_ref` every entity carries; it is filled only when `storyfeed.payload.inline_entities` is `false`, which sends each paginated entity as a `{type, id, entity_ref}` stub (map entries keep `link` and `media`, so `media` is then empty). Turn it off only for a renderer that reads `entities[entity_ref]`; `$paginator->entities()` returns the map either way. A read or a named feed overrides both keys with `inlineEntities(false)` and `inlineMedia(false)` (or `true`). `get()` always keeps entities inline; `page()` reads the same items in the shape of a page (a `Storyfeed\FeedResult`: `data`, `payload_version`, `sync_token`, `media` and `entities`, no links), so a widget reading `->limit(8)->inlineEntities(false)->page()` sends each shared entity once. All serialize to JSON, so you can return them from a route; page a feed with `cursorPaginate()`. There is no `paginate()`. The read modes are `live()` (one-action bursts, and the default) and `log()` (one row per activity). `summary()` is retired and throws naming Live. Live closes after 15 quiet minutes or a 4-hour ceiling; configure `grouping.bursts` or a verb's `bursts(within: '15 minutes', ceiling: '4 hours')`. Filter with `involving($model)`, `actor()`, `object()`, `target()` or `context()`. A surface that never draws group samples calls `samples(0)` (or `samples(n)` to cap them), per read or in a named feed: each `sample` list is then `[]`, and counts, headlines and pinned roles stay. `children(0)` (or `children(n)`) does the same for a group's presented `children`: the list is `[]`, `children_truncated` is true, and counts, headlines and samples stay, since the members are still read. A page that already loaded the models a resolver's `$context->model()` would query (a record page showing that record's own feed) passes them with `remember($models)`: a model is used only when the relations and counts asked for are already loaded on it, so a bare model costs nothing extra, and the payload is the same either way.

@verbatim
<code-snippet name="Read the feed" lang="php">
use Storyfeed\Facades\Storyfeed;

Storyfeed::feed()->get();
Storyfeed::feed()->involving($order)->log()->limit(20)->get();
Storyfeed::feed()->live()->get();
$order->storyfeed()->get(); // the same as involving($order)
</code-snippet>
@endverbatim

A stored feed can carry moments: unstored items true for the reader now, such as a booking starting soon. Nobody did anything, so a moment has no verb and is never recorded. `->moments(fn (Carbon $from, Carbon $until, Carbon $now) => ...)`, or a `Storyfeed\Contracts\MomentSource`, rebuilds them from the app's own records on every read and returns `Entry` objects with a stable `id()`, anchored in that range plus any pinned now. Call it once per kind of moment. A moment outside its `startsAt()`–`endsAt()` window is hidden. `pinFrom()` / `pinUntil()` hold it at the top of the first page, above the limit, only while the reader must act on it. The rest stand among the stored rows at `publishedAt()` and never group with them. Sources run only for pages that overlap `horizon()` (today in `app.timezone` by default). Nodes carry `"kind": "moment"`, `pinned` and `pinned_until`. The source scopes itself, since role filters skip moments; `only()` and `objectType()` apply to a moment with a verb. `withoutMoments()` reads history alone. A message someone sent is an activity, never a moment.

@verbatim
<code-snippet name="Moments on a feed" lang="php">
use Storyfeed\Sources\Entry;

public function define(FeedBuilder $feed): void
{
    $feed->only(['arrive', 'leave'])->moments(fn () => $this->bookings());
}

protected function bookings(): iterable
{
    foreach (Booking::startingAround($this->location, now()) as $booking) {
        yield Entry::make(id: "booking:{$booking->id}")
            ->object($booking)
            ->at($booking->room)
            ->headline($booking->hasStarted() ? ':object started in :location' : ':object starts soon in :location')
            ->publishedAt($booking->starts_at)
            ->startsAt($booking->starts_at->subMinutes(15))
            ->endsAt($booking->ends_at)
            ->pinUntil($booking->starts_at->addMinutes(15));
    }
}
</code-snippet>
@endverbatim

### Rendering

Use `storyfeed/ui` (Tailwind v4 and the Typography plugin) with @verbatim`<x-storyfeed::feed :page="$page" />`@endverbatim, or iterate the page yourself. Each item is a `Storyfeed\Support\FeedItem` with `headline()`, `actor()`, `publishedAt()`, `children()` and `count()`.

### Bodies

An entity can carry bodies (`Storyfeed\Body\Prose`, `KeyValue`, `ItemList`, `Excerpt`, `MediaObject`, `FileAttachment`, `Image`, `Table`, `CallToAction`, `Code`, `Callout`, `Component`). An `Image` takes a `size()` of `thumbnail`, `inline`, `card`, `feature` or `full`. A `Code` carries source text and an optional `language()`; a `Callout` a short note with an open, app-defined `intent()` defaulting to `note`, with `info()`, `success()`, `warning()` and `danger()` shortcuts. Bodies added in `toFeed()` are stored and updated with the model. Bodies added in `feedMedia()` are built from current values each time the feed is read.

@verbatim
<code-snippet name="Bodies on an entity" lang="php">
use Storyfeed\Body\KeyValue;
use Storyfeed\Body\Prose;

return FeedEntity::make()
    ->label($this->name)
    ->body(Prose::make($this->description))
    ->body(KeyValue::make()->items('Station', $this->station));
</code-snippet>
@endverbatim

Use `KeyValue::make($rows)->disclosure('Request evidence')` for optional progressive evidence. The label is plain text; rows remain in the payload. Disclosure is not access control: authorize and apply retention before emitting the body. Omitting or clearing disclosure preserves the existing presentation.
