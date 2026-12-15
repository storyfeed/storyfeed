---
name: storyfeed-development
description: Build activity feeds with Storyfeed (storyfeed/storyfeed). Use when making models Feedable, publishing activities with Storyfeed::activity() or Storyfeed::record(), writing headlines, icons or group headlines in routes/feed.php with Story::for()->verb(), reading feeds with Storyfeed::feed() (live, log, involving, cursorPaginate), rendering with <x-storyfeed::feed> or FeedItem, attaching bodies (Prose, Image, Table, CallToAction), composing a feed by hand with Storyfeed::compose(), testing with Storyfeed::fake(), or debugging with storyfeed:doctor.
---

# Storyfeed Development

Storyfeed is pre-1.0. When unsure, read the docs at https://docs.storyfeed.dev, or use its MCP server at https://mcp.storyfeed.dev (`search_docs`, `read_page`, `get_example`), rather than guessing an API. Unknown methods throw: there is no `__call` magic.

## Workflow

Payload v1 is stable and evolves additively within payload major 1. The normative contract is https://docs.storyfeed.dev/reference/payload-contract. Ignore unknown keys, skip unknown node kinds, and pass cursors unchanged. Cursor pages carry both directions: `prev_cursor` is null on the first page and points towards newer nodes on later pages.

1. **Make every participating model Feedable**: implement `Storyfeed\Contracts\Feedable`, use `Storyfeed\Concerns\InteractsWithFeed`, and return `FeedEntity::make()->label(...)` from `toFeed()`. Without `toFeed()`, a default label comes from attributes such as `name`.
2. **Storyfeed is a side effect, never the source.** Your own domain events are the source of truth, and the feed is one subscriber to them. Dispatch an app event where the transition succeeds, and have it implement `Storyfeed\Contracts\PublishesToFeed`. Core's single listener publishes the activity that the event's `toFeedActivity()` returns, or nothing when it returns null:

   ```php
   use Storyfeed\Contracts\PublishesToFeed;
   use Storyfeed\Facades\Storyfeed;
   use Storyfeed\PendingActivity;

   class OrderPlaced implements PublishesToFeed
   {
       use \Illuminate\Foundation\Events\Dispatchable;

       public function __construct(public Order $order, public Customer $customer) {}

       public function toFeedActivity(): ?PendingActivity
       {
           return Storyfeed::activity()->by($this->customer)->action('place', $this->order)->to($this->order->shop);
       }
   }

   OrderPlaced::dispatch($order, $customer); // in the action; business listeners subscribe to OrderPlaced
   ```

   **Never put business logic in a listener on `Storyfeed\Events\ActivityPublished` or `ActivityDeleted`.** Access rules, billing, subscriptions, emails and notification routing all belong on your own events. Storyfeed's events fire only when a feed row is written: while recording is off (`withoutRecording()`, `stopRecording()` or the config switch), under `Storyfeed::fake()`, or on an idempotent duplicate, they don't fire, so the business logic would silently stop. Use them only for feed presentation, such as cache busting or a live-feed broadcast.

   Scaffold one with `php artisan make:feed-event OrderPlaced --verb=place`; `storyfeed:doctor` warns (`listeners.business`) about app listeners on Storyfeed's events.

   Publish inline with the builder only where there is no domain transition: imports, backfills, console commands and one-off records:

   ```php
   use Storyfeed\Facades\Storyfeed;

   Storyfeed::activity()
       ->by($customer)            // actor; defaults to the signed-in user
       ->action('place', $order)  // verb + object
       ->to($shop)                // target; also for() on() with() into() in() from()
       ->data(['total' => $order->total]) // frozen at publication
       ->publish();
   ```

   Other role setters: `using()` (instrument), `resulting()` (result), `context()`, `origin()`. Call `publishedAt($time)` when importing past events, `startsAt()` and `endsAt()` for a time range, and `meta([...])` for your own batch metadata.
   - A role can be an entity array with no model behind it: `->object(['type' => 'vote', 'label' => 'their vote', 'media' => ['icon' => $url]])`. A named non-model participant such as Stripe is a party: `Storyfeed::parties(['Stripe'])` declares the names. Parties are stored in `feed_entities` under the morph alias `storyfeed.entity` (from `storyfeed.morph_alias`), with a `kind` column (`party`; `record` is reserved for non-model objects and nothing writes it yet). Compare with `$party->getMorphClass()`, never a literal alias: an install that kept its tables from before 0.23 pins `storyfeed.party` and `feed_parties`.
   - `Storyfeed::anonymous()` records an unknown actor. `Storyfeed::actor($user, fn () => ...)` and `Storyfeed::context($model, fn () => ...)` scope a callback. `Storyfeed::resolveActorUsing(fn () => ...)` changes the default actor. The `storyfeed.context:param` route middleware scopes a request to a bound model; without a `:param` it asks `Storyfeed::resolveContextUsing(fn (Request $request) => $request->user()?->currentWorkspace)` (null runs the request with no context).
   - Verbs: the `Storyfeed\Act` enum (`Act::Send->actor($user)->object($doc)->publish()`) covers common ones, and `Storyfeed::verbs([...])` declares your own. `ActivityType` is Activity Streams vocabulary only and is not a verb. `Storyfeed::publish($story)` and `Storyfeed::publishNow($story)` send a one-verb Story class; `Storyfeed::route($name, $object)` records a named story. Generate Story classes with `php artisan make:story` (`DocumentWasUploaded`, `--model=Document` for a resource class, `--invokable`, `--from-doctor` for every recorded pair without a headline). A fully qualified name writes into a module: `php artisan make:story 'App\Modules\Billing\Stories\PlanWasChanged'`.
   - Pause recording with `Storyfeed::stopRecording()` and `Storyfeed::startRecording()`, or wrap a callback in `Storyfeed::withoutRecording(fn () => ...)` or `Storyfeed::recording(fn () => ...)`. `Storyfeed::isRecording()` reads the state.
   - For a model that cannot use the trait, `Storyfeed::feedable(Model::class)` registers it; `Storyfeed::deleteFromFeed($model)` and `Storyfeed::forceDeleteFromFeed($model)` remove it, and `Storyfeed::tombstone($type, $ids)` leaves a tombstone, and `force: true` does so for a key whose row survives (an anonymised user), dropping an inline entity's stored label too. `Storyfeed::guessFeedLabelsUsing()` sets the default label and `Storyfeed::requireFeedableMorphMap()` requires a morph map.
3. **Describe it in `routes/feed.php`**:

   ```php
   use App\Models\Order;
   use Storyfeed\Facades\Story;

   Story::for(Order::class)->group(function () {
       Story::verb('place')->headline(':actor placed :object[ with :target]')->icon('shopping-bag');
       Story::verb('complete')->headline(':actor completed :object')->icon('receipt')->intent('success');
   });
   ```

   - `->rail('actor')` or `->rail('activity')` sets which fact the verb's rows lead with on the rail, emitted as the node's `rail` (null: the feed's own rail). Lead with the face for a person's or the system's own voice, such as comments; with the glyph for what happened to the record. Anything else throws. `Entry::rail()` overrides it for a composed entry; resolve with `Storyfeed::rail($type, $verb)`.
   - A headline can be a closure that receives `Storyfeed\ActivityContext` and returns a template.
   - Never concatenate user-entered text into a headline: `[...]` and `:word` in it would be read as segments and tokens. Name a token and bind the value when recording: headline `':actor sent :object to :recipient'` with `->bind('recipient', $name)` (or `record(..., bind: ['recipient' => $name])`). The value prints exactly as entered; the payload keeps `:recipient` in `headline_template` and carries the text in `bindings`, and `FeedItem::bindings()` reads it. A binding named after a role, `count`, `others` or `verb` throws. Existing installs publish and run the `add_bindings_to_feed_activities_table` migration first.
   - When a value must not be stored (or older activities never stored it), bind it at render time instead: a headline closure returns `FeedHeadline::make(':actor sent :object to :recipient')->bind('recipient', $name)`. Nothing is stored; the value merges with the activity's stored bindings (the render-time value wins on a name conflict) and reaches the payload `bindings`, `headline`, the `Headline` reader and the AS2 `summary` exactly as stored ones do. The same name rules apply. A group carries only the values every member shares.
   - `Story::resource(Model::class)` defines create, update, delete and restore in one call.
   - `Story::verb('follow')->idempotent()` (or `->idempotent()` on one `Storyfeed::activity()` call) treats a `UniqueConstraintViolationException` from the app's own unique index as done: `publish()` returns the unsaved activity and a `queue()`d job finishes instead of failing. Use it instead of an `exists()` pre-check, which races. A queued publish carries the signed-in user and any `Storyfeed::actor()` / `Storyfeed::context()` scope, even with `afterCommit()` after the scope has closed.
   - `Story::verb('sync')->keepLatest()` keeps only the newest live row per object; pass `per: ['actor', 'object']` to keep one per actor and object, or `within: '1 hour'` to limit it to a window; older rows are soft-deleted and leave every feed. Never declare it on a timeline that needs every row. `keepFor()` and `keepForever()` set retention for `storyfeed:prune`.
4. **Read the feed**: `Storyfeed::feed()->get()`, or `->cursorPaginate(15)->withQueryString()` for pages. A paginated page also carries a top-level `media` map keyed by each entity's `media_ref`, filled only when `storyfeed.payload.inline_media` is `false` (empty otherwise, since entities then carry their media inline); each distinct entity's `feedMedia()` runs once per page, so signing work in a resolver is not repeated.
5. **Check the result**: `php artisan storyfeed:doctor` reports verbs that have no headline and other definition drift, including `keep_latest.never_supersedes` (a keep-latest verb with many live rows and none superseded: key it `per: 'target'` or `per: 'context'`), `keep_latest.split` (a keep-latest verb also published without it) and `keep_latest.undeclared` (superseded rows on a verb that never declared it). `storyfeed:verbs --used` compares the definitions against the verbs actually recorded. App checks register with `Storyfeed::checks([...])`; `Storyfeed::doctor()` runs them in code.
6. **Test it**: `Storyfeed::fake()`, run the code, then `assertPublished($verb, $object)`, `assertNotPublished()`, `assertPublishedCount()`, `assertNothingPublished()`, and `assertQueued()`, `assertNotQueued()`, `assertQueuedCount()`, `assertNothingQueued()` for queued publishing; `Storyfeed::published()` and `Storyfeed::queued()` return the activities.

## Composing a feed entry

Do these steps for every new verb. The full guide, with before-and-after code, is https://docs.storyfeed.dev/cookbook/composing-feed-entries.

1. **Write the sentences first.** For each way the event happens (a person does it, the app does it on its own, nobody known does it), write the headline and the body's facts as the reader will see them: `Nadia K. marked Invoice INV-0042 as paid` / `Invoice INV-0042 · $4,200.00 · Card · Paid in full`.
2. **Name the verb**: one word, the app's real action in base form, never with the object in it (`log`, not `log_mail`). Every new record is `create`, comments and notes included. One action is one verb even when its wording varies: a payment is `pay`, and a headline closure reads the payment to choose `marked :object as paid` or `recorded a :amount payment on :object`. A status change is `update` with the new stage as `result`.
3. **Pick the actor:**

   | What happened | Actor |
   |---|---|
   | a person did it | that person, even through a device or integration someone else paired or connected |
   | at a staffed shared device (a front desk) | the person on duty; `generator($desk)` and `at($desk->location)` |
   | at a self-service device (a kiosk) | the person who used it; `generator($kiosk)` |
   | the app on its own: a roll-up, sync, reminder, pay link or saved-card payment | the app's party: `Storyfeed::parties(['Trowel'])` and `Party::make('Trowel', data: ['$media' => ['icon' => $url]])` |
   | a visitor who gave a name | their record when the app keeps one, else a party named by what they typed |
   | nobody known | `anonymously()`, with `anonymousHeadline()` |

   Pass `by()` explicitly in webhooks, jobs, commands and device requests. A mechanism (`Scheduler`, `Website`, `Door`) is never an actor.
4. **Pick the other roles by the sentence's preposition:** to/for/on is the target, from is the origin (`origin()`; `from()` sets the target), at a place is the location (`at()`), via a device the generator, a new status or produced record the result (`resulting()`), the containing record the context.
5. **Check every label.** A label is the record's name: type word and printed number (`Invoice INV-0042`, `Request #4532`), number and name (`#441 Maple Street Bakery washroom`), or name. A record with neither is its kind plus its parent's label (`Payment on Invoice INV-0042`) or, when its only identity is its time, its date and time. A kind of thing is `a parcel`. Never another participant, a status, or a database id. A label that starts with a type word returns `initials` from `feedMedia()`.
6. **Write the headline:** one clause, no amount, date, time, address or reason (a part payment's amount is the one binding exception). A creation row names a record labelled by type word and number (`issued Invoice INV-0042`) and says what kind for a named one (`created a new job`, with the body introducing it). A document names only itself. Name a customer only when they acted, or when the action was for them and no record in the headline belongs to them; otherwise record them as `context()`.
7. **Show every fact.** Every key in `data()` and every binding appears in the headline or a body, or is removed. A fact on a record the activity involves is that record's `toFeed()` body, with the verb featuring its role (`featuringResult()`); a name with no record is a binding; a date, time or amount frozen at the event gets a record of the change (a `Transition`, a `Reschedule`) in the result role. A body has two to four facts, leads with the record's type word and number, and repeats nothing the headline or timestamp says.
8. **Set `icon()`, `intent()` and `rail()` on every verb.** Intents: `success` for wins, `info` for progress, `warning` for attention, `danger` for failures, `neutral` for conversation. `rail('actor')` for comments, notes, posts, photos, payments and app-only verbs; `rail('activity')` for everything else.
9. **Declare grouping.** Every object type has a `noun('slot|slots')`. One action on many records is one activity with `objects($records)`; with no composite headline, it reads the type's own headline with the noun in place of `:object` (`:actor set :object` becomes `Kate M. set opening hours`). Composite headlines are keyed by verb alone, so declare `composite()` only for a verb no other type uses. Separate repeated actions get a group headline per axis. A group headline names every role all members share.
10. **Classify the audience.** Every restricted feed names the verb in `only()` or `except()` and lists its object types with `objectType()`. A person's own feed is `involvingDirectly($person)` plus `only([...])`. A record whose audience is a flag on it (a note marked internal) is one model and one fact; each audience feed leaves the private ones out with `hide()` and the model's own scope: `->hide(Note::class, fn ($note) => $note->internal())`. It reads the flag live, covers every role, and hides a deleted note's rows. Never copy the flag into `data()`, and never filter it by hand in `query()`. Pin it with `FeedAudience::assertHides('customer', Note::class)`.
11. **Verify.** Read each case back (`Storyfeed::feed()->log()->get()->first()`, or `MemberFeed::make($member)->get()`), compare `headline()->toString()` and the featured bodies with step 1 word for word, and run `php artisan storyfeed:doctor`.

## Grouping

| Axis | Collapses | Singular tokens allowed |
|---|---|---|
| `repeat` | one actor repeating a verb | `:actor` `:target` |
| `actors` | many actors, same verb and target | `:target` |
| `targets` | one actor across targets | `:actor` |
| `object` | many actions on one object | `:actor` `:object` |
| `actorsOnTarget` | many actors, each on their own object, same target | `:target` |
| `context` | many entries naming one context, in a composed feed's `groupBy()` | `:context` |

```php
use Storyfeed\Grouping\GroupBuilder;

Story::for(Order::class)->verb('place')->grouped(
    fn (GroupBuilder $group) => $group->repeat(':actor placed :count orders with :target'),
);

Story::verb('place')->grouped(
    fn (GroupBuilder $group) => $group->actors(':actors ordered from :target'),
);
```

- `repeat` and `object` groups hold one type, so their headlines may sit under `Story::for()`. `actors` and `targets` headlines go on the verb alone and must not name a type.
- Plural tokens (`:actors`, `:targets`, …) are allowed in any group headline. A singular token is allowed only when every member shares that role.
- Declare an `actorsOnTarget` headline on the verb alone: comments whose object is the new comment and target is the document share one row that pins `:target`.
- Extension points for advanced grouping: `Storyfeed::axes([...])` adds an axis, `Storyfeed::bundleables([...])` marks types that bundle, and `Storyfeed::healers([...])` registers repair jobs for `storyfeed:heal`.
- Grouping happens when an activity is published. `storyfeed:curate` runs hourly to choose `live()` groups.

## Read modes and filters

- `live()` (the default) returns one-action burst rows. `log()` returns one row per activity. `summary()` is retired and throws naming Live. A burst closes after 15 quiet minutes or 4 hours; configure `grouping.bursts` or `Story::verb('upload')->bursts(within: '15 minutes', ceiling: '4 hours')`. Migrate existing history with `storyfeed:curate --rebuild-bursts` while publishers are paused.
- Filters: `involving($model)` matches any role; `actor()`, `object()`, `target()` and `context()` each match one role. `$model->storyfeed()` is `involving($model)`.
- `query(fn (ActivityBuilder $query) => ...)` adds custom constraints.
- `samples(0)` drops group sample members a surface never draws (`samples(n)` caps them): every `sample` list stays, as `[]`, and `count`, `distinct`, the headline and pinned roles are unchanged. Use it in a named feed's definition (a dashboard card) or per read.
- `children(0)` drops a group's presented `children` (`children(n)` caps them): `children` stays a list, `children_truncated` is true when members were dropped, and `count`, `distinct`, the headline, pinned roles and samples are unchanged. The dropped members are never presented.
- `remember($models)` hands a read models the page already loaded (a model, an array or a collection), so a resolver's `$context->model()` uses one instead of querying: on a record page, `$record->storyfeed()->remember($record)` with the relations the resolver asks for already loaded. A remembered model is used only when every relation in `with:` is loaded, every `withCount:` count is present, it has no unsaved changes and it is not soft-deleted (unless `withTrashed:`). Otherwise the query runs as usual, so a bare model costs nothing extra. Nothing is loaded onto it, the payload is unchanged, and it applies to that read only.
- Heavy pages: with `storyfeed.payload.inline_entities => false`, `cursorPaginate()` and `simplePaginate()` send each entity as a `{type, id, entity_ref}` stub and carry it once, whole, in the top-level `entities` map (`$paginator->entities()`). Only for a renderer that resolves `entities[entity_ref]`; `get()` stays inline. The map's entries keep `link` and `media`, so the `media` map is empty in that mode.
- Per read: `inlineEntities(false)` and `inlineMedia(false)` (or `true`) override `storyfeed.payload` for one read or a named feed. `get()` stays inline whatever they say, since a list has nowhere to carry the maps; a widget that wants them reads `->limit(8)->inlineEntities(false)->page()`, a `Storyfeed\FeedResult` with `data`, `payload_version`, `sync_token`, `media` and `entities` (no links or cursors), iterable as `FeedItem` readers and returnable from a route.
- Named feeds are audience presets: declare them once with `Storyfeed::feeds([...])`, read one with `Storyfeed::feed('name')`.
- A feed need not come from storage. `Storyfeed::feed()->source('roadmap')` reads a named source from `storyfeed.sources` (an `array` source holds static items; a `classes` source holds one `Storyfeed\Contracts\StaticItem` class per item, listed under `items` or discovered from a `path` and `namespace`, each returning an `Entry` or array from `entry()`; `Storyfeed::source('roadmap')` returns the source itself), and `Storyfeed::extend('github', fn ($app, array $config) => new GitHubSource($config))` registers a driver.
- `Storyfeed::compose()` builds a feed by hand from data you already have and reads it into the same payload: `->add(fn (Entry $entry) => $entry->by($team)->action('ship', $release)->publishedAt($date))`, `->addMany($items, fn ($item, Entry $entry) => ...)`, and `->inOrder()` to keep your order (Live never groups it). An entry takes its own `->headline(':actor shipped :object', [...])`. Model roles must be Feedable; use an entity array otherwise.
- A composed feed groups only when it asks: `->groupBy(Group::byContext()->headline(':context shipped :count changes'))` folds the entries that name one `->context($release)` into one group node, in kept order and for dateless entries too. Entries with no context, or alone in theirs, read solo. `members($node['id'])` on the same composed feed reads a group's members past its `children`. Only `byContext()` is accepted; Live infers the other axes.
- `Entry::objects($files)` instead of `object()` composes a composite, as `Storyfeed::activity()->objects()` records one: one `composite` group node in every read mode (log, live, kept order), members newest first or in kept order, never curated into Live groups and never folded into a context group. Members may be models, party names or entity arrays; `object()` with `objects()` throws. Its `headline()` is the group's and may not name `:object`. `members($node['id'])` on the same composed feed pages its members.
- Moments are unstored items true for the reader now: a booking starting soon, a guest due, a shift ending. Nobody acted, so use a moment, never a made-up verb, and never record one. `->moments(fn (Carbon $from, Carbon $until, Carbon $now) => ...)` on a feed (or a `Storyfeed\Contracts\MomentSource`) returns `Entry` objects anchored in that range plus any pinned now, rebuilt from the app's records on every read, each with a stable `id("booking:{$booking->id}")`. Call it once per kind. `startsAt()` / `endsAt()` bound when it shows; `Entry::pinFrom()` / `pinUntil()` hold it at the top of the first page, above the limit. Unpinned moments stand at `publishedAt()` among the stored rows and never group with them. Only pages overlapping `horizon($from, $until)` (today in `app.timezone` by default) call the sources. Nodes read `kind: moment`, `pinned`, `pinned_until` (`FeedItem::isMoment()`, `isPinned()`, `pinnedUntil()`). The source scopes itself: role filters skip moments, and `only()` / `objectType()` apply only to a moment with a verb. `withoutMoments()` reads history alone. A message someone sent (Slack, a comment) is an activity, not a moment.
- An app that composes and renders without core's tables calls `Storyfeed::withoutStorage()` in a service provider's `boot()`.

## Rendering

- `composer require storyfeed/ui`, then `<x-storyfeed::feed :page="$page" />` (Tailwind v4 + `@tailwindcss/typography`).
- Customise the views with `vendor:publish --tag=storyfeed-views`.
- Custom views iterate the page: each item is a `Storyfeed\Support\FeedItem` with `headline()`, `actor()`, `publishedAt()`, `glyph()`, `intent()`, `object()->bodies()`, `children()` and `count()`.

## Bodies

Core bodies: `Prose`, `KeyValue`, `ItemList`, `Excerpt`, `MediaObject`, `FileAttachment`, `Image`, `Table`, `CallToAction`, `Code`, `Callout`, and `Component` for a renderer-owned component. Links inside bodies use `FeedLink::to($url)` or `FeedLink::toEntity()`.

```php
use Storyfeed\Body\KeyValue;
use Storyfeed\Body\Prose;

FeedEntity::make()
    ->label($this->name)
    ->body(Prose::make($this->description))
    ->body(KeyValue::make()->items('Station', $this->station));
```

- `Image::make($url)->alt('...')->size('card')`: the size is one of `thumbnail`, `inline`, `card`, `feature` or `full` (the default), and an unknown name throws. The renderer owns the lengths. `Image::make()` with no argument shows the entity's `preview` picture.
- `Excerpt` is complete by default; call `truncated()` only when the text was cut.
- `Table::make($headers, $rows)->title('...')`; `CallToAction::make(subject: '...', content: '...')->action('See it', FeedLink::to($url))`.
- `Code::make($source)->language('diff')->title('...')`: the language is a name a highlighter takes (`php`, `diff`), or null when unknown; the fallback line is the title, else the first line of the source.
- `Callout::make('...')->intent('warning')->title('...')`: the intent is an open, app-owned word with a glyph intent's rules, defaulting to `note`, with `info()`, `success()`, `warning()` and `danger()` shortcuts; the fallback line is the title, else the content.
- Any body takes `fallback('...')` (plain text for renderers that cannot draw it) and `maxHeight('16rem')` or `fullHeight()`.
- `data()` on the activity is frozen at publication.
- `body()` in `toFeed()` is stored and updated whenever the model saves.
- `body()` on the `FeedMedia` returned by the static `feedMedia(FeedContext $context)` is built from current values when the feed is read, and never stored.

## Pitfalls

- Do not record a null actor for system work. Use a party for a named non-model participant; a null actor means "unknown".
- Compare morph types with `getMorphClass()`, never `get_class()`.
- Do not add morph aliases to an existing app just for Storyfeed. Storyfeed registers only its own alias, and `Storyfeed::requireFeedableMorphMap()` is opt-in. Laravel's morph map is app-wide: aliasing `User` changes its stored type in every polymorphic table, so rows saved under the class name (such as Spatie's `model_has_roles`) stop matching. Migrate those type columns first if you do add one.
- Keep verbs as stable strings. Renaming a verb leaves old rows under the old name.

### Optional evidence disclosure

`KeyValue::make($rows)->disclosure('Request evidence')` carries a plain-text label for collapsed details in compatible renderers. All rows remain available; this is not audience authorization or retention. `disclosure(null)` removes the preference. Older renderers may show all rows.
