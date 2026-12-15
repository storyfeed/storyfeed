# Changelog

## Unreleased

### Added

- Feed moments: `FeedBuilder::moments()` merges unstored items that are true for the reader now, such as a booking starting soon, into a stored feed's pages on the server. Each source is called with the page's time range and now, only for pages that overlap `horizon()` (today in `app.timezone` by default). A moment outside its `startsAt()`–`endsAt()` window is hidden. `Entry::pinFrom()` and `pinUntil()` hold one at the top of the first page, above the limit; the rest interleave with stored rows by anchor time and never group with them. Moment nodes carry `"kind": "moment"`, `pinned` and `pinned_until`, additive within payload v1, and `FeedItem::isMoment()`, `isPinned()` and `pinnedUntil()` read them. `withoutMoments()` reads history alone. The feed paginators no longer cut a page to its size, since a page also carries its moments. (#316)

## v0.32.0 - 2026-12-15

- Named feeds can leave out records one audience may not read with `hide()`: `->hide(Note::class, fn ($note) => $note->internal())` applies the model's own scope live, in every role, and hides the rows of a deleted record of that type. `FeedAudience::assertHides()` pins it, and the Boost guideline and skill teach it in place of a hand-written `query()` filter. (#312)

- The Boost guideline and skill now teach one-word verbs (`create` for every new record, one `pay` verb), `objectType()` on restricted feeds, and per-record visibility with a `query()` filter instead of a second verb per audience. (#312)

- The Boost guideline and skill now walk agents through composing a feed entry (sentences first, labels, actors, every fact shown, composites, audience allowlists) and point to the new Composing Feed Entries cookbook page, which the README links too. (#310)

## v0.31.2 - 2026-12-14

### Fixed

- Curation counts a cluster only up to an eligibility rule's minimum (`eligibleWhenDistinct`, `eligibleWhenMembers`), so publishing into a large cluster no longer rescans all of it: recording n activities into one cluster was O(n²). Eligibility is decided the same. (#306)

## v0.31.1 - 2026-12-09

### Fixed

- The `activity.query` adoption surface no longer reports an app as hand-rolled for Vue files that merely contain "Activity" or "History" in their names; its file-name signals are now `*Timeline*`, `*ActivityFeed*` and `*ActivityLog*`. (#305)

## v0.31.0 - 2026-12-07

### Added

- `Verb::rail('actor'|'activity')`, `Story::rail()` and `Entry::rail()`: a verb or composed entry says whether its rows lead with the actor's face or the activity's glyph on the feed's rail. Activity and group nodes carry it as an additive `rail` key after `glyph_intent`, null when unset; `Storyfeed::rail()`, `railKey()`, `registeredRails()` and `FeedItem::rail()` read it. (#300)
- Payload v1 fixtures in `tests/Fixtures/payload-v1`: JSON feed pages core is tested against, for renderers and future ports to reuse. (#295)

### Documentation

- The versioning and support policy and the MIT pledge are published on the docs site and linked from the README. (#61, #62)
- The Boost guideline and skill now warn against adding morph aliases to an existing app for Storyfeed: Laravel's morph map is app-wide, so aliasing `User` breaks polymorphic rows stored under the class name, such as Spatie roles. Storyfeed registers only its own alias. (#293)
- The Boost skill now covers `make:story`, including writing into a module with a fully qualified name (`php artisan make:story 'App\Modules\Billing\Stories\PlanWasChanged'`). A test pins that behaviour. (#285)

## v0.30.7 - 2026-11-22

### Changed

- A resource Story class's method for a lifecycle verb (`create`, `update`, `delete`, `restore`) now changes only what it declares and keeps the rest of the default, instead of replacing it whole. An `update()` that sets a headline keeps the default anonymous headline and icon, and an override of `delete` or `restore` keeps its deleted-record fallback. `Story::resource()` still sets up wording for all four verbs, as `Route::resource()` does. (#284)

  **Upgrading:** you can delete any defaults you copied into such a method to keep them. If a method left out a default part on purpose (for example, no anonymous headline), it now gets the default back. Set the part explicitly in that method, or define the verb with `Story::for(...)->verb(...)` and leave it out of the resource with `->except()`.

## v0.30.6 - 2026-11-22

### Added

- Doctor warns (`idempotent.no_index`) when a verb declares `idempotent()` but the activities table has no unique index of the app's own, so the declaration does nothing. (#282)
- `storyfeed:list` shows each definition's noun and whether it is idempotent, in the table and in `--json`. (#283)

## v0.30.5 - 2026-11-22

### Added

- `php artisan make:feed-event` writes a domain event implementing `PublishesToFeed`, and `storyfeed:install` suggests it. A new doctor check, `listeners`, warns about app listeners on `ActivityPublished`, `ActivityDeleted` or `BatchClosed` (`listeners.business`) and notes many inline publishes with no `PublishesToFeed` events (`listeners.inline`). (#279)

### Changed

- The Boost guideline and skill now lead with publishing from your own domain events through `PublishesToFeed`: Storyfeed is a side effect, never the source. They warn against putting business logic in listeners on `ActivityPublished` or `ActivityDeleted`, which don't fire while recording is off, under `Storyfeed::fake()`, or for an idempotent duplicate. Inline publishing is kept for imports, backfills, commands and one-offs. (#279)

## v0.30.4 - 2026-11-20

### Fixed

- Live reads over a whole feed took 2.6–3.2s on PostgreSQL 18 at 3M activities, against a 300ms budget, because v0.23's migration consolidation dropped `feed_groupings (winner, bucket, hash)`. Without it the planner scans all of `(activity_id, bucket)` for the composite-winner arm. The index is back in the create migration, and the new `add_winner_index_to_feed_groupings_table` migration restores it on existing installs (publish and run it). Payloads are unchanged. (#275)

## v0.30.3 - 2026-11-20

### Changed

- A group headline's noun rung now pluralises a role the axis doesn't pin when every member of the group holds that role with the same type and the app registered a noun for that type, so an object-keyed group can read "Sally uploaded files to :object" or "people uploaded :object" instead of falling to the verb label. Mixed kinds (a user beside a Party) still fall to the label, and a slice that doesn't carry all its members still declines. The payload shape is unchanged. (#236)

## v0.30.2 - 2026-11-19

### Changed

- A feed read costs less per page. Presentation reads each activity attribute once per page, and snapshot loading reads each key once, instead of going back through Eloquent's attribute and cast handling for every repeated read. Reads still see changes made to a model during the page. On a fixture of 26 nodes (a 50-photo group and 25 singles), the median read went from 25.3 ms to 21.2 ms. The payload is byte-identical for inline and stub snapshots across `page()`, `cursorPaginate()` and `get()`. (#268)

## v0.30.1 - 2026-11-19

### Changed

- Headline closures cost less per group member. A page builds each role's context once per entity and shares it between the members that name that entity, rather than decoding the same snapshot again for every member. The publication time reaches the closure without a round trip through a string. On a page of two 50-member photo groups, a closure headline went from 0.18 ms to 0.095 ms per member, and closure grammar now costs about 1.3× string grammar per member, down from 1.7×. The payload is unchanged. `tests/Performance/MemberPresentationCostTest.php` (opt in with `STORYFEED_MEMBER_BENCH=1`) counts and times member presentation. (#258)

## v0.30.0 - 2026-11-18

### Added

- `idempotent()` on a pending activity or a FeedVerb enum case, `record(idempotent: true)`, or a declaration on a verb in routes/feed.php treats a `UniqueConstraintViolationException` from the app's own unique index as done. `publish()` returns the unsaved activity and a queued publish, including a queued Story class, finishes instead of failing into `failed_jobs`. The insert's transaction rolls back to its savepoint, so the caller's transaction stays usable. Without it nothing changes, and the payload is unchanged. A new test also proves that the signed-in user and a `Storyfeed::actor()` or `Storyfeed::context()` scope reach the worker when an `afterCommit()` publish is dispatched after the scope has closed. (#261)

## v0.29.1 - 2026-11-15

### Fixed

- A grouped read no longer runs its bucket aggregate and solo window twice when two window depths find the same floor, which happens when the activities between them share one `published_at` (a bulk import or a seeded history). The deeper depth read the same inclusive window with the same bindings, came up short again and widened, so the second read was wasted. It now widens without reading. Payloads are unchanged, and nothing is cached between reads. (#254)

## v0.29.0 - 2026-11-15

### Added

- `inlineEntities(bool)` and `inlineMedia(bool)` on a feed builder override `storyfeed.payload.inline_entities` and `inline_media` for one read, or in a named feed's definition, so an app can stub entities on its web feed and keep them whole for an API reader of the same feed. They apply to `cursorPaginate()`, `simplePaginate()`, `members()` and `page()`, and default to the config. A paginator now settles its `entities` and `media` maps when the page is read, as it already did its stubs, so a config change before serialization no longer splits the two. (#253)
- `page()` on a feed builder reads the items `get()` reads in the shape of a page: a `Storyfeed\FeedResult` serializing as `data`, `payload_version`, `sync_token`, `media` and `entities`, with no links or cursors. With inline entities off (per read or in config), a widget's groups send each entity once in the `entities` map, however many children show it. `get()` is unchanged: its entities stay inline whatever the config or the read says. (#255)
- `remember($models)` on a feed builder hands a read models the app already loaded (a model, an array or a collection), so a resolver's `$context->model()` uses one instead of querying it again. A record page showing that record's own feed can pass the record with its relations loaded, and hydration runs no queries for it. A remembered model is matched by morph class and key and used only when it already carries what the resolver asks for: every `with:` relation loaded (nested paths included), every `withCount:` count present, no unsaved changes, and not soft-deleted unless `withTrashed:` asked. Otherwise the query runs as before, so remembering a bare model costs nothing extra. Hydration never loads anything onto a remembered model, the payload is the same with or without it, and remembered models belong to that read only. (#243)

## v0.28.0 - 2026-11-14

### Added

- `children($limit)` on a feed builder caps every group's presented `children` at `$limit` members, for a surface that never draws them; `children(0)` sends none. Call it in a named feed's definition or per read. It is a presentation cap: members are still loaded up to `grouping.children_limit`, so `count`, `distinct`, the headline, pinned roles and samples are unchanged, and the members it drops are never presented. `children` stays a list (`[]` at 0), and `children_truncated` is true when the cap dropped any. (#251)

## v0.27.0 - 2026-11-14

### Added

- `samples($limit)` on a feed builder caps every group's sample lists (`sample.actors`, `sample.objects`, …, `sample.featured`) at `$limit` entities, for a surface that never draws them; `samples(0)` sends none. Call it in a named feed's definition or per read. Each list stays, as `[]` when capped to nothing, so the group-node shape is unchanged; `count`, `distinct`, the headline and pinned roles are read before the cap. (#247)
- Paginators (`cursorPaginate()`, `simplePaginate()`) gain an additive top-level `entities` map, `{entity_ref: entity}`, holding each distinct entity on the page once, whole, and every entity on a page gains an additive `entity_ref` naming its entry (null off a page). The ref is a content hash over everything the entity serializes. By default the map is empty (`[]`) and entities stay inline, so pages are unchanged apart from the ref. Once a renderer reads the map, set `storyfeed.payload.inline_entities` to `false` (env `STORYFEED_INLINE_ENTITIES`): paginated entities then travel as `{type, id, entity_ref}` stubs, so a page grows with its distinct entities rather than items × roles. Map entries keep their `link` and `media`, so in this mode the `media` map is empty and `inline_media` does not apply. `get()` always keeps entities inline; `$paginator->entities()` returns the full map in both modes. (#246)

## v0.26.1 - 2026-11-14

### Fixed

- Paginated pages fill the top-level `media` map only when `storyfeed.payload.inline_media` is `false`. With the default (`true`), the map is empty (`[]`) and entities keep their inline `link` and `media`, so pages no longer carry every picture twice. v0.26.0 pages were larger than v0.25's by default. `media_ref` stays on every entity, each entity's media is still built once per page, and `$paginator->media()` still returns the full map. (#242)

## v0.26.0 - 2026-11-13

### Added

- A page builds each distinct entity's link and media once, however many places show it (a group's pinned role, its samples, featured strip and child rows), so a resolver that signs picture URLs signs each one once per page. Paginators (`cursorPaginate()`, `simplePaginate()`) gain an additive top-level `media` map, `{media_ref: {link, media}}`, and every entity on a page gains an additive `media_ref` naming its entry (null off a page). Entities keep their inline `link` and `media`, so existing renderers are unaffected. Once a renderer reads the map, set `storyfeed.payload.inline_media` to `false` to drop the inline copies from paginated pages. `get()` always keeps them. (#242)

## v0.25.1 - 2026-11-13

### Fixed

- A headline closure's data casts now come from the object type (or a tombstoned object's former type) when the activity has a generator; they were looked up by the generator's type and skipped. (#240)

## v0.25.0 - 2026-11-13

### Added

- Render-time headline bindings: a headline closure may return `FeedHeadline::make(':actor sent :object to :recipient')->bind('recipient', $name)`, supplying a literal value when the feed is read and storing nothing. Render-time values merge with an activity's stored bindings, and a render-time value wins on a name conflict. They reach the payload `bindings` (unchanged and additive), the resolved `headline`, the PHP `Headline` reader and the Activity Streams `summary` exactly as stored values do, so renderers draw them with no change. A group carries only the values every member shares. The #237 name rules apply. `FeedHeadline::make()` is a literal template, and a registered `FeedHeadline` may carry bindings too. (#238)

## v0.24.0 - 2026-11-12

### Added

- Literal headline values: `->bind('recipient', $name)` on a pending activity (and `bind:` on `record()`, and verb enums) fills `:recipient` with user-entered text exactly as entered. `[x]`, `:object`, `\`, `%` and markup in the value are never read as segments, tokens or HTML, in the payload, the PHP `Headline` reader or the Activity Streams `summary`. Bindings are stored in a new nullable `bindings` column; existing installs publish and run the additive `add_bindings_to_feed_activities_table` migration before binding. Payload v1 gains an additive `bindings` field on activity and group nodes: `{name: text}` or null, which renderers draw as plain text in place of the token. A group carries the bindings every member shares. A binding named after a role, `count`, `others` or `verb` throws. `FeedItem::bindings()` reads them. (#237)

- Declare the backend activity-feed adoption surfaces, with explicit applicability signals, entry-point coverage and fixture outcomes checked by `tey/standards`.

### Changed

- Detect backend-only activity logs in the adoption inventory and run all five fixture apps through an isolated standards CLI in CI. (#234)

- Declare Payload v1 stable: its node contract changes additively within payload major 1, independently of the package version. Pin featured tombstone totals, unknown deletion times and group presentation facts with producer tests. (#59)

## v0.23.0 - 2026-10-29

### Added

- `Storyfeed::tombstone($type, $ids, force: true)` tombstones a participant whose row survives, such as a user the app anonymised instead of deleting. The tombstone is permanent and the model's snapshot is deleted. For an inline entity it also drops the label, `url`, `data`, `body` and `media` stored in the activities' `entities`, so the name leaves storage. Without `force`, a key whose row exists is still skipped. (#224)
- A feed page fills `prev_cursor` and `prev_page_url` the way Laravel's `CursorPaginator` does: `null` on the first page, a cursor from the second page on, so a reader can page backward towards newer activities from a deep link or a jump-to-date. A backward page is the same merged stream read the other way and aggregated over all of each group's members, so it holds exactly the nodes the forward pass produced for those rows, a group spanning a page boundary included. It applies to `cursorPaginate()` and `members()`, in `log` and `live`, and to in-memory sources. A backward read is not windowed, so it costs a full group aggregate. `FeedPaginator::onFirstPage()` and `hasPages()` now follow Laravel's. (#96)
- A `classes` source driver reads static feed items as classes, one per item: each implements `Storyfeed\Contracts\StaticItem` and returns an `Entry` or array from `entry()`. Classes are listed under `items` or discovered from a `path`, with a `namespace` (default: the app namespace plus the path under `app_path()`), as Pennant discovers feature classes. They resolve from the container when the source is read. (#72)

### Changed

- The published migrations are consolidated into one `create_*` migration per table, with the schema the index audit on #58 settled: ten indexes fewer, measured at a million activities on MySQL 8.4 and PostgreSQL 18 with no read slower. `feed_participants` is keyed by `(activity_id, entity_type, entity_id)` and has no `id` or timestamps; its entity index gains `distance`, which makes `involvingDirectly()` faster. `feed_groupings` has no timestamps, and `feed_snapshots.component`, which nothing read or wrote, is gone. (#60)
- The parties table is now `feed_entities` and its morph alias `storyfeed.entity`, since a row can stand for any participant, not only a person or system. The table key is `storyfeed.tables.entities`; the old `tables.parties` key is still read. The table gains a `kind` column, `party` by default; `record`, for a non-model object, is reserved and nothing writes it yet. The `Party` class keeps its name. (#60)

**Upgrading an existing install: rebuild or keep. There is no converting migration.** Delete the published Storyfeed migrations and publish them again (`php artisan vendor:publish --tag=storyfeed-migrations`), then either:

- **Rebuild:** drop the Storyfeed tables (or run `migrate:fresh`) and migrate. You get the consolidated schema, and history is lost unless you re-record it.
- **Keep:** run `migrate` against your existing tables. Each new migration skips a table that already exists, so nothing changes and no data moves. Your rows still hold the `storyfeed.party` alias and your table is still `feed_parties`, so pin both in `config/storyfeed.php`: `'morph_alias' => 'storyfeed.party'` and, under `tables`, `'parties' => 'feed_parties'`. A config you published before this release already has both. Without them, party rows stop resolving and `involving()` misses them. A kept install keeps the old indexes and columns, and works unchanged.

Run your existing Storyfeed migrations before deleting them: the columns they add are not added again. `storyfeed:doctor` reports a missing column with this fix.

## v0.22.1 - 2026-10-28

### Fixed

- `php artisan optimize` no longer touches the database. It ran `storyfeed:cache-snapshots`, which loads feed participants through their models, so on a host that runs `optimize` in the build step (Laravel Cloud) a release adding a column and a scope that uses it, such as `SoftDeletes`, failed every build until the migration shipped alone. The snapshots now compile after every `php artisan migrate`, including one with nothing to migrate, so a deploy needs no extra step. If the pass fails, it warns and skips instead of failing the command, and the trickle catches up. (#225)

## v0.22.0 - 2026-10-25

### Added

- `storyfeed:doctor` warns with `keep_latest.never_supersedes` when a verb that keeps the latest per object has more than `storyfeed.doctor.keep_latest_min_rows` live rows (50 by default; null turns it off) and none superseded, which is what a publish with a new object each time leaves behind. The message suggests `per: 'target'` or `per: 'context'`. A verb declared `within:` is skipped. (#214)
- `Storyfeed::resolveContextUsing(fn (Request $request) => ...)` lets `storyfeed.context` resolve its context without a route parameter, for an app whose tenant is the user's current workspace rather than part of the URL. The middleware calls it when it is given no `:parameter`; a null result runs the request without a context, and with no parameter and no resolver it throws an error naming both fixes. The `storyfeed.context:parameter` form is unchanged. (#216)
- `KeyValue::disclosure('Request evidence')` carries an optional plain-text label that renderers may use to collapse secondary evidence. Every row stays in the payload, a body without a label is unchanged, and blank or malformed labels in stored bodies read as absent. It is presentation, not authorization or redaction. (#212)

### Fixed

- On MySQL and MariaDB, two publishes that tip one Live group over its threshold at once now curate it as that group, rather than leaving every member on the repeat fallback until the hourly `storyfeed:curate` repaired it. Under InnoDB's REPEATABLE READ, the second publish could not see the first one's row while it curated. Now a publish that joined an open burst curates its activity again after the outermost transaction commits, including an app's own transaction around the publish. PostgreSQL already curated these correctly and is unchanged. (#103)
- On PostgreSQL, Live for a quiet entity no longer spends most of its time compiling JIT for the solo stream. As in #161, the planner multiplies the selectivities of `entity_type` and `entity_id`, so five activities read as tens of thousands, and at three million activities the estimated cost cleared PostgreSQL's JIT thresholds: 224ms, 210ms of it JIT. When the window finds no floor, the solo stream is now capped at that depth, which drops nothing: 4ms, no JIT. No schema change. (#162)

## v0.21.0 - 2026-10-14

### Added

- `Headline::toHtml()` accepts an optional `text` closure to draw authored text only as HTML, never token values, without changing entity or entity-list rendering. Text stays escaped when the closure is omitted; callers supplying one own escaping (#207).
- `Storyfeed\Body\Code`, source text plus the language it is in when that is known: `Code::make($diff)->language('diff')->title('Migration')`. The language is a name a highlighter takes (`php`, `diff`), not `Prose`'s media type, and null means it was not known. The source is text and only text, and the fallback line is the title, else the first line of the source (#83).
- `Storyfeed\Body\Callout`, a short note with an intent, after Filament's callout: `Callout::make('This order ships from the backup warehouse.')->title('Split warehouse')->intent('warning')`, with `info()`, `success()`, `warning()` and `danger()` shortcuts. The intent is an open, app-owned word with a glyph intent's rules — core ships no vocabulary and validates none — defaulting to `note`, and the fallback line is the title, else the content (#83).
- A composed feed can group entries by their shared context. `->groupBy(Group::byContext()->headline(':context shipped :count changes'))` folds the entries that name one `context()` into one normal group node with axis `context`, so the kits draw the strip, the "+N" and the expansion as they do for any group. It works in kept order (`inOrder()`) and for dateless entries: the group stands where its first member does in kept order, and at its newest member's time otherwise. The node pins `:context` and carries the context as its singular `context`, and `:count` is the number of members. Role filters, `only()`/`except()` and limits apply to the members, a group left with none is omitted and one left with a single member reads as that activity. Entries with no context, or alone in theirs, read solo, and a member never also reads as a solo row. `members($node['id'])` on the same composed feed reads a group's members past its `children`, from the entries added. Without `groupBy()`, a composed feed reads exactly as before. `groupBy()` takes only `Group::byContext()`, and its headline is held to the tokens the axis pins, as a Story's group headline is. `context` is registered as a row-backed axis, like `composite`, so Live never curates it (#206).
- A composed entry can be a composite. `Entry::objects($files)`, in place of `object()`, mirrors `Storyfeed::activity()->objects()`: the entry reads as one `composite` group node in every read mode (Log, Live, kept order and grouped by context), with one member per object, reusing the composite axis and payload shape a recorded composite has. Members may be models, party names or entity arrays, as any role takes, and `object()` with `objects()` throws, as it does when recording. The entry's own headline is the group's and is held to the tokens the composite axis pins, so `:object` throws while `:objects` and `:count` are allowed; members read from the feed file. A composite's members never join a Live group or a context group, filters apply to them, and `members($node['id'])` on the same composed feed pages them. Its activity's JSON-LD `object` is an `OrderedCollection` of its members, as for a recorded composite, read from memory with no query (#206).

## v0.20.11 - 2026-10-12

### Fixed

- A model label longer than 255 characters no longer fails its snapshot or tombstone write on PostgreSQL and MySQL (#197). The label is shortened to the column's 255 characters, ending in "…". No migration is needed. To show the full text, put it in the entity's body or `data`.

## v0.20.10 - 2026-10-12

### Fixed

- `storyfeed:doctor`'s `hydration` check no longer fails on a Feedable whose `getMorphClass()` can't answer on a blank instance, for example one that returns an attribute (#194). It skips the class, which the `surface` check already reports as `surface.uncheckable`, and checks the rest, as `storyfeed:cache` and `surface` have since #151.

## v0.20.9 - 2026-10-12

### Changed

- The Boost guideline and the `storyfeed-development` skill are brought up to date with 0.20.x (#187): `Image::size()` and its five sizes, `Table`, `CallToAction` and `Component`, `Storyfeed::compose()`, sources, `withoutStorage()`, entity arrays, `Act`, `keepLatest()` and the doctor's `keep_latest` findings, `Storyfeed::fake()` assertions, named feeds and `actorsOnTarget`. A test now fails when a public `Storyfeed` facade method or a body type is named in neither file, so a release that adds API has to update them.

### Fixed

- `php artisan optimize` no longer fails on a deploy that runs it before `migrate`, when `feed_activities` hasn't gained a column yet (#190). `storyfeed:cache-snapshots` declined while `feed_snapshots` was behind, but it also reads every role on `feed_activities`, so a Laravel Cloud build upgrading across v0.19.0 failed with "column location_type does not exist". It now declines while any of the package's tables is behind, which the doctor already reports. The snapshots compile on the next `optimize` after `migrate`, and the trickle catches up in the meantime.

## v0.20.8 - 2026-10-12

### Fixed

- `storyfeed:doctor`'s `keep_latest` check no longer slows with the square of an object's history (#177). On an object deleted with a large history, where every row is soft-deleted and none is live, the check probed the whole history once per row. It now finds the newest live row on each key once, as a grouped derived table limited to the keys that have soft-deleted rows, and joins it to the soft-deleted rows, in the same single statement. Findings are unchanged, and there is no migration. Measured on the statement alone at 1M activities (994K, with 8,198 soft-deleted on one deleted object): MySQL 8.4 went from about 4 h 43 min before #176 and 13.4 s in v0.20.7 to 0.69 s, and PostgreSQL 18 from 3.5 s in v0.20.7 to 0.47 s, faster than the 0.54 s it took before #176.

## v0.20.7 - 2026-10-11

### Added

- An Image body can say how large a feed should draw it (#181): `Image::make($src)->size('inline')`. There are five semantic sizes, named by role rather than pixels: `thumbnail` (a small identifying picture beside the text), `inline` (a supporting picture in an update), `card` (a project or link card), `feature` (the picture the update is about) and `full` (the full column, as today). It's written as `$meta.size`, and `withMeta(['size' => …])` takes it too. An unknown name throws `InvalidArgumentException`, listing the five. Without a size, the picture is drawn full-width as before. The lengths belong to the renderer: storyfeed/ui maps each size to a CSS variable an app can retune, and lets a page set a default for a whole feed.

## v0.20.6 - 2026-10-11

### Fixed

- `storyfeed:doctor`'s `keep_latest` check no longer runs for hours on MySQL with a large feed (#175). MySQL ran its correlated `EXISTS` as a join that started from every live row and probed each one's object history, which took about 4.7 hours at a million activities. The check now compares each soft-deleted row with the newest live row on its key, in one statement driven from the soft-deleted rows. A new index on `feed_activities` `(object_type, object_id, verb, published_at)` keeps each comparison short: publish and run the additive `add_keep_latest_index_to_feed_activities_table` migration. Findings are unchanged.

  **Known trade-off:** on an object that was deleted with a large history, so that every row on it is soft-deleted and none is live, the check now costs about N² for N activities on that object, on every database. At a million activities with one such object holding about 8,000 rows, the check takes 13 s on MySQL (from hours) and 3.5 s on PostgreSQL (from 0.5 s). This only affects `storyfeed:doctor`, never a feed read. #177 tracks removing it.

## v0.20.5 - 2026-10-11

### Changed

- **Breaking:** `ActivityType` no longer implements `FeedVerb` and has no `verb()` or `activityType()` method: it is the Activity Streams vocabulary only (#97). **To upgrade:** wherever you record with an `ActivityType` case as the verb, or call `verb()` / `activityType()` on one, use `Act`, which reaches every activity type: `Act::Create` for `ActivityType::Create`, `Act::TentativelyAccept` for `ActivityType::TentativeAccept`. Mapping a verb to an `ActivityType` (`activityType()` on an app enum, `Storyfeed::verbs()`, `->type()`) is unchanged.

### Fixed

- On PostgreSQL, Live over a scoped feed whose entity has little history no longer reads slowly at scale (#160). The group aggregate ran unbounded when the windowed read found no floor, and the planner misjudged the entity's rows and compiled JIT for a query touching a handful of them (about 340 ms at a million activities). With no cursor, it now reads the eligible history in timeline order, capped at the depth the window already searched, which drops nothing. The same read takes about 31 ms. Other databases are unaffected.
- A group whose verb has no group headline no longer reads "added a menu item, items" (#163). When core words a group from the verb's single-activity headline, it swaps a token whose members differ for the plural noun ("Sally uploaded files"). It now leaves a token that comes right after `,` `:` or `(`, or before `'s`, since a plural noun reads wrong there, and the group shows the verb label. Register a group headline to word it.

## v0.20.4 - 2026-10-11

### Fixed

- `storyfeed:cache`, and so `php artisan optimize`, no longer fails on a Feedable that works out its morph class from its attributes (#151). With a morph map required, it read each discovered Feedable's alias from a blank instance, and a `getMorphClass()` that returns `$this->kind` threw a `TypeError` there. It now prints a line naming the class and the error, and caches. `storyfeed:doctor`'s `surface` check reports the class as `surface.uncheckable` (a warning while a morph map is required, information otherwise) and checks the rest.

## v0.20.3 - 2026-10-11

### Changed

- `Excerpt` is complete by default; call `truncated()` when the text was cut (#152). Most excerpts are whole (a comment, a clause, a note), so apps wrote `truncated(false)` on almost every one, and forgetting it made the kits mark complete text as cut. The body is now v3. Stored rows are not rewritten and keep their meaning: a v2 row without `truncated` still reads as `true`, and a v1 row without it as `false`, as before. A v3 row without it reads as `false`. Renderers that read a body without calling `upgrade()` must apply the new default: an absent `Excerpt.truncated` is `false` from v3. An app that wants an excerpt marked as cut adds `->truncated()`; `->truncated(false)` still works and now writes nothing.

## v0.20.2 - 2026-10-11

### Added

- Composer-and-renderer mode (#131): `Storyfeed::withoutStorage()`, called from a service provider's `boot()`, declares that the app composes and renders feeds from its own data and has none of core's tables. Nothing is scheduled (no `storyfeed:curate`, no `storyfeed:prune --bursts`), a Feedable model's save, delete and restore write nothing, and recording an activity (`Storyfeed::activity()`, the `storyfeed()` helper, a Story class, `Storyfeed::publish()`) throws `Storyfeed\Exceptions\StorageDisabled` instead of a SQL error about a missing table. `Storyfeed::compose()`, named sources, the feed file and every kit work as before. `storyfeed:doctor` reports the mode as `recording.without_storage` and skips its `tables` and `maintenance` checks. `storyfeed:install --without-storage` publishes the config and creates `routes/feed.php`, with no migrations and no `.env` line, and prints the declaration to add.
- `Storyfeed::deleteFromFeed($model)` and `Storyfeed::forceDeleteFromFeed($model)` (#137): the trait's `deleteFromFeed()` and `forceDeleteFromFeed()` for a model registered with `Storyfeed::feedable()`, which has no trait to call them on. Until now the only way was the `@internal` actions.
- `->meta([...])` writes an app's own metadata to a batch or a tombstone (#100), stored as free-form JSON in `feed_batches.meta` and `feed_tombstones.meta`. On the activity builder, `record()` (`meta:`) and verb enums it goes to the batch the activity joins, the actor's sitting, and each activity's keys are written over the batch's earlier ones; an activity that joins no batch drops it. A queued activity carries it to the worker. On a tombstone it is `PendingTombstone::meta()`, in the entity's `->tombstone(fn (PendingTombstone $tombstone) => $tombstone->meta([...]))`, and a force delete after a soft delete adds to what the soft delete wrote. Top-level keys starting with `storyfeed.` are reserved for core and throw.
- `Entity::absent($role)` and `Entity::isAbsent()` on the `Storyfeed\Support` readers: an empty role read as an entity, with no type, label or link, that reads as its fallback words ("Someone"). It is neither degraded nor a tombstone.

### Changed

- The error for a non-Feedable model role on a composed entry or a source item offers an entity array with its own `media` first.
- Live orders groups that share an instant by their highest member id, descending (#104), where it ordered them by grouping axis and hash. For a group of one that is its activity's id, so Live and `log()` now read same-instant rows in the same order. The full order is: `published_at` descending (a group's newest member's), then groups before solo activities, then id descending (a group's highest member id), then axis and hash. It holds on stored feeds and sources, and it rests on ids a rehash cannot change, so a live cursor keeps its place across `storyfeed:curate --rehash`. Grouped cursors carry the id, so a cursor minted before this can skip groups tied at its own instant once.

### Fixed

- Saving a Feedable model no longer fails when the `feed_snapshots` table doesn't exist, with or without `withoutStorage()`: the save writes no snapshot (#131). Before, creating a Feedable model on an app without core's tables threw `Table 'feed_snapshots' doesn't exist`.
- `$context->model()` in a `feedMedia()` resolver returns the model a composed entry or a source item named the role with (#138). It returned `null` for an unsaved model, so a resolver that read the model gave no link or media, and it queried a saved model again on a feed that otherwise runs no query. It now hands back that instance with no query. `with:` and `withCount:` load onto it, batched across the page's instances of the class; `withTrashed:` is moot. Stored activities hydrate from the database as before.
- The Activity Streams document carries the `url` and `media` of an entity with no model behind it (#136). Both reached the JSON payload but not the AS2 output, so its links and pictures were lost there. A link goes out as `url` (as `id` on an actor), and `icon`, `image` and `preview` as Link objects, as a model's `feedMedia()` pictures do.
- A slot-form `Image` or `MediaObject` body on a party name (`->action('ship', 'Storyfeed')->body(Image::make())`) drew nothing and said nothing (#136). A party name declares no pictures, so it now throws when the entry is added, as an inline entity does, naming the slot and both ways out: pass an entity array that declares the picture in its `media`, or give the body its own.
- `Headline::toHtml($closure)` draws an empty role through the closure too (#98), as an `Entity::absent()`, so a renderer can put its own element or class on an anonymous actor's "Someone". It used to skip the closure and write the bare words. A closure typed `fn (Entity $entity)` keeps working.
- `storyfeed:curate` does nothing, and says so, when `storyfeed.grouping.curate` is false (#99). It stamped winners that Live ignores while curation is off, leaving stamps that suggested it was on; `--rehash` and `--rebuild-bursts` are skipped the same way. `--release` still releases dangling composite claims, which render either way, and no longer stamps winners for the members it hands back while curation is off, as prune already did not.

## v0.20.1 - 2026-10-11

### Added

- An entity with no model behind it can declare `media` (#133): `['type' => 'product', 'label' => 'InvoiceJam', 'media' => ['icon' => 'https://…/invoicejam.svg']]`. It takes `icon`, `image` and `preview`, each a URL, a `FeedImage` or its array form (`src`, `mediaType`, `width`, `height`, `alt`), and `initials` and `color`, and it reaches the payload's `media` in the shape a model's `feedMedia()` gives it. So an inline actor draws a picture avatar, and a slot-form `Image` or `MediaObject` body on an inline entity shows the picture it declares. It works on composed entries, array source items and the write path, which stores it with the entity, as it stores its `url`.

### Fixed

- A slot-form `Image` or `MediaObject` body (`Image::make()`, `->image(MediaSlot::Icon)`) on an inline entity of a composed entry or a source item drew nothing and said nothing. It now throws when the entry is added, naming the slot and both ways out: declare the picture in the entity's `media`, or give the body its own (`FeedImage::make()->src($url)`). Model roles are unaffected, and so is the write path.

## v0.20.0 - 2026-10-10

### Added

- Composed feeds (#127): `Storyfeed::compose()` builds a feed by hand from data the app already has (a project showcase, talks, a record's status progression) and reads it into the same payload as any feed, ready for a kit. `->add(fn (Entry $entry) => ...)` adds an entry with the recording vocabulary (`by()`, `action()`, `on()`, `at()` and the other role methods, `data()`, `body()`, `startsAt()`, `endsAt()`) plus `publishedAt()`, which is optional: an entry without one is dateless. `->inOrder()` keeps the order the entries were added in, and its cursor pages by position; without it, entries read newest first and dateless ones follow, in the order given. `get()`, `cursorPaginate()` and `simplePaginate()`, role filters, `only()`/`except()` and limits work as on a source. A composed feed reads as Log unless it asks for `live()`, whatever `grouping.default` says, so an entry's own headline is never folded into a group's. `live()` on a feed kept in order throws, since grouping would reorder it, and a dateless or verbless entry never groups. Entries dated in the future are shown. A composed feed needs no tables, migrations, snapshots, trickle, cache or queue: model roles are read through `toFeed()` as the feed is read, and the read runs no query.
- An entry's own headline: `->headline(':actor shipped :object', ['actor' => $team, 'object' => $release])`, with replacements as `__()` takes them. A key that names a role sets that role; any other key is replaced in the text when the entry is added (`:key`, `:Key`, `:KEY`), so only role tokens reach the payload. A model or an entity under a key that is not a role throws, and so does a headline that names a role the entry leaves empty outside an optional `[ ]` segment. The verb is optional: an entry with a headline alone has no verb, glyph or feed-file wording. The entry's headline wins over the feed file's; an entry with a verb and no headline of its own reads the feed file's wording for it, as a source item always has.
- `->addMany($items, fn ($item, Entry $entry) => ...)` adds an entry for each item, as `createMany()` creates a model for each.
- An array source can keep its order: `'in_order' => true` on a named `array` source, or `new ArraySource($items, inOrder: true)`. It never groups and pages by position, as a composed feed kept in order does; an explicit `live()` on one throws. Array items take an optional `headline`, a template whose roles are the item's own, and `verb` and `published_at` are optional there too.
- The payload allows `published_at: null` on a dateless entry and `verb: null` on a verbless one, both only on nodes from a composed feed or a source; stored activities always have both. A source's items may be dateless or verbless too.

### Changed

- Renamed `Storyfeed\Sources\SourceItem` to `Storyfeed\Sources\Entry`. One class is the fluent form a composed feed's `add()` closure receives, `Entry::make(...)` with named arguments for a source's `items()`, and `Entry::from($array)` for the array form, whose keys are unchanged. `Entry::make()`'s verb and date are optional. An entry has no `from()` target alias, since `Entry::from()` reads arrays; use `on()`, `to()` or `target()`. Error messages say "entry" where they said "source item".
- A model role on a composed entry or a source item must be Feedable (#131 comment). One that is not would read with a `null` label and its class as the type, so it throws, asking for an entity array or a Feedable model. Nothing is stored for an entry, so `toFeed()` is the only label it has.

## v0.19.0 - 2026-10-10

### Added

- An activity can feature a role other than its object (#76): the role whose entity the row draws as its body. `featuringActor()`, `featuringTarget()`, `featuringOrigin()`, `featuringResult()`, `featuringInstrument()`, `featuringLocation()` and `featuringGenerator()` on the activity builder and verb enums; `featuringObject()` is the default and undoes an earlier call; `withoutFeature()` draws no entity body, while the activity's own body and meta line still render. A verb sets a default with the same methods (`Story::verb('unveil')->featuringLocation()`), and an activity overrides it. Featuring an empty role throws `IncompleteActivity` when the activity is recorded; at read time a missing featured entity draws no body, and the row is never hidden. Activity nodes carry `featured`: the role, or `null`. Stored in a new `featured` column on `feed_activities` (`object` by default, so existing rows feature their object): publish and run the additive `add_featured_to_feed_activities_table` migration. Until it runs, only an activity that names a featured role fails to record.
- A group's strip (#93): group nodes carry `featured`, naming a role only when every member features it and the axis pins it to one entity, so the row draws that entity once; otherwise `null`. `sample.featured` has one entry per sampled member, newest first: that member's featured entity, so an entity can repeat. A member that features nothing, or features an empty role, contributes no entry. `distinct.featured` counts every member that has a featured entity, across the whole group, and `distinct_tombstoned.featured` how many of those are tombstones. `grouping.sample_limits.featured` caps the strip (default 3).
- `location` and `generator` roles (#75), from Activity Streams: where the act happened ("unveiled Storyfeed **at GPUG Waterloo**") and what produced it ("posted **from the iOS app**"). They work like `origin`, `result` and `instrument`: `->location()` (or `->at()`) and `->generator()` on the activity builder, Story classes and verb enums, `location:` and `generator:` on `record()` and on array source items, the `location()` / `locationType()` and `generator()` / `generatorType()` filters, `:location` / `:generator` headline tokens (`:locations` / `:generators` on groups), payload keys, `sample.locations` / `sample.generators` and their `distinct` counts on group nodes, participants rows for `involving()`, the `la`/`lid` and `ga`/`gid` axis fields, and `location` / `generator` in the Activity Streams document. Publish and run the additive `add_location_and_generator_to_feed_activities_table` migration: the trickle and snapshot rebuild read the new columns, and the doctor's `columns` check reports them missing until it runs.
- Read a group's members past its `children` (#94): `Storyfeed::feed()->members($node['id'])` returns the group's members as activity nodes, newest first, in a `CursorPaginator` like `cursorPaginate()`, with the same `$perPage`, `$cursorName` and `$cursor` arguments as Laravel's. Members are read through the feed's own scope and publish gate, so a reader never sees a member the feed would not show, and a tombstoned member is still listed. Core ships no route: an app wires one, as it does for paging the feed. A source-backed feed refuses it.
- doctor's `media` check (#107): a body that shows one of its model's `feedMedia()` pictures by slot (`Image::make($this->feedMediaIcon())`, a custom `slots.<name>`) on a model whose `feedMedia()` never sets that slot is an Error, `media.unset_slot`, because the block draws its text and no picture. It reads the newest snapshot bodies and probes the type's `feedMedia()` with them under every registered feed; a slot set for some rows and not others is not reported.
- `storyfeed:doctor` points at what to do with a finding (#106). After the findings, on a healthy run too, it names its own `--fail-on`, `--only` and `--json` flags. A coverage finding that a `HeadlineCoverage` assertion guards ends by naming it (`assertCoversRecorded()` for a recorded pair's headline or icon, `assertCoversGroups()` for a group headline), and the assertion rides on the finding's `Fix` as `guard`, so `--json` carries it; a finding no assertion covers, such as an actorless template, has no guard. The report starts with `Installed: storyfeed/storyfeed dev-main@<sha>` for every installed `storyfeed/*` package, and `--json` adds an `installed` key. Run inside the package itself, the root package prints no commit, since Composer's reference for it is not HEAD.
- `simplePaginate($perPage, $pageName, $page)` (#95): numbered pages with no total, as Laravel's `Paginator`, the nodes in `data`. An offset page over a live feed shifts as new activities arrive, so `cursorPaginate()` stays the default. There is no `paginate()`: a total would mean counting the whole grouped feed, and calling it throws with that reason.
- Closed burst windows are swept (#91). `feed_grouping_bursts` holds the window each grouping key is in, consulted only when an activity is recorded, and it grew by about 2.4 rows per activity, forever. `storyfeed:prune --bursts` deletes the windows that closed more than `storyfeed.grouping.burst_retention_days` ago (default 7; `null` keeps every window), judging each by its own quiet gap and ceiling, in chunks of 1,000 with no lock held across chunks; a window a publisher touched inside the grace is kept. Core schedules it daily, as it does the hourly curate repair, and plain `storyfeed:prune` sweeps too. Reads never touch the table, so no feed changes. An activity recorded late, with a `published_at` inside a window that closed more than the grace ago (an import or a backfill), now opens its own group instead of joining that window; `storyfeed:curate --rebuild-bursts` still regroups history. At 3M activities with 7.2M closed windows, clearing the backlog took 68s on PostgreSQL, 135s on SQLite, 215s on MariaDB and 324s on MySQL; a daily run deletes about a day's windows.
- `cursorPaginate()` takes a `$cursor` argument, as Laravel's and `members()` do. A cursor given to `cursor()` on the builder is honoured too, before the request's.
- `Storyfeed\Grouping\Anchor` (#117): a group node's `id` as a value object, shaped like Laravel's pagination `Cursor`. `new Anchor($axis, $hash)`, `encode()` for the `id`, `Anchor::fromEncoded($id)` to read one back (`null` for a string that is not a group id), and `parameter()`, `parameters()` and `toArray()`. `members()` takes an `Anchor` or its encoded string, as `cursorPaginate()` takes a cursor or its string. The encoding is versioned, so a later version can carry more without a payload change, and every version ever emitted still decodes. Group ids do not change.

### Changed

- Reads return Laravel's collection and paginators, and the payload is the node shape (#95). `get()` returns a collection of `FeedItem` readers whose JSON is a plain array of nodes. `cursorPaginate()` and `members()` return Laravel's cursor paginator JSON with the nodes in `data` only: the `items` key and the duplicate it carried are gone. `payload_version` and `sync_token` are extra top-level keys after Laravel's, where an API resource's `additional()` puts them, and `syncToken()` reads the token in PHP. `get()` has no cursor and no sync token: page with `cursorPaginate()`. `Storyfeed\Payload\FeedPage` is internal and no longer an envelope (no `toArray()`, JSON, array access or `Responsable`). `prev_cursor` and `prev_page_url` stay Laravel's, `null` until backward paging exists (#96).
- Every class in `Storyfeed\Actions` is marked `@internal`. They are how the package does its work, not API it promises: call the facade, the builder, the models and the Artisan commands instead.
- A group node's `id` is reversible, so `members()` can read the group back from it: `grp_` and the base64url of its axis and grouping hash, replacing a SHA-1 of them. Every group `id` changes once; it stays opaque, and stable from here.
- A closure axis's key is always digested (#117), whatever its length, so a group's `id` never carries the app's own value, such as an email a closure returns. Recipe axes are unchanged. Groups on a closure axis need one regroup: run `storyfeed:curate --rehash`.
- `involving()` reads an entity's activities in feed order from the participants index (#52). A read joins the entity index `(entity_type, entity_id, published_at, activity_id)`, which the 1.0 schema keeps (#58), and orders, pages and gates on the participant row's copy of `published_at`, so a page costs the rows it shows whether the entity is in five activities or in all of them. At one million activities on SQLite, a project's Live page went from 615ms to 49ms, and finding the 480th activity of a document in 0.8% of history from 14ms to 0.3ms. A participant row's `published_at` follows its activity: saving a rescheduled activity re-stamps its rows, doctor's `participants` check reports `participants.drift` for rows a query builder update left behind, and `storyfeed:participants` rewrites them. No schema change.
- A Live page counts its groups' distinct entities in one query, and loads its snapshots in one (#121). The counts behind `distinct`, `distinct_tombstoned` and `distinct.featured` were a query per role plus one for the featured role, and the snapshots a query per filled role, run separately for the page's solos and its group members. A Log page loads its snapshots in one query too. Payloads are unchanged. At one million activities a Live page went from 23 queries to 9, and from 104–138ms to 65–86ms on MySQL, MariaDB and PostgreSQL and from 45–52ms to 37ms on SQLite.
- doctor's `aggregates.missing` no longer calls the singular fallback safe (#105). It says the fallback substitutes a plural noun into a sentence written for one, which may not read correctly, and that only a group headline is guaranteed to.

### Removed

- `removedBy` on a payload entity's `tombstone`. It was reserved for redaction and always `null`; nothing set it, and Activity Streams has no term for it. A tombstone carries `formerType`, `deleted` and `approximate`.

### Fixed

- A Log page on MariaDB 12 no longer reads every composite in history. The check that leaves a composite's parent row out of Log was a NOT EXISTS, which MariaDB 12.3 ran as an antijoin over every composite row: 290ms a page at one million activities and 830ms at three million in the nightly benchmark. It is a scalar probe per row now, as the Live queries already use.
- doctor's `aggregates.missing` sees the repeat groups Live renders from activities curation has not reached yet (#101), such as history before the first `storyfeed:curate`. It sampled stamped winners only, so a live surface could render a repeat group with no headline while the check stayed green. It now selects the rows Live reads.

## v0.18.0 - 2026-10-09

### Added

- `Image` can carry its own picture: `Image::make('https://cdn…/day-3.jpg')->alt('…')->width(1200)->height(800)`, or `Image::make(FeedImage::make()->src(…))`. The src is stored in the body: cacheable, needing no `feedMedia()`, and it ages. Stored as `src` (with `mediaType`, `width`, `height`, `alt` and `caption`) in `Image` v3.
- `getFeedMedia($slot)` on `InteractsWithFeed`: one of the model's `feedMedia()` pictures for a body to show, delivered when the feed is rendered. `Image::make($this->getFeedMedia('sparkline'))`, `MediaObject::make()->image($order->getFeedMedia('preview'))`. It returns a `Storyfeed\DeferredMedia`, never a string, so passing it to `FeedImage::src()` is a type error.
- `feedMediaIcon()`, `feedMediaPreview()` and `feedMediaImage()` on `InteractsWithFeed` are back, as shorthands for `getFeedMedia('icon' | 'preview' | 'image')`.
- Custom media slots: `FeedMedia::slot('sparkline', FeedImage|FeedResource)` in the resolver. They are written under `media.slots.<name>` and stay out of the Activity Streams document. A body stores one as `"image": "slots.sparkline"`. `slot()` refuses the built-in names.
- `MediaObject::image()` takes a `FeedImage` too, stored in the body as `{src, mediaType, width, height, alt}`, in `MediaObject` v5.
- A role can be filled by an entity with no model behind it, on the write path, in the shape the array source reads: `->object(['type' => 'vote', 'label' => 'their vote'])`, optionally with `url`, `id`, `data` and `body`. Every role method, `record()`, `Storyfeed::activity()` and the verb enums take one. Its type and id go in the role's columns and the rest is stored inline with the activity, in the new `entities` column: no snapshot row, never hydrated or refreshed. It renders like any entity in the payload, the headline and the Activity Streams document. With an `id` it is in the participants index; without one, `involving()` does not find it. The trickle, `uncached()` and the doctor's `entities` and `participants` checks leave it out. Publish and run the additive `add_entities_to_feed_activities_table` migration before recording one. `Activity::inlineEntity($role)` reads it back.
- The `change_feed_references_to_strings` migration converts app-reference columns from tables published before 0.13 to the `varchar(36)` shape core compares against: the seven activity roles, `feed_snapshots.model_id`, `feed_batches.actor_id`, `feed_batch_locks.actor_id`, `feed_participants.entity_id` and `feed_tombstones.model_id`. The `cached_*` package keys stay bigint. Columns already in shape are skipped, so a fresh install changes nothing. `down()` casts back to bigint, and refuses when a column holds ids that aren't integers. On PostgreSQL, tables from 0.12 failed every read that joins tombstones (`operator does not exist: character varying = bigint`); publish and run the migration before upgrading.
- `storyfeed:doctor` reports reference columns that aren't in that shape (`references.shape`), and a check that throws while they aren't says so.
- `STORYFEED_SNAPSHOTS=sync|cached` (`storyfeed.snapshots.compile`, default `cached`), configured like `QUEUE_CONNECTION`. Set `STORYFEED_SNAPSHOTS=sync` locally and `toFeed()` changes show on reload: as Blade recompiles an edited view, the first feed read of a request compares the modification times of the Feedable model and Story class files with the last pass, and when they changed runs the bounded `storyfeed:cache-snapshots` pass once. Reads still use cached snapshots, so rows show each entity as it was then, as in production. `cached` is today's behaviour: `php artisan optimize` compiles, and the trickle catches up. `storyfeed:install` writes `STORYFEED_SNAPSHOTS=sync` to `.env` and a commented line to `.env.example`. `storyfeed:doctor` and `php artisan about` show the mode, and the doctor's `snapshots` check warns when `sync` is set outside `local` and `testing`.

### Changed

- Every entity has an avatar (#92). When an entity declares no `icon`, core derives what it left undeclared: `initials` from its label (first letter of the first and last words, uppercase) and a `color` from its morph alias and key, hashed onto a fixed palette (`Support\Avatar::PALETTE`), so the same entity gets the same tile everywhere. A party is hashed by its key. A tombstone takes the neutral `#6b7280`, and an entity with no label shows `?` on it. Declared values still win. Entity `media` is therefore never null. Not on the Activity Streams wire.
- `Image::make()`'s first argument is the picture: a URL, a `FeedImage`, `getFeedMedia()` or a `MediaSlot`. `caption`, `alt`, `width` and `height` follow it; named arguments are unchanged. With none, it shows the `preview` slot as before.
- `Image` v3 writes `image` whenever the body shows a slot, including `preview`. Stored v2 rows upgrade unchanged: an absent `image` is `preview`.
- Entity `media` carries `slots`, a map of custom slots that is empty when there are none.
- `HasImageSlot::image()` takes a `FeedImage`, `DeferredMedia` or `MediaSlot`, and `getImage()` returns a `FeedImage` or `DeferredMedia`.

### Removed

- `withIcon()`, `withPreview()` and `withImage()` on `Image` and `MediaObject` (and `HasImageSlot`). Use `->image($this->feedMediaIcon())` on `MediaObject` and `Image::make($this->feedMediaIcon())`, or `feedMediaPreview()` and `feedMediaImage()`.

## v0.17.0 - 2026-10-09

### Added

- Activities can record the time range they describe: `->startsAt($date)` and `->endsAt($date)` on the builder and on verb enums, and `record(startsAt:, endsAt:)`. Either end may be left open ("from Oct 9"); a range that ends before it starts throws. The names follow `->publishedAt()` and Laravel's `*_at` columns (Cashier's `ends_at`). `published_at` stays the sort key and the cursor. Publish and run the additive `add_time_range_to_feed_activities_table` migration before recording a range.
- Activity nodes carry `starts_at` and `ends_at`, null when absent; `FeedItem::startsAt()` and `FeedItem::endsAt()` read them. Group nodes carry no range.
- The Activity Streams document carries `startTime` and `endTime`, and `duration` when both are known, as an ISO 8601 duration in days and time (`P19DT4H30M5S`), never months, whose length depends on the calendar. The range lives on the activity because AS2 defines these properties on every Object and an activity is one; the payload has no `duration` key, since a renderer derives it from the two ends.
- Feed sources. `Storyfeed::feed()->source('roadmap')` reads a named source from `storyfeed.sources`, the way filesystem disks are named, and `Storyfeed::extend('github', fn ($app, array $config) => new GitHubSource($config))` registers a driver returning a `Storyfeed\Contracts\FeedSource`. A source returns `SourceItem`s or arrays: a verb, roles (a model, a party name, or a `['type', 'label', 'url']` entity with no model), `published_at`, data and a body. They go through the normal read pipeline into the same payload: headlines, bodies, Log and Live grouping, `only()`/`except()`, limits and cursors. `database` stays the default source. Any other source is read in memory, throws on `involving()`, `involvingType()` and `query()`, and its pages carry a null `sync_token`.
- The `array` source reads static content that never touches the database: `['driver' => 'array', 'items' => [...]]` in `storyfeed.sources`, or `Storyfeed::feed()->source(new ArraySource($items))`. Filters run in memory over the given items. An item may carry `starts_at` and `ends_at` like a recorded activity.
- `Storyfeed\FeedBody`, an abstract base class for body types after Laravel's `JsonResource`: `make()` forwards to the body's constructor, `toPayload()` is final and writes the `$body`/`$v` envelope, and a body type supplies `body()`, `bodyType()` and optionally `defaults()`, `version()` and `upgrade()`. It includes `when()`, `unless()` and `tap()`, and `required()` throws naming the method to call. `Contracts\FeedBody` remains the contract for bodies that cannot extend it.
- `Storyfeed\Body\Concerns`: `HasTitle`, `HasContent`, `HasFiles`, `HasImageSlot` and `HasFootnote`, each a typed property with a setter and a getter (`getTitle()` and so on), shared by the core bodies and available to app bodies.
- A reserved `$fallback` key (`Contracts\FeedBody::FALLBACK`): `->fallback('…')` on any body writes one plain-text line for renderers that cannot draw its type. A body type may derive one by overriding `defaultFallback()`.
- A reserved `$meta` key (`Contracts\FeedBody::META`), after Laravel Nova's `withMeta()`: how a body is to be drawn, written only when set. `->maxHeight('16rem')` or `->maxHeight('none')` on any body sets `$meta.maxHeight`, taking a CSS length or `none` and throwing otherwise. `->fullHeight()` is shorthand for `->maxHeight('none')`: no maximum height, so the body is shown in full. `->withMeta(['acme.layout' => 'wide'])` merges any other key; app keys carry a dot so they never clash with a core key.
- `Image::make()` accepts `image:`, and `Image` gains `image(?MediaSlot)`.
- `Storyfeed\Body\Table`, a body for tabular data after Artisan's `table($headers, $rows)`: `Table::make($headers, $rows)->title('…')`, or fluently with `headers()`, `rows()`, `row()` and `footer()` for subtotal and total rows. A cell is a string, int, float, null or `FeedLink`; text is plain and keeps its line breaks. Ragged rows are padded with null, and a row wider than the headers throws, naming the row. A titled table falls back to its title.
- `FeedLink` owns the link: `FeedLink::to($href)` (after `URL::to()` and `redirect()->to()`), `FeedLink::toEntity($label)` for the entity's own link (after `redirect()->toRoute()`), and `modal()` and `attributes()`, which merge as `View::with()` does. `FeedMedia::link(FeedLink|string)` and `link:` set the entity's link; `FeedMedia::url($href)` stays as the short form for a plain one.
- `Storyfeed\Body\CallToAction`, a short heading, a sentence or two and one action, after Laravel's `MailMessage::action($text, $url)`: `CallToAction::make(subject: '…', content: '…')->action('See the roadmap', FeedLink::to($url)->modal())`. The action's text is its own and its link is a `FeedLink`, so a string is a plain link and `FeedLink::toEntity()` goes to the body's entity. `subject` and `content` are optional; the fallback line is the subject, else the action's text.

### Changed

- A role filter given a party name looks the party up when the feed is read, not when the filter is added.
- All eight core bodies extend `Storyfeed\FeedBody`, and their constructors are now the `make()` signatures.
- Bodies write a setting only when it differs from its default; `upgrade()` fills defaults back in. New versions: `Excerpt` v2, `FileAttachment` v2, `Image` v2, `Component` v2, `ItemList` v2, `Prose` v2, `KeyValue` v3, `MediaObject` v3. Stored rows of earlier versions upgrade as before. Renderers that read a body without calling `upgrade()` must apply the defaults: an absent `Excerpt.truncated` is `true`, an absent `Prose.mediaType` is `text/plain` from v2, and an absent `Image.image` is `preview`.
- `KeyValue::upgrade()` returns `verbatim` on every row.
- `Prose::content(null)` clears the text, so using the body throws `IncompleteFeedValue`; it used to store an empty string. `MediaObject::content()` accepts a `Stringable` or scalar.
- The entity's `url`, `attributes` and `modal` are one `link`: `{href, modal, attributes}`, or null when the entity is not linkable. `Support\Entity::url()`, `attributes()` and `isModal()` read it.
- Links inside bodies carry `{label, href, modal, attributes}`. `ItemList` v3 and `MediaObject` v4; stored links upgrade with `modal: false` and empty `attributes`. A body link without an href throws unless it is `FeedLink::toEntity()`, and one without a label throws naming `label()`. A `toEntity()` link is written as `href: null`, the shape it always had.

### Removed

- `FeedMedia`'s `attributes:` and `modal:` arguments and its `attributes()` and `modal()` methods. Use `link(FeedLink::to($href)->modal()->attributes([...]))`.
- A `FeedImage` as `FeedMedia::url()`, and with it `media.url` and the AS2 `url` Link object. Put a full-size picture in `image`.
- `FeedLink::make($label)` without an href as the entity's own link. Use `FeedLink::toEntity($label)`.

## v0.16.0 - 2026-10-09

### Added

- Feed and activity builders can filter origin, result and instrument by identity.
- `FeedMedia::make()->initials('AC')->color('#438d98')` declares a text avatar for an entity without a picture, carried as `media.initials` and `media.color` beside the `icon` slot. Parties accept both in `$media`.

### Removed

- `Verb::fill()` and `Verb::ARRAY_KEYS`. Configure the fluent `Verb` instead.
- Array returns from resource and invokable Story actions. Return the `Verb` or a headline string.
- `Storyfeed\Testing\GrammarCoverage`. Use `HeadlineCoverage`.
- `Storyfeed\Healing\StoryRetirement`. Use `ActivityRetirement`.
- `storyfeed:heal --dry-run`. Use `--pretend`.

## v0.15.0 - 2026-10-09

### Added

- Feed and activity builders can filter each role or any participant by model type using a class, instance, morph alias or list of types, with optional direct-only participation.
- `storyfeed:participants --ancestors --missing --writers-paused` fills never-recorded parent paths without changing recorded ancestry.
- `involving($model, deep: false)` and `involvingDirectly($model)` read only an entity's direct participation, excluding distant relations.
- `Story::verb()` accepts `[StoryClass::class, 'method']` to bind one public action with container method injection.

## v0.14.1 - 2026-10-08

### Fixed

- The participants ancestry upgrade removes duplicate identities in one
  set-based delete while retaining the lowest row id. It safely resumes
  partially applied schema changes and preserves recorded ancestor distances
  when rerun.

## v0.14.0 - 2026-10-08

### Added

- `FeedEntity::parent()` captures nested containers from object, target and
  context so `involving($ancestor)` finds activity beneath them. Actors never
  contribute ancestors. Publish and run the registered participants upgrade
  migration; `storyfeed:participants --ancestors --writers-paused` rebuilds
  history from current parents with `--resume` and `--restart`. Doctor reports
  broken parent chains and self-acting containers missing an object.

### Changed

- `feed_participants` gains an unsigned tinyint `distance` column (0 for an
  activity's own roles, the number of steps for an ancestor), and its unique
  key becomes `(activity_id, entity_type, entity_id)`. The upgrade migration
  removes duplicate identities before replacing the key.

### Fixed

- Doctor normalizes closure headline fingerprints, avoiding false
  `manifest.stale` errors for global helpers after `storyfeed:cache` or optimize.
- Doctor explains how to acknowledge an exact `aggregates.missing` finding
  when custom queries deliberately exclude the group, without hiding other gaps.

## v0.13.0 - 2026-10-08

Breaking changes: replace `->summary()` with `->live()`. Summary calls now throw
an exception naming Live. Live groups one action into bursts rather than
calendar days. App-model reference ids are strings, and verbs cannot contain dots.

### Added

- Persisted Live bursts in `feed_grouping_bursts`. A row grows until a
  15-minute quiet gap or a four-hour ceiling. Configure the defaults with
  `storyfeed.grouping.bursts.within` and `ceiling`, or per type/verb with
  `Story::for('comment')->verb('create')->bursts(within: '5 minutes', ceiling: '1 hour')`.
- Read-path indexes for winner selection and group membership. Publish and run
  `add_read_path_indexes_to_feed_groupings_table` to use them.
- `Party::make()` accepts an optional external `url`. Links follow snapshot
  updates and appear in entity payloads and Activity Streams `url`.
- `Group::headline()` accepts a closure receiving a `GroupSlice`, including its
  true count and sampled members. Closures support `storyfeed:cache`.
- `Story::verb(...)->override()` explicitly replaces supplied story fields.
- Doctor samples named feeds for missing entity links. Exact grammar findings
  can be acknowledged in `storyfeed.doctor.acknowledgments` with a reason.
- Read benchmarks include complete payload construction at 100K activities on
  every push and at 3M in a manual/nightly workflow.

### Changed

- Live groups many people doing one action to one thing before grouping one
  person's action across things in a place. Social grouping tries the shared
  object first, then the shared target, so comments on one document can share
  a row even when each comment is a separate object. The group pins that target.
- Live page selection bounds the combined group-and-solo stream, with indexed
  winner probes and page-local membership reads. Ordering and cursors are unchanged.
- Existing history regroups with
  `php artisan storyfeed:curate --rebuild-bursts --writers-paused` while every
  publisher, queue worker and publishing schedule is paused. The rebuild runs in
  resumable chunks: after an interruption, run it again with `--resume`;
  `--restart` discards progress and replays all history. 100K activities rebuild
  in about two and a half minutes on MariaDB.
- Every app-model reference uses case-sensitive varchar(36) storage. Numeric
  keys, UUIDs and ULIDs use the same schema, independently of Laravel's morph-key
  default. Event snapshots expose every non-null role id, including batch actor
  ids, as a string. Package-owned ids and cached model data retain their types.
- App-reference reads and writes bind ids as strings so MySQL can use identity
  indexes. New model attributes normalize non-null reference ids on assignment.
- Dotted verbs throw `DottedVerb` when declared or published. Dotted story names
  still work. Doctor reports stored dotted verbs; historical rows remain readable.
- `FeedPage` presents each node once and reuses its items across repeated reads.

### Removed

- Summary read mode, its per-person calendar partitions, and phrase/period
  presentation fields. The read modes are Log and Live.
- Obsolete `Storyfeed::grammar()`, `actorlessGrammar()`, `aggregateGrammar()`,
  `icons()`, `glyphIntents()`, `nouns()` and `objectTypes()` authoring setters.
  Declare headlines, icons, nouns, groups and Activity Streams types with `Story`.
- `storyfeed:demo`, its demo kit and `storyfeed.demo.enabled`. Seed application
  demo data instead.
- `storyfeed.morph_key_type` and Doctor's `morph_keys` check.

### Fixed

- Count-one headlines use singular grammar: "commented 1 time", "made 1 approval"
  and "added 1 item".
- Live keeps authored and auto-bundled composites visible when curation is off,
  ignores stale inferred winners and preserves solo activities without repeat rows.
- Curation leaves activities solo when no aggregate or fallback axis applies.
- Doctor role diagnostics support MariaDB's strict SQL grouping and check
  actorless headline tokens against the roles those activities carry.
- Doctor counts tombstoned objects under their former morph alias. Entity HTML
  renders tombstones as escaped text even when the payload retains a URL.
- Batch-lock backfills skip typed actors with null ids.
- Wildcard verb allowlists and denylists use a portable MySQL LIKE escape.

## v0.12.0 — Pictures only when a body asks, and the thread leaves core (2026-10-01)

### Added

- `Storyfeed\Body\Image` (`Storyfeed/Body/Image`): a picture with an optional
  `caption`, `alt`, `width` and `height`. It stores no URL; it names one of the
  entity's `feedMedia()` slots with `withPreview()` (the default), `withImage()`
  or `withIcon()`, resolved when the feed is retrieved.
- Laravel Boost guidelines and a `storyfeed-development` skill ship with the
  package, so `boost:install` picks up Storyfeed guidance.

### Changed

- A body names its media slot itself: `MediaObject::make()->withPreview()` and
  `Image::make()->withPreview()`. Renderers (storyfeed/ui, the docs kit) no
  longer paint an object's picture unless a body asks for it, and never treat
  the entity URL as a picture. The icon/avatar badge is unchanged.

### Removed

- `feedMediaIcon()`, `feedMediaPreview()` and `feedMediaImage()` on
  `InteractsWithFeed`. Name the slot on the body instead (above).
- `FeedThread`, the `thread()` builder/reader/enum helpers, the `thread:`
  recording argument, the top-level payload `thread` key, and automatic AS2
  `replies` serialization. Stored `$thread` and `thread` data stays in `data`
  exactly as written. Core does not upgrade or strip those values, promote
  them to a top-level payload field, or serialize them as AS2 `replies`.
- Domain verbs `Act::Reply`, `Settle`, `Deliver`, `Approve`, and `Sign`.

### Upgrade

Own discussion content as an application body type and register it with your
renderer before upgrading. Use `Excerpt` for a generic quotation. Replace
the five removed Act cases with app-owned verbs and explicit Activity Streams
mappings; stored verb strings are unchanged. Remove `thread:` arguments
(including positional arguments) from recording calls. There are no aliases
or compatibility shims. Upgrade the UI/Filament renderers together with core,
and add an `Image` body to any model whose rows relied on the automatically
painted picture.

## v0.11.0 — Bodies, headlines and a live feed that reads curated (2026-09-30)

Upgrading from v0.10.0: the body slot and its types (`Storyfeed\Body\*`),
`FeedMedia`'s `files` and the `Change` body all arrived on `dev-main` after
v0.10.0, so they are new to you. The renames under "Renamed on dev-main" and the
`Change` removal under "Removed" only affect an app that tracked `dev-main`.

### Added

- Optional `Storyfeed::requireFeedableMorphMap(bool $require = true)` rejects
  unaliased Feedable roles. Disabled by default. Doctor reports missing aliases
  and `storyfeed:cache` (including `optimize`) refuses to cache when either
  this setting or Laravel requires aliases.
- `Storyfeed::feed()->cursorPaginate(15)` returns a `Storyfeed\FeedPaginator`
  implementing Laravel's cursor paginator contract, with request cursor resolution,
  Laravel pagination views through `links()`, and URL/query-string helpers.
  Pagination is forward-only and cursor tokens remain opaque and unchanged.
  JSON retains the feed envelope and adds Laravel's cursor pagination keys;
  `data` and `items` contain the same payload arrays. Iteration yields `FeedItem`s.
  `get()` continues to return the existing `FeedPage`.
- `ActivityContext` for headline closures, with Laravel's `InteractsWithData`
  helpers, `verb()`, immutable `publishedAt()` and a `FeedContext` accessor
  for each role. Normal, anonymous and missing headlines receive the context
  in payloads and Activity Streams serialization. Closures typed `Activity`
  must switch to `ActivityContext`; the raw activity model is not exposed.

- `Storyfeed\Support\FeedItem`, `Headline` and `Entity`: fluent readers over
  the payload, after `Illuminate\Support\Uri`. Iterating a `FeedPage` yields
  `FeedItem`s (`@foreach ($page as $item)`), and `$page->collect()` returns
  them as a Collection. `{{ $item->headline() }}` draws the sentence with entity
  labels as links; `segments()` hands back its parts. The fallback words
  ("Someone", "a removed order", "and 2 more", "5 activities") are lang lines,
  `storyfeed::feed.*`. The payload is unchanged: `items()`, `toArray()` and the
  JSON are the arrays they were, and each reader reads as that array too.


- **Role constraints**, as route constraints: `->whereActor()`,
  `->whereObject()`, `->whereTarget()`, `->whereContext()` and
  `->whereRole('origin', A::class, B::class)` on a verb, a bound class, a
  resource, a group, and the array form (`'where' => ['actor' =>
  User::class]`). Model classes compare by `getMorphClass()`; `'party'` (or
  the Party model) allows a Party. A publish that fills a role with another
  type throws `Storyfeed\Exceptions\StoryRoleMismatch`, naming the verb,
  role, expected and given types; an anonymous actor or an empty role never
  does. They compile into the manifest (`wheres`), show in `storyfeed:list`
  (`--json`, and a Where column with `-v`), and the doctor's
  `role_constraints.violated` warns about stored rows that break one.
- **`Story::resources([Model::class => StoryClass::class, …], $options)`**,
  as `Route::resources()`: several resources in one call, a null class for
  the four lifecycle verbs alone. Options by `Route::resource()`'s names:
  `only`, `except`, `middleware`, `excluded_middleware`, `wheres`.

- **Named stories**, modelled on named routes. `->name('checkout.confirm')`
  names a verb on a line, a bound class's line or inside an action;
  `Story::name('billing.')->group(fn)` prefixes the names inside it, as
  `Route::name()->group()` does, and a verb given no name stays unnamed.
  `Story::resource(Order::class)` names every verb it defines
  `{type}.{verb}` (`order.create`, `order.confirm_payment`): the morph alias
  as stored, singular, so a resource story's name is its key.
  `->names('orders')`, `->names(['ship' => 'order.dispatch'])` and
  `->name('ship', 'order.dispatch')` override it, as on `Route::resource()`.
  Reference a name with `story($name, $object)` or its facade twin
  `Storyfeed::route($name, $object)`; check one with `Story::has($name)`
  (a list checks every one). A recorded activity's `storyName()` and
  `storyIs('order.*')` (`routeIs()`'s twin, with wildcards) look the name up
  from the row's type and verb when read: nothing is stored, so renaming a
  story migrates nothing. At runtime the last of two stories with one name
  wins, as routes do; `storyfeed:cache` refuses the duplicate, naming both
  declarations and their keys, as `route:cache` does, and refuses one key
  given two names. `storyfeed:list` shows a Name column (and `name` in
  `--json`) and filters with `--name=`, as route:list does. A PHPStan rule,
  `Storyfeed\PHPStan\StoryNameRule`, reports a literal name nothing defined
  in `story()`, `Storyfeed::route()` and `Story::has()`, reading the names
  from the application Larastan boots; without one it says nothing.
  `make:story --invokable` prints its binding with the name,
  `->name('order.ship')`.
- **Grouping periods, declared per verb.** `->groupedHourly()`, `->groupedDaily()` (the default), `->groupedWeekly()` and `->groupedMonthly()` on a verb, or `->groupedPer(Period::Week)`, `'groupedPer' => 'week'` in the array form, and a `period(): ?Period` method on a Story class. The period is the value of the Day segment of every axis key, cut in `app.timezone` at publish: `2026-09-23T14`, `2026-09-23`, `2026-W39`, `2026-09`. A verb that declares nothing hashes byte for byte as before. A week is ISO, Monday to Sunday, whatever the locale, with no config key. Resolved on the `type.verb` ladder, so `Story::fallback()->groupedWeekly()` sets it for every verb that says nothing. It compiles into the manifest as a scalar, and `storyfeed:list` shows it in a Period column (`period` in `--json`). A bounded `storyfeed:curate --window` looks back over a weekly or monthly verb's whole period plus a day, for that verb only, and the doctor's `grouping.uncurated` reach agrees.
- **Queued publishing, as Laravel queues a Mailable and a Notification.**
  `PendingActivity` uses `Illuminate\Bus\Queueable` (`onConnection()`,
  `onQueue()`, `delay()`, `afterCommit()`/`beforeCommit()`, `through()`,
  `chain()`), and `->queue()` sits beside `->publish()`:
  `Storyfeed::activity('confirm', $order)->onQueue('feed')->queue()`. It
  rides in a `PublishQueuedActivity` job that carries its models by key,
  never whole, and publishes on the worker through the verb's story
  middleware. `published_at` is stamped at the call, so a delayed publish
  lands when it happened. Snapshots are taken on the worker; `->snapshotNow()`
  takes them at the call. `Storyfeed::as()`, `Storyfeed::context()` and the
  signed-in user go with it, as they do into any job. A model deleted before
  the worker takes it fails the job, as a job's does;
  `->deleteWhenMissingModels()` drops it silently instead. With recording
  off, nothing is queued. `record()` stays synchronous.
- **A verb declares where its queued publishes go**, as a job class's
  `$queue` does: `->onConnection()`, `->onQueue()`, `->delay()`,
  `->afterCommit()`, `->beforeCommit()` and `->deleteWhenMissingModels()`
  on a Verb, a resource action or a bound line
  (`Story::verb('confirm', OrderConfirmed::class)->onQueue('feed')`). The
  call site overrides each. They compile into a new `queue` registry, which
  `storyfeed:cache` keeps.
- **`->afterCommit()` holds a synchronous publish too**, until the
  surrounding transaction commits, as an event that implements
  `ShouldDispatchAfterCommit` does, and drops it on a rollback. Until then
  `publish()` returns the Activity unsaved (`exists` false), and the same
  instance is stored at the commit. Off by default; a verb can declare it.
- **A message class that `implements ShouldQueue` and uses `Queueable` is
  queued by `Storyfeed::publish()`**, which then returns null, as a queued
  notification and a queued mailable are; `Storyfeed::publishNow()`
  publishes it at once. Its toFeedActivity() runs on the worker. Its
  Queueable properties, `$tries`, `$timeout`, `backoff()`, `retryUntil()`,
  `$deleteWhenMissingModels` and `ShouldQueueAfterCommit` apply over the
  line's declaration, and `failed()` is called when the job fails.
  `ShouldBeUnique`, `ShouldBeUniqueUntilProcessing`, `uniqueId()` and
  `uniqueFor` are forwarded the way a queued listener's are (a second
  publish while one is pending is dropped). **Breaking:** `#[DebounceFor]`
  or a `$debounceFor` property on a Story class now throws a `LogicException`
  at the call site, before dispatch, naming the class. Laravel does not
  forward debounce declarations from queued mailables, notifications or
  listeners. Declare `->keepLatest(within: '…')` on the verb instead:
  `ShouldBeUnique` keeps the first pending publish; `keepLatest()` keeps
  the latest row. The base
  `Story` class now uses `SerializesModels`.
- **The fake keeps queued publishes apart**, as `Mail::fake()` does:
  `Storyfeed::assertQueued('confirm', $order)` (or a message class, or a
  callback), `assertNotQueued()`, `assertQueuedCount()`,
  `assertNothingQueued()` and `queued()`. `assertPublished()` suggests
  `assertQueued()` when something was queued.
- **Invokable story classes**, as invokable controllers: one verb's declaration, grown too big for a line in routes/feed.php, in a class that extends nothing and declares `__invoke(Verb $verb)`, returning a Verb, a headline string or the array form, as a resource class's action does. Bind it with the line a message class uses, `Story::for(Order::class)->verb('ship', ShipStory::class)`, or `Story::verb('confirm', ConfirmStory::class)` for every type, which may give `->grouped(Group::byActors()->headline(…))` a headline that names no type. The class's shape tells the two apart, as the router checks for `__invoke`: a `Story` subclass is a message, a public `__invoke` is invokable, and a class that is both or neither fails at the line, naming the two shapes. Call sites never touch it: it publishes by its name, `story('order.ship', $order)` once the line says `->name('order.ship')`, as for any named story. It is stored as `ShipStory@__invoke`, as Laravel stores an invokable controller, so `storyfeed:cache` round-trips it, and `storyfeed:list` shows `ShipStory` in its Action column, as route:list does. `make:story ShipStory --invokable --object=Order` writes one from `stubs/story.invokable.stub`; an invokable class named for a declared verb (`ShipStory`, `ConfirmPaymentStory`) takes that verb, and `--object='*'` prints `Story::verb(…)`. `--invokable` with `--resource` is an error.
- **A `Feedable` subclass deleted through its parent is tombstoned at
  deletion time.** `FeedablePhoto extends Media implements Feedable` is
  deleted as a `Media`, so Eloquent fires the parent's events and never the
  subclass's own; its tombstone used to wait for the next trickle. Core now
  also listens to the parent's `deleted`, `forceDeleted` and `restored`
  events for every such class in the morph map or registered with
  `Storyfeed::feedable()`, walking up to the first Feedable ancestor and
  skipping abstract and framework classes. A parent row counts only when an
  activity names the subclass's alias with its key: one indexed
  `feed_participants` probe per deletion, nothing written otherwise, and no
  listener at all in an app without such a subclass. A subclass with a table
  of its own is ignored. The trickle still sweeps as the safety net. New
  `Feedables::listenThroughParents()`, `nonFeedableParents()` and
  `listensThroughParents()`.
- **`storyfeed:doctor` names a `Feedable` subclass deleted through a
  non-Feedable parent** (`inherited.parent_deletes`, Info): the class, its
  alias, the parents, and whether the parent listener is active or its
  tombstones arrive on the trickle's schedule. It also says that updates are
  not heard through the parent: a subclass updated as its parent keeps its
  snapshot until the trickle runs.

- **`php artisan about` has a Storyfeed section.** It says whether
  `routes/feed.php` is loaded, or cached and skipped at boot; whether
  `storyfeed:cache` has run, and when; how many verbs (declared, and shipped
  defaults), object types, stories and named feeds are registered; whether
  recording is on; whether `storyfeed:curate`, `storyfeed:trickle` and
  `storyfeed:close-batches` are scheduled; and what three cheap doctor checks
  (`tables`, `recording`, `manifest`) report, with a pointer to the full
  `storyfeed:doctor`. It scans no rows and renders with no definitions file,
  no tables and no database. `--json` works as for every other section. New
  `Storyfeed::registeredObjectTypes()`.

- **`->missing(...$roles)` declares which roles an activity is about.** Once
  one of them is a tombstone, the activity is redundant as news (still true as
  history). `Story::verb('turn_into')->missing('object', 'result')`; on a type
  scope, `Story::for(Question::class)->missing()` (the `type.*` rule); in the
  array form, `'missing' => [...]`; on a Story class, a `missing()` method
  returning the list. It REPLACES the default set, and `->missing()` with no
  roles means none. The default, with no call: the object, except for a
  removal verb (AS2 `Delete`, `Remove`, `Undo` or `Reject`, including
  `Storyfeed\Verb` cases), which has none. Compiled through `CompileStories`
  into a new `missing` registry (cached in the manifest, checked by
  `ManifestStale`) and answered by `Support\TombstoneRules` on the
  `type.verb` ladder. `Story::resource()` declares `delete` and `restore` as
  removals.
- **`FeedEntity::tombstone(fn (PendingTombstone $tombstone) => …)`** configures
  what a model's tombstone keeps: `keepLabel()` stores the model's label on it
  (the stories keep naming "Order #1042"), and `forgetActivities()` deletes,
  through `ForceDeleteFromFeed`, the activities where the model fills a role
  their verb is about, **on a hard delete only** (a soft-deleted model
  forgets them when it's force-deleted). Both apply on the model-event path;
  the trickle and `Storyfeed::tombstone()` have no model to ask.
  `ForceDeleteFromFeed::activities($query)` deletes the activities a query
  selects the same chunked way.
- **Two Info doctor checks.** `removals.unclassified` names recorded verbs that
  read like removals (`cancel`, `void_payment`, `trash`, …) but are treated
  as being about their object; `labels.guessed` lists Feedable models labelled
  by guesswork (no `describeFeed()`, `toFeed()`, `guessFeedLabel()` or
  `toFeedUsing()`).

- **`Storyfeed::tombstone(Order::class, $ids)`**, for rows deleted without
  model events, straight after the bulk delete. It skips keys whose row still
  exists, and takes a morph alias for a non-model `Feedable`.

- **`describeFeed()` and `feedMediaUsing()`.** A model describes its snapshot
  with `$this->feedEntity()->label(...)->body(...)` in `describeFeed(): void`,
  and registers its read-time media with
  `static::feedMediaUsing(fn ($context, $media) => ...)` in `booted()` (a URL
  string, the `$media`, or null). Neither needs a `FeedEntity`, `FeedContext`
  or `FeedMedia` import. A hand-written `toFeed()` or `feedMedia()` still wins.

- **`Storyfeed::guessFeedLabelsUsing(fn (Model $model) => ...)`** sets the
  label guess app-wide; returning null falls through to the ladder. A model
  overriding `guessFeedLabel()` isn't asked.

- **`Storyfeed::feedable(Media::class)->toFeedUsing(...)->feedMediaUsing(...)`**
  makes a model you don't own Feedable from a service provider. Core treats it
  as `Feedable` everywhere, its saves refresh its snapshot, and its `deleted`
  and `forceDeleted` events reach the feed. Registration is by exact class; a
  class that already implements `Feedable` can't be registered.

- **`routes/feed.php`, the definitions file.** `Story::` definitions live
  there the way routes live in `routes/web.php`. The package loads it after
  every provider has booted (the `routes/channels.php` timing), so the morph
  map is in place. `storyfeed.definitions` points elsewhere, or `false` turns
  it off.

- **`php artisan storyfeed:install`** publishes the config and migrations,
  creates `routes/feed.php` from a stub (the Quickstart's example, commented
  out) and offers to migrate. It never overwrites an existing
  `routes/feed.php`. The stub alone publishes with
  `vendor:publish --tag=storyfeed-definitions`.

- **`storyfeed:cache` caches `routes/feed.php` the way `route:cache` caches
  route files.** Once cached, the file isn't loaded at boot. Closure headlines
  are serialised as closure routes are, and one that can't be fails the
  command naming its `file:line`. The file may hold definitions only: a
  `Storyfeed::grammar()` (or any hand-written registry) call in it makes the
  command fail, since it would stop running once cached. `manifest.stale`
  compares against the file as it is now. New dependency:
  `laravel/serializable-closure` (already installed with the framework).

- **`php artisan storyfeed:list`**: every definition, `route:list`-style, with
  its headline, anonymous headline, icon, intent, group headlines and source
  `file:line`. `--type=` (alias or class), `--verb=`, `--json`.

- **`Story::resource(Order::class)`** defines `create`, `update`, `delete` and
  `restore` in one line (`:actor created :object`, `:object was created`, an
  icon each), narrowed with `->only()` / `->except()`, with `->noun()` for the
  type's noun, which is how a group of them reads.

- **Doctor: `grammar.unrecorded`** (Info), a type-and-verb pair defined but
  never recorded while its verb is recorded on other types, naming the line.
  `verbs.dead` names the line that defined the verb.

- **`Storyfeed\Body\Component`, the eighth body type**, stored as
  `Storyfeed/Body/Component`: an app's own frontend component by `name`
  (verbatim) with its `props`.
  `Component::make()->name('Common/ScoreCard')->props([...])`.

- **The `Story` facade: define headlines the way routes are defined.**
  `Storyfeed\Facades\Story` (→ `StoryManager`) registers `StoryDefinition`s
  on call, which compile beside Story classes into the same registries:
  `Story::for(Order::class)->group(fn () => Story::verb('place')->headline(…))`,
  `Story::for(Order::class)->verb('place')->…`, a chained
  `->verb('place', fn (StoryDefinition $verb) => …)`, `Story::verb('place')`
  for `*.place`, and `Story::fallback()` / `Story::for(X)->fallback()` for
  `*.*` / `x.*`. `for()` takes a model class (resolved through the morph map),
  an alias, or a list. `Storyfeed::` stays the facade for recording and
  reading.

- **`StoryDefinition` covers every headline registry.** New:
  `anonymousHeadline()`, `noun()`, `activityStreamsType()` (the object type's
  AS2 type; `type()` stays the verb's activity type), `grouped()` taking
  `Group` objects or a closure over the new `GroupBuilder`
  (`fn ($group) => $group->repeat(…)->actors(…)->axis('scene', …)`), and
  `Conditionable`. `headline()` takes a template, a closure or a
  `FeedHeadline`. The array form accepts `anonymousHeadline`, `noun` and
  `activityStreamsType` keys.

- **Optional segments in headline templates:**
  `':actor placed :object[ with :target]'`. A bracketed segment is dropped when
  a role it names is empty, and core resolves it, so `headline_template` never
  contains a bracket and renderers need no change.

- **`FeedHeadline::trans('feed.order_placed')`**, a headline translated when
  the feed is read, in the reader's locale. Usable in `headline()` and every
  grammar registry, and cacheable by `storyfeed:cache`.

- **`FeedContext::routeKey()`: the model's `getRouteKey()`, recorded when the
  snapshot is written**, the way the label is. A resolver can write
  `route('menu.show', $context->routeKey())` for a slug- or UUID-routed model
  with no query and nothing added to `data`. When the route key is the primary
  key, it equals `key()`.

  **UPGRADING TAKES ONE STEP AND THE APP WILL NOT RUN WITHOUT IT:**

      php artisan vendor:publish --tag=storyfeed-migrations
      php artisan migrate

  `feed_snapshots` gains a nullable `meta` JSON column
  (`add_meta_to_feed_snapshots_table`). Every snapshot write sets it, so
  without it every publish fails on an undefined column;
  `storyfeed:doctor --only=columns` names it. `meta` holds the package's
  snapshot extras that are never queried or indexed; the app's values stay in
  `data`, and `data()` never returns `meta`. Rows written before it fall back
  to `key()` until they are written again, by the next save or by
  `storyfeed:trickle`.

- **`FeedContext::data()` reads dot paths**, as `$request->input()` and
  `config()` do: `$context->data('photo.width')`. A key that itself contains a
  dot is found first. `data()` with no argument still returns the whole array.
  One edge moves with it: a key stored with a null value now returns null, not
  the default, as it does in `config()`.

- **`php artisan optimize` now compiles recent snapshots.** `toFeed()` output is
  cached, so changing that method changes what NEW snapshots store and leaves
  every row already written saying what it said before. A consumer edits,
  deploys, looks, and sees nothing change — with no error, no warning and no
  line in the deploy telling them why. It cost two sessions an hour of
  stylesheet forensics, and the owner, who wrote the machinery, waited for a fix
  that had already shipped.

  So a deploy compiles them, the way a deploy compiles assets. `storyfeed:rebuild
  --recent=N` is bounded by **activities scanned rather than entities found** —
  "the last thousand activities" is a number an operator can reason about, and
  the entities behind it are however many they are. It runs newest-first, and so does the
  trickle now: a deploy fixes what somebody is about to look at, and the tail
  continues from where it stopped in the same direction. On a feed with ten
  years of stories in it, the other order repairs 2016 while today stays wrong.

  **The majority case is a no-op** — most deploys change no `toFeed()`, nothing
  is rewritten, and nothing is printed. When it does speak there is a reason.
  And it does not promise what it cannot keep: "older ones follow with the
  trickle" is only printed when a trickle pass has actually run, because for an
  app that never wired the scheduler that sentence would be false at the one
  moment it would be believed.

  It declines quietly when there is no database. `optimize` is routinely run on
  a build machine that has the code and not the connection, and a deploy broken
  by a cache warmer is a worse bug than a stale snapshot.

- **`MorphResolver::feedables()`** — resolve many keys of one alias in a single
  query. The singular form is a `find()` per entity, which is right for one and
  three hundred round trips inside a deploy step.

### Changed

- Coverage, doctor and exception messages say "headline" and "group headline"
  where they said "grammar" and "aggregate": single-activity failures now read
  "Storyfeed headline coverage is incomplete", a missing group entry reads
  `actors.upload (no group headline)`, and doctor reads "No headline resolves
  for …" / "No group headline resolves for …". `storyfeed:verbs` and
  `storyfeed:stories` label their columns `Headline` and `Group headlines`.
  Method, config and finding names (`grammar.missing`, `aggregates.missing`)
  are unchanged.
- **Read modes re-cut: `live` is today's feed, `summary` is the digest.**
  `->live()` now reads what `->summary()` used to (each activity under its
  curated winning axis) and is the default (`grouping.default => 'live'`).
  An unconfigured app sees no change. **Breaking:** `->summary()` is now the
  digest — one row per person per calendar day, across verbs, with people
  whose whole day was one identical activity sharing a crowd row, at most
  three phrases per row (`grouping.summary.phrases`) and actorless
  activities left solo. `->summary(Period::Week)` (or `'week'`) picks another
  calendar period. Call `->live()` wherever you meant the old `summary()`,
  and set `grouping.default` to `'live'` if you pinned `'summary'`. The
  repeats-only `live` is retired as a mode: set `grouping.curate => false`
  to read repeats only. A configured `'grouped'` mode now says so; `'curated'`
  now points at `live`. With `grouping.curate => false`, the read also ignores
  winners stamped by earlier curation runs. With curation on, activities with
  no stamped winner fall back to repeat, so reading does not require a full
  winner backfill.

- **Four partition axes, `summary.hour|day|week|month`**, registered by
  default and hashed at publish (`aa!:aid!:d`, the period fixed per axis, not
  the verb's). Never curated (`Axis::partition()`,
  `Storyfeed::uncuratedBuckets()`). Existing activities read solo in the
  digest until `storyfeed:curate --rehash` writes their rows. A composite
  parent gets its partition rows; its members stay told by it. A fresh
  publish now writes all of its grouping rows in one insert.

- **Payload (additive, plus one change):** a digest row is `kind: "group"`
  with `axis: "summary"`, new keys `period`, `phrases` (per-verb parts in the
  order each verb first occurred, each with its own `headline_template`,
  `headline`, `glyph`, `glyph_intent`, `sample` and `distinct`) and
  `phrases_truncated`. "And N more" counts activities: `count` less the
  phrases' counts. **Breaking:** `verb`, `glyph` and `glyph_intent` are null
  on a row that spans verbs.

- **Phrase grammar:** `Group::summary()->headline('went on :count rides')` /
  `GroupBuilder::summary()`, keyed `summary.{verb}` by exact key only (no
  `*.verb` wildcard: a phrase starts at the verb). `summary.*` is the row's
  own sentence when an app wants one. Unregistered phrases are null, and the
  renderer names the verb by its label.

- **Story group attributes chain onto one `PendingGroup`**, as a
  RouteRegistrar's do. `Story::for()`, `Story::middleware()`,
  `Story::withoutMiddleware()` (new), `Story::as()` / `Story::name()` and the
  role constraints each start one, the rest chain in any order, and
  `->group(fn)` applies them: `Story::for(Order::class)->middleware('audit')
  ->as('billing.')->group(fn () => …)`. Nested groups merge as
  `RouteGroup::merge()` does: names concatenate, middleware and exclusions
  append, and an inner role constraint replaces the outer one for its role.
  Without `group()` the chain defines directly
  (`Story::middleware('audit')->resource(Invoice::class)`). Every existing
  entry point keeps working. **Breaking:** the classes `Stories\TypeScope`,
  `Stories\NameScope` and `Stories\MiddlewareScope` are removed; type-hint
  a group closure's argument as `Stories\PendingGroup`. The internal
  `Registrar::scoped()`, `withNamePrefix()` and `withMiddleware()` are
  replaced by `Registrar::group()`.

- **Breaking:** `Storyfeed::as()` is now `Storyfeed::actor()` (callback scope
  or single-activity builder); the HTTP middleware alias `storyfeed.as` is
  now `storyfeed.actor`. The old method and middleware alias are removed.
- `Story::as('billing.')->group(...)` is the canonical story-name prefix,
  matching Laravel's route registrar; `Story::name()` remains its alias.
  Both forms chain and nest. Individual declarations keep `->name()`.

- `Storyfeed::record(actor: $actor, anonymous: true)` now throws a
  `LogicException` instead of silently discarding the actor. Omit `actor:`
  for an anonymous activity. Sequential builder calls keep last-call-wins.
- **`story()` takes a story's name, never a verb**, as `route()` takes a
  route's name and never its URI: `story('order.ship', $order)`. A name
  nothing defined throws `Storyfeed\Exceptions\StoryNotFound` (`Story
  [order.shp] not defined.`), always, whatever `storyfeed.verbs.strict`
  says, and an object of another type than the name's key throws
  `StoryObjectMismatch`. `story('ship', $order)` on an unnamed verb now
  throws: name the verb (`->name('order.ship')`; `Story::resource()` names
  its verbs by itself), or record it by its verb with
  `Storyfeed::activity('ship', $order)` or `Act::Ship->of($order)`. It takes
  a string-backed enum case's value as a name, as `route()` does.
- **`Story::for(X)->verb('ship', ShipStory::class)` returns the binding**
  (`BoundStory`), as `Story::verb('ship', ShipStory::class)` does, so it
  can be named: `->name('order.ship')`. It used to return the scope; chain
  a further verb with a new `Story::for(X)` line instead.
- `UnknownStory::boundToMessage()` takes the story's name rather than a
  verb, and its message names the story.

- **Story middleware.** A publish goes through its verb's middleware, an
  `Illuminate\Pipeline` around `publish()`, registered and attached under the
  router's names: `Story::aliasMiddleware()`, `Story::middlewareGroup()`,
  `->middleware('alias:args')` and `->withoutMiddleware()` on a verb,
  `Story::middleware([...])->group(fn)` in routes/feed.php, and a
  `middleware(): array` method on a Story class, as on a job. A middleware
  gets the PendingActivity and `$next`; code after `$next()` sees the stored
  Activity. What runs is the `default` group, then the most specific
  declaration on the `type.verb` ladder, minus its exclusions, with identical
  strings once. Aliases and groups resolve at each publish, as the router's
  do, so register them in a service provider, not routes/feed.php.
  `storyfeed:list` shows the resolved middleware (`--json`, or the table
  with `-v`, as route:list), and `storyfeed:cache` compiles the names, with
  closures serialised as closure headlines are. The fake runs the same
  pipeline. A middleware that returns without calling `$next` publishes
  nothing: `publish()` returns what it returned, and null becomes the unsaved
  Activity that recording-off gives, as the router turns null into an empty
  response. `PendingActivity` gains `hasActor()`, `isAnonymous()` and
  `has($role)` for middleware to read.
- **Who acted is decided in four steps:** the call site, then a scope
  (`Storyfeed::as()`, `Storyfeed::context()`), then middleware, then the
  defaults (the verb's `->actor()`, the resolver, the signed-in user,
  `parties.fallback`). A middleware that sets a default actor should check
  `hasActor()`, which is true after `->anonymously()`.
- **Batching is the `batch` middleware**, which the package registers and
  puts in the `default` group, so nothing changes unless a verb says so.
  `->batched(within: '5 minutes')` gives a verb its own window,
  `->batched()` makes sure it batches, and `->unbatched()` keeps it out:
  `Story::for(Project::class)->verb('create')->unbatched()`. The last of
  those two wins. `batch:5 minutes` and `batch:5` (minutes) also work as
  middleware strings. `Actions\AssignToBatch` is no longer called from
  `PendingActivity`; it runs from the middleware, after the row is stored, in
  a transaction of its own, and takes the window as a second argument.
  `Story::verb('x', X::class)` now returns the binding (`BoundStory`), not
  null, so a bound line takes middleware and the shortcuts too.
- **Schema: `feed_batches.closes_at`.** Publish
  `add_closes_at_to_feed_batches_table` and migrate. A batch is a sitting;
  each batched activity moves `closes_at` to its own `published_at` plus its
  verb's window, never backwards, and the next one joins if it was published
  before then. An unbatched activity doesn't join, extend or close a
  sitting. `storyfeed:close-batches` and the lazy close use `closes_at`, and
  `--quiet-minutes` still closes by last seen plus the minutes. The migration
  backfills open batches with last seen plus `grouping.batch.quiet_minutes`,
  and a batch it missed closes as it always did.

- `Storyfeed::record()` accepts `change:` facts and `anonymous: true`. Anonymous
  activities retain a null actor even with an explicit actor, an actor scope,
  a signed-in user, or a system fallback. Recording remains synchronous.
- `Storyfeed::context($modelOrParty, $callback)` scopes the context role,
  including jobs dispatched inside it. Without a callback it seeds a builder.
  Explicit context wins over the innermost scope; there is no default context.
  Queue payloads carry only morph alias/key or party name/key, never models.
  Routes can use `storyfeed.context:routeParam` after model binding and
  `storyfeed.as:PartyName` through the existing declared-party gate.
- **Replacement is declared on the verb, as `->keepLatest()`.** Only the
  latest of a verb's activities about one thing stays in the feed:
  `Story::for(MenuItem::class)->verb('reprice')->keepLatest()`. `per:` names
  the roles the key is made of (`keepLatest(per: ['object', 'actor'])`, one
  row per person per draft); leave it out to key on the object. `within:`
  limits it to rows published that close to the new one
  (`keepLatest(within: '10 minutes')` coalesces a burst and keeps the day).
  The most specific declaration on the `type.verb` ladder wins. A Story class
  says it with a `keepLatest()` method returning `true` or those named
  arguments, and the array form with `'keepLatest' => true`. It follows
  `ShouldBeUnique`, which lives on the job and never on the dispatch; the two
  differ in what they keep: `ShouldBeUnique` keeps the first pending job,
  `keepLatest()` keeps the latest stored row. `storyfeed:cache` compiles it
  and `storyfeed:list` gains a Keep latest column.
- **The latest `published_at` wins, whatever order rows arrive in.** It used
  to be the last write. A backdated publish older than a live row on its key
  is now stored already superseded: soft-deleted at birth, never grouped or
  announced, so the feed is unchanged and a backfill can replay in any
  order. Under `keep_latest.delete = 'force'` it is not written at all. An
  unknown actor is nobody in particular, so a key naming `actor` never
  matches an anonymous row.
- **The doctor checks it.** `keep_latest.split` (Warning) names a verb that
  keeps the latest but has keys with superseded rows and more than one live
  row, so it was published both ways. `keep_latest.undeclared` (Info) names
  superseded rows on a verb with no declaration, and `--stubs` prints the
  line to add.
- **`storyfeed.replace` is renamed `storyfeed.keep_latest`**, with the same
  `delete` option (`'soft'` or `'force'`). Rename the key in a published
  config.

- **Breaking: a one-verb Story class is now a message**, constructed with
  its data and published, as a Notification is:
  `Storyfeed::publish(new OrderConfirmed($order))`. The class implements
  `toFeedActivity(): ?PendingActivity`, the same hook as a `PublishesToFeed`
  event, and starts it with `$this->activity($object)`, which knows the
  class's verb. Null publishes nothing. `Storyfeed::publish()` and
  `Storyfeed::publishNow()` both publish now and return `?Activity`;
  `publish()` is where queued messages will be dispatched. Presentation
  (`headline()`, `icon()`, `groups()`, …) still compiles at boot, from an
  instance made without the constructor, so it must not read what the
  constructor sets; one that does fails the compile, naming the class.
  `make:story` writes the new shape. Removed, with their replacements:
  - `OrderConfirmed::of($order)`, `::publish()`, `::record()`,
    `::anonymous()`, `::objects()`: construct the class and
    `Storyfeed::publish()` it; the roles go in its `toFeedActivity()`.
  - `OrderConfirmed::verb()`: `$this->activity()` inside the class.
  - `PendingActivity::of(OrderConfirmed::class)`: construct the class and
    call `toFeedActivity()`, or `PendingActivity::inline($verb)`.
- **Breaking: `story($verb)` refuses a verb bound to a message class**, naming
  the class to construct, so its `toFeedActivity()` is never skipped.
  `Storyfeed::activity($verb)` still builds any verb.
- **Breaking: `Storyfeed::stories([...])` is removed.** routes/feed.php is the
  one place stories register: bind a message class with
  `Story::for(Order::class)->verb('confirm', OrderConfirmed::class)`, and write
  a `'type.verb' => [...]` array as a line,
  `Story::for(Order::class)->verb('confirm')->headline(…)`. `Verb::fromArray()`
  goes with it.
  `Verb::fromArray()` goes with it.
- **Story classes: one class per type, one method per verb.**
  `Story::resource(Order::class, OrderStory::class)` binds a plain class that
  extends nothing. Every public method is a verb, named as stored once
  snake-cased (`confirmPayment()` records `confirm_payment`), and declares a
  return type of `Stories\Verb`, `string` (the headline) or `array` (the array
  form). Anything else fails when stories compile, naming the method, so keep
  helpers protected or private. The conventional four (create, update,
  delete, restore) keep their defaults unless the class has a method for
  one, which replaces it whole. `only()` / `except()` name verbs as stored.
  An action runs once, when stories compile, with a blank request. An action
  that takes `Illuminate\Http\Request` also runs at each publish, and only its
  `->actor()` is used there. In strict mode (`grammar.strict`), an action
  whose headline or other compiled part varies with the request throws at the
  publish that shows it. Elsewhere the compiled definition wins, and the
  drift is reported once. A job dispatched during a request carries what
  each such action chose as its actor (a party name, or a model's alias and
  key; never the request), so a queued publish gets the actor the request
  would have. Every one of them runs at the first dispatch in a request,
  since which verbs a job will publish can't be known, and once per request
  however many jobs follow. One that throws there never fails the dispatch:
  the doctor names it (`actions.carry_failed`). It also warns about an action
  that reads `request()` without taking `Request` (`actions.request_helper`),
  which runs only when stories compile. The manifest stores `type.verb → Class@method`, and
  `storyfeed:list` gains an Action column. `make:story OrderStory --resource
  --model=Order` writes the class and prints the binding line; it never edits
  `routes/feed.php`. Re-run `storyfeed:cache` after adding a method.
- **A verb can name its actor**: `->actor('Stripe')`, or a model from the
  request in an action. It ranks below the call site and `Storyfeed::as()`,
  and above the signed-in user and `parties.fallback`.
- **`Storyfeed::parties(['Stripe', 'Paddle'])` declares the names an actor may
  take**, for a verb's `->actor()` and `Storyfeed::as()`. Once any are
  declared, an undeclared name throws in local and testing
  (`storyfeed.parties.strict`). In production it is ignored: the activity
  keeps the actor it would otherwise have had, and `storyfeed:doctor` names
  it (`parties.ignored`). Never declared, nothing is guarded, so existing apps
  are unaffected; the doctor adds an Info line when parties are in use and
  none are declared.
- **A verb says what its activity reads as once redundant**:
  `->missingHeadline(':actor placed an order that is no longer available')`.
  Activity nodes gain two **additive** keys, `missing_headline_template` and
  `missing_headline`, filled only when `redundant` is true and the verb
  declares one, null otherwise. `headline_template` never swaps.
- **Breaking: `PendingTombstone::forgetActivities()` is now
  `->forgetWhenMissing()` on the verb.** It was never about one entity, so it
  now applies on every path that makes a tombstone permanent: the model's
  force delete, `Storyfeed::tombstone()` after a bulk delete, and the trickle.
  Before, only the model event honoured it. Move
  `->tombstone(fn ($t) => $t->forgetActivities())` to
  `Story::for(Order::class)->fallback()->forgetWhenMissing()`, or put it on the
  verbs that should forget. `keepLabel()` stays on the entity.
- **The verb enum is `Act`, and the story subsystem moves into
  `Storyfeed\Stories\`.** Names only; nothing behaves differently.
  `Storyfeed\Verb` → `Storyfeed\Act` (`Act::Create` still stores `create`, so
  nothing in any table changes). `Storyfeed\StoryDefinition` →
  `Storyfeed\Stories\Verb`. `Storyfeed\Story` → `Storyfeed\Stories\Story`.
  `Storyfeed\StoryManager` → `Storyfeed\Stories\Registrar`, the class behind
  the `Story` facade. `Storyfeed\TypeScope` → `Storyfeed\Stories\TypeScope`.
  `Storyfeed\PendingResource` → `Storyfeed\Stories\PendingResource`.
  `Storyfeed\Support\DefinitionsFile` → `Storyfeed\Stories\DefinitionsFile`.
  `Storyfeed\Actions\CompileStories` → `Storyfeed\Stories\CompileStories`.
  `Storyfeed\Support\StoryManifest` → `Storyfeed\Stories\StoryManifest`.
  `Facades\Story`, `Contracts\FeedVerb` and `FeedDefinition` keep their names.
  Update your imports, then re-run `storyfeed:cache` if you use it, the same
  way you re-run `route:cache` after a deploy.
- **Deleting a model no longer deletes its activities.** A `Feedable`'s
  `deleted` event now leaves an entity tombstone, a `Storyfeed\Models\FeedTombstone`
  row (alias `storyfeed.tombstone`, resolved whatever the app's morph map
  says), and repoints every reference to the model onto it: all seven role
  columns, their `cached_*_id` pointers and the `feed_participants` rows, with
  groupings rewritten, clusters re-settled and `sync_token` bumped. The
  model's own snapshot is deleted, so its label doesn't outlive it. The
  tombstone renders with `label: null`. `restored` reverses all of it (new
  `Actions\RestoreToFeed`, heard for trait models and `Storyfeed::feedable()`
  registrations alike). `forceDeleted` no longer deletes activities either: it
  makes the tombstone permanent (`restorable = false`). `deleteFromFeed()` and
  `forceDeleteFromFeed()` still delete activities, but only when called.
  Activities the old cascade already soft-deleted stay deleted. The three hooks
  are muted with recording, like the `saved` hook. **Publish and run the new
  `create_feed_tombstones_table` migration**; until it runs, deletes go unheard
  and `storyfeed:doctor` reports the missing table.
- **The trickle finds deletions no event reported.** A role whose model is gone
  (a bulk `delete()`, raw SQL, a database cascade) now gets a tombstone marked
  `approximate` instead of being counted as `unresolved`, and a restorable
  tombstone whose model is back (a bulk `restore()`) is restored. It sweeps the
  snapshots `limit` rows per run from a cursor in `feed_meta`. `unresolved`,
  and `--prune`, now cover only roles whose class no longer resolves (or
  isn't `Feedable`). Its result, and `MaintenanceHistory`'s trickle record,
  gain `tombstoned` and `restored`.
- **A tombstone is its own state in the payload.** Every entity gains
  `tombstone`: null, or `{formerType, deleted, approximate, removedBy}` for a
  `storyfeed.tombstone` entity (`formerType` is the deleted model's alias;
  `deleted` is null or ISO; `approximate` when the trickle found it;
  `removedBy` is reserved, always null for now). Degraded (`label: null`,
  `tombstone: null`) and anonymous (a null role) are unchanged. Every activity
  node gains `tombstoned` (the roles holding a tombstone) and `redundant`
  (one of them is constitutive for the verb). Group nodes gain the same two for
  the whole group plus `distinct_tombstoned`, keyed as `distinct`. Group
  samples list live entities before tombstoned ones. A tombstoned object's
  former alias is what the headline, glyph and intent ladders are asked, so
  `order.place` keeps its sentence after the order is gone.
- **`Support\TombstoneRules`** (a container singleton) answers which roles are
  constitutive for an object type and verb: an explicit rule on the
  `type.verb` ladder (`set()`), else `[]` for a removal verb (AS2 `Delete`,
  `Remove`, `Undo` or `Reject`, the registered type first and a
  `Storyfeed\Verb` case of the same name second), else `['object']`.
- **The AS2 serializer emits `Tombstone`** for a tombstoned entity, with
  `formerType` (the deleted model's AS2 type) and `deleted`; a tombstoned actor
  is typed `[<its type>, "Tombstone"]` (FEP-e965). `Property` gains
  `FormerType` and `Deleted`. `FeedTombstone` gains `formerType()`,
  `deletedAt()`, `isApproximate()` and `toPayload()`.
- **`WriteGroupings::many()` and `CurateCluster::repairMany()`** do for many
  activities or clusters what `__invoke()` and `repair()` do for one, in a
  handful of queries. A tombstone on an entity with 5,000 activities takes
  about 1,460 queries.

- **`InteractsWithFeed` answers the whole `Feedable` contract.** A model with
  `use InteractsWithFeed` and no feed code is valid: its label is guessed
  (`guessFeedLabel()`: a `name` or `title` attribute, then the registered noun
  and the key, "Dish #42", then the class name and the key, "Menu Item #42"),
  and it isn't a link. The trait's `newFeedActivityQuery()` is gone; the delete
  paths live in `Actions\DeleteFromFeed` and `Actions\ForceDeleteFromFeed`,
  which `deleteFromFeed()` and `forceDeleteFromFeed()` call. `SnapshotEntity`
  takes any `Model` (a `Feedable` or a registered class).

- **`FeedEntity`, the body types, `FeedMedia`, `FeedImage`, `FeedLink` and
  `FeedResource` are fluent.** Every `make()` can be called empty, and every
  argument it takes has a method of the same name:
  `FeedEntity::make()->label("Order #1042")->body(Excerpt::make()->text($note))`.
  Named arguments keep working and produce the same payload. Setters change the
  object and return it; `FeedEntity`, `FeedImage`, `FeedLink` and `FeedResource`
  are no longer `readonly`. Lists append (`body()`, `attachments()`,
  `ItemList::items()`, `Change::field()`) and maps merge as `View::with()` does
  (`data()`, `props()`, `attributes()`, `KeyValue::items()`): an array merges
  and a key with a value sets one. All of them use `Conditionable`.

- **A missing required value is caught when the object is used, not built.**
  `FeedLink` without a label, `FeedImage` without a src, `FeedResource` without
  an href, `Excerpt` without text, `Prose` without content and `Component`
  without a name throw `Exceptions\IncompleteFeedValue` when serialised or
  read, naming the method to call. `Excerpt::make(null)` and `Prose::make(null)`
  now count as no text given (they used to store `''`); `->text(null)` still
  stores `''`.

- **`FeedBody::name()` is now `bodyType()`**, so `File` and `Component` can
  have a fluent `name()`. Breaking and not aliased: a custom body type must
  rename the method, and a renderer registry calling `$body::name()` must call
  `$body::bodyType()`.

- **`FeedMedia::attachments()` and `MediaObject`'s fluent `attachments()`
  append** instead of replacing. `MediaObject::withAttachments()` still
  replaces, and `withIcon()`/`withPreview()`/`withImage()` stay; all of them now
  change the object rather than returning a copy.

- **`FeedMedia::modal()` is the fluent setter**, `->modal(bool $modal = true)`.
  The static `FeedMedia::modal($url, $label)` constructor is gone; write
  `FeedMedia::make($url)->modal()`.

- **`FeedMedia::body()` appends a body; the resolved list is the `body`
  property.** Read `$media->body` where you called `$media->body()`.

- **`KeyValue::missing($value, $word)` is now `KeyValue::missingAs()`**, because
  `->missing($word)` sets the body's default word for every row.

- **Actorless headlines are keyed on the type → verb ladder.**
  `Storyfeed::actorlessGrammar()` keys are now `type.verb` patterns with the
  usual wildcards, resolved `order.confirm → order.* → *.confirm → *.*`. A key
  with no dot means `*.verb`, so existing entries keep working.
  `actorlessTemplate()` takes `(?string $type, string $verb)`. The doctor's
  `actorless.missing` finding names the `type.verb` pair. The AS2 `summary`
  now uses the actorless headline for an actorless row, as the payload does.

- **`storyfeed:doctor --stubs` prints `routes/feed.php` definitions**
  (`Story::for(Order::class)->verb('place')->headline('TODO …');`, with their
  `use` lines). `--stubs --arrays` prints the registry arrays as before. The
  JSON report adds each fix's `definition`.

- **A group headline inside `Story::for(…)` is keyed per type**
  (`repeat.order.place`), which the read path already tries first. On an axis
  that doesn't pin the object type (`actors`, `targets`) it throws, pointing at
  `Story::verb(…)->grouped()`; so does one on `Story::for(…)->fallback()`.
  Story classes, `StoryDefinition::make()`/`for()` and unscoped verbs keep
  `axis.verb`.

- **A closure headline may return a template.** A closure in `grammar()`,
  `actorlessGrammar()` or a definition's `headline()` whose result names a role
  token (`:actor`, `:object`, …) now fills `headline_template`, so its names
  stay links; a result without one is finished text in `headline`, as before.
  Aggregate closures are unchanged.

- **Every compiled registry entry is claimed.** Two definitions that set the
  same icon, intent, noun, actorless headline or AS2 object type now fail to
  compile, as two headlines already did. The error names both sources:
  `[order.place] is defined twice: routes/feed.php:14 and routes/feed.php:31`.
  Ad-hoc definitions (`StoryDefinition::make()`/`for()`) default their source
  to the calling `file:line` (was `ad-hoc [key]`).

- **A page never comes back empty mid-feed.** When every activity on a page
  was deleted between selecting it and hydrating it (a trickle prune racing a
  read), `get()` used to return `items: []` with a live `next_cursor`, and
  every client had to loop. It now follows its own cursor and reads again, up
  to five times, and returns the first page with items. An empty `items` now
  means the end of the feed; only a pruning burst that empties all six reads
  still returns an empty page, and its cursor resumes where the burst stopped.
  Affects `live()` and `summary()`; `log()` reads in one query and never
  dropped. A client-side hop loop is now redundant and can go.

- **`FeedContext::id()` is now `key()`**, matching Eloquent's `getKey()` the
  way `type()` and `label()` match theirs. The constructor's `id:` argument is
  now `key:`. Breaking and not aliased: a resolver calling `$context->id()`
  fails with an undefined method.

- **A group node's `exemplars` is now `sample`.** The key holds the same
  per-role lists (`actors`, `objects`, …) as before. The config key follows:
  `grouping.exemplar_limits` is now `grouping.sample_limits`. Both renames are
  breaking and neither is aliased; a renderer reading `exemplars` gets nothing,
  and a published config still carrying `exemplar_limits` falls back to three.

- **The doctor's `body` check says "body type", not "form".** The census
  finding's code is now `body.type` (was `body.form`), and its subject key is
  `body_type` (was `form`), in `--json` output and on the `Finding` object.
  Breaking and not aliased: anything matching `body.form` or reading
  `subject.form` finds nothing.

- **An activity's body is a slot, and the vocabulary is `Storyfeed\Body\*`.**
  A body used to hide inside `data` at a key the app chose; it now goes in
  `body`, which core owns and still never reads.

  **UPGRADING TAKES ONE STEP AND THE APP WILL NOT RUN WITHOUT IT:**

      php artisan vendor:publish --tag=storyfeed-migrations
      php artisan migrate

  `feed_snapshots` gains a nullable `body` column. Without it every publish
  fails on an undefined column, and `storyfeed:doctor --only=columns` now
  names it rather than leaving you to read the SQL error.

  **CHECK THE STAMP IF YOUR APP HAS DATA MIGRATIONS THAT WRITE SNAPSHOTS.**
  `vendor:publish` stamps a published migration with the time you ran it, so
  it lands after everything already in your app. A data migration that writes
  a Party or seeds a feed then runs BEFORE the column exists, and a
  from-scratch `migrate` fails — on a fresh CI database as readily as locally,
  while an existing database upgrades fine and hides it. Rename the published
  file to a stamp earlier than any migration that touches `feed_snapshots`.
  Nothing in the package can do this for you: only the app knows its own
  timeline.

  The renames, all of them breaking and none aliased:

  | Was | Now |
  |---|---|
  | `Storyfeed\Detail\*` | `Storyfeed\Body\*` |
  | `Contracts\FeedDetail` | `Contracts\FeedBody` |
  | `$detail` reserved key | `$body` |
  | `Detail\Fields` | `Body\KeyValue` |
  | `Fields::mono()` | `KeyValue::verbatim()` |
  | a pair's `label`, a form's `rows` | `key`, `items` |
  | `Detail\Markdown` | `Body\Prose` — `Prose::markdown()` is the old behaviour |
  | doctor check `details` | `body` |

  `Body\ItemList` is new: several things, each a string or a `FeedLink`.
  `Prose` carries its encoding in `mediaType` instead of in its class name,
  with `verbatim()` and `code()` for text reproduced exactly.

  On the node, every entity gains a nullable `body` — the additive
  nullable-sibling shape this contract already uses for `media`, `thread` and
  `change`.


- **The six detail forms moved from `storyfeed/ui` into core**, as
  `Storyfeed\Detail\{Change, Excerpt, Fields, File, Markdown, MediaObject}`, and
  their names gained a segment: `Storyfeed/Change` is now
  `Storyfeed/Detail/Change`, and so on.

  Their names always said `Storyfeed/` rather than `storyfeed-ui/`, because a
  detail's name must not contain the library that defined it — so the vocabulary
  was already core's while the classes were not. `storyfeed/ui` is the renderers
  now: Vue, Blade, Livewire, React. The `FeedDetail` contract is unchanged, and an
  app may still write its own forms and owe these nothing; core reads none of
  them. A form in core keeps its own `$v` and is upgraded by the renderer, so
  these six evolve on their own timeline rather than the payload contract's.

  **Breaking, with no migration path, deliberately.** Rows already carrying
  `Storyfeed/Change` render as a blank space rather than an error, which is what
  an unknown form has always done. There is no rewrite command: nothing outside
  the two pilots has rows, and both re-record.

- **`Contracts\Collectable` is now `Contracts\Bundleable`**, with
  `Storyfeed::collectables()` → `Storyfeed::bundleables()` and
  `isCollectable()` → `isBundleable()`. The old name read as "can become a
  Laravel Collection"; the new one names what happens — runs of the model
  bundle into one composite activity at batch close. Config is unchanged
  (`grouping.composite.*` was never named after it). The old symbols are
  removed, not aliased: a model that still implements `Collectable` fails at
  autoload, and `collectables()` throws as an unknown method.
- **`PublishesToFeed::toFeedStory()` is now `toFeedActivity()`**, and it returns `?PendingActivity` — exactly what `Storyfeed::activity()` builds, minus `publish()`. A Story is the blueprint; what an event puts on the feed is an activity, so the method is named for what it returns. Rename the method in every implementing event; the body is unchanged.
- **`Storyfeed\PendingStory` is gone.** Its two constructors live on `PendingActivity`: `PendingActivity::of(SomeStory::class)` and `PendingActivity::inline($verb)`, with the same `UnknownStory` guards. There is no alias; replace the class name.
- **Reading a page resolves each morph alias once, not once per entity.** `LinkResolver` remembers what each alias names for the page it is presenting, and forgets it with the page. A 50-row log page spends about 8% less time in PHP. Nothing else changes.
- **A verb says how long its activities are kept.** `Story::verb('view')->keepFor('30 days')` (or `'keepFor' => '30 days'` in the array form, or `keepFor()` on a Story class) prunes that verb on its own window, whether or not `storyfeed.prune.after_days` is set, and wins over it in either direction. `->keepForever()` exempts a verb, which is what makes a global window safe to switch on. Windows sit on the type → verb ladder, and an activity whose object was deleted keeps the window of the type it was. `storyfeed:prune --pretend` reports what a run would delete, per verb, without deleting it. A prune run now repairs the groups it shrinks ("Sally viewed 12 orders" with 9 pruned reads "Sally viewed 3 orders", and moves `sync_token`), releases the members of a pruned composite parent, and deletes the snapshots and tombstones that only pruned rows named. `->forgetWhenMissing()` deletes through the same path, and a model event no longer keeps a tombstone that no activity names. The doctor gains `retention`: a Warning for rows more than a day past their window, and an Info for a verb recorded 10,000 times in 30 days that no window reaches. Re-run `storyfeed:cache`.
- **Call sites name the verb, as they name a route.** `story('ship', $order)->by($user)->publish()` is the new global helper, the feed's `route()`; `story('ping')` takes no object. It sits behind a `function_exists` guard, so an app's own `story()` wins. **Breaking:** `OrderWasShipped::activity($order)` is now `OrderWasShipped::of($order)`, and an enum's `ActivityVerb::Ship->action($order)` is now `->of($order)`, one word for "about this object" on both. Neither old name is aliased. An enum's `->activity($order)` still works and is deprecated. `PendingActivity::of(OrderWasShipped::class)`, which takes the class, is unchanged. **A one-verb Story class can be bound in `routes/feed.php`**, as an invokable controller is: `Story::for(Task::class)->verb('complete', TaskWasCompleted::class)`, or `Story::verb('complete', TaskWasCompleted::class)` inside a group. The line names the verb and the types, so the class may leave `$verb` and `$objectType` out; if it declares them, they must agree. A verb that a resource Story class's method, a one-verb class or a bound class defines is defined there whole: any other definition of that `type.verb` is an error naming both, even one that says something else (a `->keepFor()` line beside a resource method). One class has one verb. Re-run `storyfeed:cache`.
- **`make:story` prints the line that binds the class** instead of writing `$verb` and `$objectType` into it: `Story::for('task')->verb('complete', \App\Stories\TaskWasCompleted::class);`, as `--resource` already did, and once per class for `--from-doctor`. **What the name does not settle, it asks**, as Laravel's generators do: the verb is a `select()` over the app's declared verbs, the model a `suggest()` over its Feedable models, and the name a `text()` when none is given; `--verb` and `--model` skip their prompts. The only inference is exact: `TaskWasCompleted` binds `'complete'` when the whole part after `Was` spells exactly one declared verb, its past tense conjugated forward from the verb rather than stripped back from the name, which once wrote `'complet'`. Without a terminal, a verb or model still unknown fails with the declared verbs named, and two declared verbs spelled the same fail naming both. Nothing generated says `TODO`: each group headline is a sentence using only the tokens its axis pins, and those tokens are listed in a comment above it. **Breaking:** the enum's deprecated `->activity($object)` is removed; use `->of($object)`. `Story::verb()` is typed honestly: the definition to configure, or `null` when it binds a one-verb class.
- **`storyfeed:doctor --stubs` never prints `TODO` either.** A pasted `headline('TODO …')` resolved, so doctor went quiet while the feed said "TODO". Where doctor knows the sentence it prints one, the way `make:story` does: the stored verb in the past tense over tokens the finding marks safe, as in `Story::for(Delivery::class)->verb('confirm')->headline(':actor confirmed :object');`, `anonymousHeadline(':object was confirmed')`, or `':actor uploaded :objects'` on the repeat axis. Where it cannot know, it prints the line commented out, with the reason and the safe tokens above it. That covers icons, which are the app's own vocabulary; verb-agnostic keys such as `photo.*`; aggregate keys on an axis that does not pin the verb; and verbs whose past tense can't be spelled for certain (`ship`, `visit`, `check_in`). Doctor keeps reporting those until someone decides. `StoryName::participle()` now conjugates `play` as `played` rather than `plaied`.
- **`make:story` asks how to spell a past tense it can't be sure of.** For a name without `Was`, the headline conjugates the verb only where that's certain. `make:story DishWentLive --verb=ship` used to write `shiped`; it now asks "How is 'ship' written in the past tense?" and offers `shiped` and `shipped`, plus a choice to leave it undecided. Without a terminal, or when neither is chosen, the headline and group headlines are written commented out, one line per spelling, under the reason. The class then fails when stories compile until one line is uncommented, instead of misspelling the feed.
- **Force-deleting a model makes one pass instead of two.** SoftDeletes fires `deleted` and then `forceDeleted`. Only `forceDeleted` now tombstones, as the parents' listener already did. A force delete of a model in the feed runs no tombstone sweep. A force delete of a model trashed earlier replaces its two sweeps with one indexed query that checks whether any activity still names the tombstone. A tombstone nothing names any more, for example after a raw delete of its activities, is still swept.
- **`GrammarCoverage::assertCoversPossibleAggregates()` sees a type's own group headlines.** It asked for the verb alone (`repeat.place`), so an app that wrote its group headlines in Story classes, which file them under the type (`repeat.order.place`), failed it with every headline in place. On an axis that pins the object type it now checks each type the verb was recorded with, and one type's headline no longer stands in for another's: a missing one is named as `repeat.reservation.place`. `assertCoversAggregateMatrix()` takes `objectTypes:` (morph aliases or model classes) to do the same. `Storyfeed::aggregateTemplateKey()` compiles the stories before looking for a type's key, which it missed when it was the first thing asked. `storyfeed:doctor`'s `axes` check reads the verb of a type's key as the verb, not `order.place`.
- **`storyfeed:doctor --stubs` puts a one-type group headline on its type.** For an axis that pins the object type, such as `repeat`, the missing headline is now named `repeat.delivery.place` and printed as `Story::for(Delivery::class)->verb('place')->grouped(fn (GroupBuilder $group) => $group->repeat(':actor placed :objects'));`, where a Story class would file it; `--arrays` prints `'repeat.delivery.place' => …`. A grouping that can hold several types (`actors`, `targets`) keeps `Story::verb('place')->grouped(…)`, over tokens that name no type. Two types missing the same headline are now two findings, not one repeated. The `aggregates.missing` and `aggregates.latent` subjects gain `key`.
- **`make:story --from-doctor` never names a class with a misspelled past tense.** A recorded `ship` became `DeliveryWasShiped.php`, and its headline read `shiped` back out of the name. Where the past tense is certain the class is named as before. Otherwise it asks, per verb, "How is 'ship' written in the past tense?", offering the spellings and "Skip this one". Without a terminal it skips the verb, writes nothing for it, and prints one complete command per spelling, to run as printed: `php artisan make:story DeliveryWasShipped --verb=ship --object=delivery` and `php artisan make:story DeliveryWasShiped --verb=ship --object=delivery`. It prints where to bind what it wrote before asking you to review it, and asks for no review when it wrote nothing.
- **`make:story --model` writes a resource class, as `make:controller --model` writes a resource controller** (breaking). `make:story OrderStory --model=Order` alone now implies `--resource`, and `--model` no longer names the object of a one-verb story: use `--object=Order`. `--model` wins over `--invokable`, as it does in Laravel, with one line saying `--invokable` was ignored. With no name and no options, `make:story` asks the name, then "What will this story describe?": *One activity, published with its data* (like an event), *Every activity for one model* (like a resource controller, which then asks its model), or *A single verb* (like a single action controller). It then asks only what that shape needs. Passing any option skips the question, as `make:controller` does.

### Deprecated

- Registry array setters `Storyfeed::grammar()`, `actorlessGrammar()`,
  `aggregateGrammar()`, `icons()`, `glyphIntents()`, `nouns()` and
  `objectTypes()`, and the declaration array form (`Verb::ARRAY_KEYS` /
  `Verb::fill()`, including arrays returned by resource or invokable actions).
  Declare them fluently in `routes/feed.php`; these forms will be removed
  before v1. They still work without runtime deprecation notices.
  `Storyfeed::verbs()` (including verb-enum registration) remains supported.
- `storyfeed:heal --dry-run`. Use `--pretend`, as `migrate`, `model:prune`
  and `storyfeed:prune` do. `--dry-run` still previews, and prints a one-line
  deprecation notice.
- `Storyfeed\Testing\GrammarCoverage`, renamed `HeadlineCoverage`, with
  `assertCoversAggregates()` renamed `assertCoversGroups()` and
  `assertCoversPossibleAggregates()` renamed `assertCoversPossibleGroups()`.
  The old class keeps the old method names. Failures now read "group headline
  coverage is incomplete".
- `Storyfeed\Healing\StoryRetirement`, renamed `ActivityRetirement`: it
  retires an activity, and a Story is the blueprint. The old name is an alias
  of the same class.
- These three will be removed before v1, alongside the registry arrays.

### Removed

- **The `Change` body type and `FeedChange` leave core** (dev-main only;
  neither was in a tagged release). Gone:
  `Storyfeed\Body\Change` (`Storyfeed/Body/Change`), `Storyfeed\FeedChange`,
  `->change()` on a pending activity and a verb, `record(change:)`, the
  payload node's `change` key and `FeedItem::changes()`. Record a before and
  after in the activity's `data` (from and to) and say it in a dynamic
  headline. A `$change` already stored stays in `data` as written and now
  reaches `node.data` untouched; an app that drew it moves it to a key of its
  own. Stored `Storyfeed/Body/Change` bodies are the app's to rename, and a
  renderer that knew the type keeps its own copy. A job queued with
  `->change()` before this release cannot be restored after it; drain the
  queue first.
- `storyfeed:doctor --stubs --arrays`. Use `storyfeed:doctor --stubs` for
  fluent `routes/feed.php` definitions. Generated `Fix::snippet()` output
  uses that same form, including the `snippet` field in JSON reports.


- **Replacement at the call site is gone.** `PendingActivity::replace()`,
  `PendingActivity::publishAndReplace()`, the enum forwarders
  `AsFeedVerb::replace()` and `AsFeedVerb::publishAndReplace()`, and the
  `replace:` parameter on `Storyfeed::record()`, `AsFeedVerb::record()` and
  `Story::record()`. Declare `->keepLatest()` on the verb in
  `routes/feed.php` and publish with `publish()`. A positional call to
  `record()` that passed `$replace` must drop it: the parameters after it
  move up one. An unnamed `Storyfeed::activity()` publish can no longer
  replace; declare the verb.

- **`component` is retired from `FeedEntity`, the snapshot write and the
  payload's entity node.** It was a renderer hint that predated bodies. Add a
  `Storyfeed\Body\Component` body instead (below). The `feed_snapshots.component`
  column stays, unused, until the v1 migration squash; `ActivitySnapshot` role
  arrays no longer carry the key. Breaking and not aliased: `component:` is an
  unknown named argument.

- **The global `Storyfeed` alias is gone** from `composer.json`
  (`extra.laravel.aliases`). Laravel 11+ ships no aliases, and IDEs flag an
  unimported facade. Import it: `use Storyfeed\Facades\Storyfeed;`. Breaking
  for any file that called `Storyfeed::` without the import.

- **Removal evidence is gone** — `feed_removals`, `Healing\Removals`,
  `Healing\Removal`, `Actions\RecordRemovals`, the `removals:pruned_before`
  watermark, and the `tables.removals` config key.

  It recorded, per story key, that the last live story on that key had been
  deliberately removed — so that something could later tell *removed on purpose*
  from *never recorded*. Every deletion path wrote it faithfully. **Nothing in
  this package ever read it.** The only callers of `Removals::removed()` were
  four assertions in its own test.

  The reader it was built for cannot use it: `Contracts\FeedHealer` says in its
  own docblock that it *"never infers missing stories"*, so a healer cannot
  re-derive a removed story and needs no evidence not to. And it appeared in no
  documentation, in either doc set, so the one legitimate consumer — an app's
  idempotent republishing job — could not have found it.

  Its highest-volume writer is gone too: deleting a `Feedable` no longer
  cascade-deletes its stories (see entity tombstones, under Changed).

  **Not core's responsibility at this stage.** An app that needs to know what it
  removed can keep that record where it also knows why.

  `forceDeleteFromFeed()` keeps its per-chunk transaction, which the removal
  recorder happened to be providing — `ForgetActivities` clearing grouping and
  participant rows and the `forceDelete` that follows it must still be atomic.

### Fixed

- **A deferred body that throws no longer fails the feed read.** A closure
  handed to `FeedMedia::body()` runs when the node is built, after
  `feedMedia()` has returned, so the resolver's catch never saw it and one
  broken closure took the whole read down. It is now reported once per class
  per page and left out; the activity stays, and its entity keeps its label,
  url, media and other bodies. `FeedMedia::resolveBody($rescue)` is the
  seam; reading `$media->body` outside a feed still throws.

- **A feed holding a deleted model's activity no longer throws under
  immutable dates.** With `Date::use(CarbonImmutable::class)`, which Laravel
  supports, `FeedTombstone::deletedAt()` was typed to the mutable
  `Illuminate\Support\Carbon`, so reading or serializing a tombstoned row
  threw a TypeError (found on the Newsroom, which uses immutable dates).
  It now returns `?CarbonInterface`. `Storyfeed::publish()` of a message
  class that implements `ShouldQueue` threw the same way, and now works.

- **The doctor reads a deleted model's activities under its own type.** Once
  a model is deleted its activities are stored against the tombstone, and
  `grammar.missing` reported `storyfeed.tombstone.create` as an error while
  the feed rendered `order.create`'s headline. The read path and prune
  already asked about the deleted model's alias (the tombstone's
  `formerType`); the doctor now does too, in `grammar`, `actorless`,
  `roles`, `verbs` (`grammar.unrecorded`), `removals`, `aggregates`,
  `retention`, `role_constraints` and `keep_latest`. A tombstoned row whose
  type has no grammar is still reported, under that type. The last three
  used to read a tombstoned row as verb-wide, so a declaration on the type
  was missed.

- **The published `add_precision_to_feed_timestamps` migration passes an
  app's PHPStan at level 7.** It passed grammar-wrapped column names to
  `whereRaw()` and `DB::raw()`, which take a `literal-string`: four errors in
  a file the app did not write. It now runs one `statement()` with the same
  SQL. `create_feed_batch_locks_table` also passes level 8. If you published
  either and edited it to pass, republishing gives you the same result.

- **The doctor's `body` check no longer reports a revision as a broken body.**
  Core's `$change` envelope carries a `$v` and no `$body`, as `$thread` does,
  and the check stepped over only `$thread`: every activity recorded with a
  `FeedChange` was reported as `body.untokenized`.

- **The doctor's `surface` and `hydration` checks report a Feedable model
  that has no morph alias, instead of failing on it.** Under
  `Relation::enforceMorphMap()`, one unaliased Feedable (typically a
  subclass of an aliased model) made both checks throw. They then showed up
  as `doctor.check_failed` and said nothing about any other model. `surface`
  now names each one as `surface.unaliased`, a Warning, because publishing
  anything that names it throws. When a parent class has an alias, the
  finding names that alias for its `getMorphClass()`. `hydration` skips
  these models. `StorySurface::assertNoUnwiredSurface()` fails on them too,
  unless they're in `$except`, under a heading of their own that quotes the
  `surface.unaliased` finding, not as surface that "never appears". It also fails when the surface check itself
  failed: before, a check that threw passed without looking at anything.

- **Parallel test workers each get their own story manifest.** Under
  `php artisan test --parallel`, `bootstrap/cache/storyfeed.php` becomes
  `storyfeed-{token}.php` per worker, as Laravel already does for the test
  database and cache prefix, so a test that runs `storyfeed:cache` no longer
  boots its manifest into every other worker. Outside parallel testing the
  path is unchanged.

- **`forceDeleteFromFeed()` releases a composite parent's members, as prune
  and an Eloquent force delete already did.** It forgot the parent's own
  claim row and left the members', so the composite went on rendering from
  them as though the parent were still there. Erasures made before this are
  brought into line by `php artisan storyfeed:curate --release`, which hands
  members claimed by a parent that no longer exists back to inference and
  moves `sync_token` when it changes anything; a second run is a no-op. The
  doctor's new `claims` check counts what is left.

- **Two publishes at once by one actor share a batch, and on MySQL and
  MariaDB concurrent publishes no longer deadlock.** An actor with no open
  batch had nothing to lock, so two overlapping first publishes each opened a
  batch (PostgreSQL) or, under REPEATABLE READ, one of them died with a
  deadlock and its activity was lost (MySQL 8.4, MariaDB 10.11). The deadlock
  was not limited to one actor: any two concurrent publishes could hit it. Each
  actor now has a row in the new `feed_batch_locks` table, upserted at the
  batch decision: a second publish waits on it and joins the first one's
  batch. The row lists the actor's open batches, so they are locked by key
  instead of by searching `feed_batches`. Publish also skips the participant
  and grouping deletes that a new activity has nothing to delete for, which
  locked the tail of those indexes. Which batch a publish joins is unchanged,
  late arrivals included. **Publish and run the new
  `create_feed_batch_locks_table` migration**; it lists the open batches you
  already have. Until it runs, a publish with an actor throws, and
  `storyfeed:doctor` reports the missing table. New config key
  `storyfeed.tables.batch_locks`.
- **On MariaDB, two publishes to a new, near-empty feed no longer deadlock.**
  Curation stamped its winner with `UPDATE feed_groupings … WHERE
  activity_id = ?`. On a table of a few rows MariaDB scans instead of using
  the index, and locks every row it passes, including the other publish's, so
  two publishes that shared nothing deadlocked and one activity was lost. It
  now reads the rows' keys and updates them by primary key. With 300 rows of
  history the index was already used, which is why it looked fixed.
- **A job dispatched inside `Storyfeed::as()` runs as that actor.** The worker
  used to see only the user logged in at dispatch, or nobody. The scoped actor
  now travels with the job (a Party by name and key, a model by morph alias and
  key) and is restored for the job's duration, then put back, even when the
  job throws. It wins over the logged-in user and over a worker's
  `resolveActorUsing()` or `actor_resolver`, as it does at dispatch. An
  explicit actor, `->anonymously()`, an `as()` inside the job and a hidden-null
  opt-out still win. `fn () => Job::dispatch()` now dispatches inside the scope
  too: `as()` returns null for a `PendingDispatch` instead of handing it out to
  be dispatched after the scope closes.

- **Translated headlines are no longer fixed in the boot locale.**
  `__('feed.order_placed')` in a provider ran before the locale middleware, so
  every reader got the default language. Use `FeedHeadline::trans()`.

- **`StoryDefinition::make('order.*')` no longer declares `*` as a verb**,
  which reached `storyfeed:verbs` and satisfied `verbs.strict`.

- **Two ad-hoc definitions of one key are a conflict**, not a silent
  last-one-wins: they used to share the source string `ad-hoc [key]`, so the
  guard saw one author.

- **A definition without an AS2 type no longer erases** the type another
  definition of the same verb declared.

- **`storyfeed:trickle` now converges.** It compared every snapshot against a
  fingerprint taken from ONE live sample of the class, and re-snapshotted every
  row that differed. Shape is not a property of a class — `ShapeSignature` tags
  each scalar with its type, so a nullable key yields two legitimate
  fingerprints for one class with nothing deployed and nothing stale. The
  trickle rewrote whichever cohort the sample did not belong to, forever; and
  because a reshape touches `updated_at`, the sample moved between runs and the
  two cohorts took turns, so the reported count climbed rather than falling.

  A consumer saw `reshaped 14` and then `reshaped 32` twenty seconds apart on a
  feed where nothing had changed, and reported it rather than working around it.

  A candidate is now checked against ITS OWN model before anything is written, so
  a row that agrees with itself is left alone and one pass is enough. Candidates
  are taken oldest-first, so a row that differs from the sample but agrees with
  itself is re-examined eventually rather than every run, and cannot starve a row
  that is genuinely stale. No schema change, no payload change.

- **`shapes.mixed` can be cleared again.** It fired on multiplicity alone —
  more than one fingerprint within a model type — and asserted a cause it could
  not know: *"some predate the current toFeed() structure."* Shape is a property
  of a ROW, so a class with one optional key has two legitimate fingerprints
  forever, and the warning could never be cleared. A consumer measured three on
  one class (width and height, width only, neither) with no honest way to
  collapse them: coercing an unknown dimension to zero is forbidden by the class
  that reads it, because a box of a guessed shape shifts on load exactly like no
  box.

  A warning nobody can clear teaches its reader to skip the list it appears in,
  which costs the next real drift the only place it was going to be seen.

  The separator is whether the healer still has work, and the answer was already
  recorded: `MaintenanceHistory` keeps `reshaped` for recent trickle passes, and
  the trickle now compares each row against its own model. So several
  fingerprints is a **warning** until a pass converges and **information**
  afterwards, with the cause stated rather than guessed. A deploy that really
  changes a shape makes the next pass report work, and the warning returns by
  itself. A null fingerprint is still stale without qualification. Still no
  model loading — one indexed query on `feed_meta`.

- **`surface.unwired` now names the aliases it compared against.** The finding
  offers a fork — *"either something should be publishing about it and nothing
  does, or the contract is left over from something removed"* — and withheld the
  one thing that decides it, which the check had already computed in order to
  say the alias was not among them. A consumer resolving it hand-rolled a query
  against an internal table name they had to go and read in `vendor/`, got the
  name wrong (`activities` rather than `feed_activities`), and spent a
  production command finding out.

  The message now names the recorded aliases (capped, with the full set on the
  finding's subject) and says that soft-deleted activities are not counted. The
  commonest cause becomes visible without any SQL: a stored alias that is not
  the alias the model reports today, because the rows predate a morph-map entry.

- **A group headline in a resource Story class belongs to that class's type.**
  When several activities collapse into one row, the row's sentence ("Dana
  placed 3 orders") was filed under the verb alone when written in
  `OrderStory::place()`, so `ReservationStory::place()` shared it: two such
  headlines failed as "defined twice", and one alone was used for the other
  type too, so three reservations read "placed 3 orders". It is now filed
  under the class's type, as one written in `Story::for(Order::class)` already
  was. A grouping that can gather several kinds of thing into one row
  (`Group::byActors()`, `Group::byTargets()`) has no one type to belong to, so
  a headline for it in a resource class now fails when stories compile,
  naming the method and pointing at `routes/feed.php`:
  `Story::verb('place')->grouped(…)`, worded so it names no type.

- **So does one in a one-verb Story class.** `OrderWasPlaced` and
  `ReservationWasPlaced` filed their group headlines under `place` alone, so
  one overwrote the other and a row of reservations could read "Dana placed 3
  orders". A group headline in any Story class is now filed under the class's
  type, and a class that gives `Group::byActors()`, `Group::byTargets()` or
  any other grouping that can hold several kinds of thing a headline fails
  when stories compile, with the same message, naming `Class::groups()`.
  Move such a headline to `routes/feed.php`, worded so it names no type. An
  object-less class (`$objectType = '*'`) is unchanged. `make:story` writes
  those groupings as a commented `routes/feed.php` line, and `storyfeed:stories`
  counts a type's own group headlines and no longer lists a line that only
  gives a verb its group headlines as a story of its own.

### Renamed on dev-main

- Rename `KeyValue::missingAs()` to `KeyValue::placeholder()`, and the body-level
  `missing()` / `missing:` to `defaultPlaceholder()` / `defaultPlaceholder:`.
  KeyValue v2 stores `placeholder` per item and `defaultPlaceholder` on the body;
  `upgrade()` maps stored v1 `missing` keys without rewriting stored rows.
- Rename `Storyfeed\Body\File` to `Storyfeed\Body\FileAttachment`, with the
  `Storyfeed/Body/FileAttachment` token. Renderers continue to read stored
  `Storyfeed/Body/File` tokens. The old PHP class has no alias.
- Rename MediaObject `attachments()` / `attachments:` and `withAttachments()` to
  `files()` / `files:` and `withFiles()`. MediaObject v2 stores `files`;
  `upgrade()` maps stored v1 `attachments` to `files`.
- Rename FeedMedia `attachments()` / `attachments:` / `$attachments` to
  `files()` / `files:` / `$files`, and the entity reader to `files()`.
  The read-time payload now carries `entity.media.files`; snapshots do not
  persist this slot. AS2 continues to serialize the standard `attachment` key.

### Also

- **Two concurrent first publishes by an actor that is not `Feedable` can open
  two batches.** Measured on PostgreSQL 18 with two worker processes: when the
  actor has no open batch, there is no row for either publish to lock, so each
  opens one, and each later fires its own `BatchClosed` for what was one burst.
  A `Feedable` actor (a Party, or a model using `InteractsWithFeed`) was
  serialized by a row lock taken earlier in the publish and got one batch.
  Nothing is fixed yet; the opt-in probe in `tests/Queue/ConcurrencyTest.php`
  characterizes both cases. Separately, two overlapping `storyfeed:close-batches`
  runs still close each batch once. MySQL and MariaDB are untested.

### Migrating Provider Registries to the Feed File

Move headlines, icons, nouns, and group headlines from service-provider
registries into `routes/feed.php` one verb at a time. Keep publishing calls
and stored activities as they are. This changes where you declare the feed,
not what the feed records.

#### Inventory the Existing Registries

There is no command that exports existing registries as feed-file definitions.
`storyfeed:doctor --stubs` generates repairs implied by findings; it does not
export working definitions. `storyfeed:list -v` lists Story definitions only,
so a registry-only app can report “Nothing is defined yet” while its feed works.

Start with the provider source and inspect the effective registries in a
booted application. Run `php artisan tinker`, then:

```php
use Storyfeed\Facades\Storyfeed;

$before = [
    'grammar' => Storyfeed::registeredGrammar(),
    'aggregateGrammar' => Storyfeed::registeredAggregateGrammar(),
    'actorlessGrammar' => Storyfeed::registeredActorlessGrammar(),
    'icons' => Storyfeed::registeredIcons(),
    'nouns' => Storyfeed::registeredNouns(),
    'verbs' => Storyfeed::registeredVerbs(),
];

dump($before);
```

This lists effective keys and values, including defaults and compiled Story
definitions. It is an inventory, not runnable exported PHP. Keep the provider
source for closures, translation objects, conditional registrations, and calls
that replace a registry with `merge: false`.

Save representative feed payloads before editing: a single activity, an
anonymous activity, each group axis your feeds read, and an unmatched pair
that uses a wildcard. Use the same stored activities, query, locale, and user
when comparing the migrated output.

#### Map Keys to Definitions

For a model with morph alias `document`, the mapping is:

| Registry entry | Feed-file declaration |
|---|---|
| `grammar['document.send']` | `Story::for(Document::class)->verb('send')->headline(...)` |
| `grammar['document.*']` | `Story::for(Document::class)->fallback()->headline(...)` |
| `grammar['*.send']` | `Story::verb('send')->headline(...)` for every object type |
| `grammar['*.*']` | `Story::fallback()->headline(...)` |
| `actorlessGrammar['document.send']` | `Story::for(Document::class)->verb('send')->anonymousHeadline(...)` |
| `icons['document.send']` | `->icon(...)` on that type and verb |
| `nouns['document']` | `Story::for(Document::class)->noun('document\|documents')` |
| `nouns['document.send']` | `->noun('document\|documents')` on that type and verb |
| `nouns['*']` | `Story::fallback()->noun(...)` |
| `aggregateGrammar['repeat.document.send']` | `Story::for(Document::class)->verb('send')->grouped(fn (GroupBuilder $group): GroupBuilder => $group->repeat(...))` for the type-qualified key |
| `aggregateGrammar['repeat.send']` | `Story::verb('send')->grouped(fn (GroupBuilder $group): GroupBuilder => $group->repeat(...))` for every object type |
| `aggregateGrammar['*.send']` | `Story::verb('send')->grouped(fn (GroupBuilder $group): GroupBuilder => $group->any(...))` |
| `verbs(['send' => ActivityType::Update])` | `Story::verb('send')->type(ActivityType::Update)` |
| `verbs(DocumentActivity::class)` | Keep the enum registration in the provider, or bind each enum case with `Story::verb(DocumentActivity::Send)` |

A registry key combines a separately stored object type and a plain verb:
`document.send` means type `document`, verb `send`. A group key adds the axis:
`repeat.document.send` is type-qualified, while `repeat.send` applies across
object types. Dotted story names remain lookup keys; they are not stored verbs.

Single-activity headlines, anonymous headlines, and icons resolve in this
order: `type.verb`, `type.*`, `*.verb`, `*.*`. Preserve each rung rather than
copying a wildcard headline onto every model. A type-qualified group headline
is used only when the axis pins the object type; otherwise the unqualified
axis-and-verb entry applies. See [Aggregation](https://docs.storyfeed.dev/shaping/aggregation).

#### Move One Verb

For the verb `send` recorded against a document, these provider registrations:

```php
use Storyfeed\Facades\Storyfeed;

Storyfeed::grammar(['document.send' => ':actor sent :object to :target']);
Storyfeed::actorlessGrammar(['document.send' => ':object was sent to :target']);
Storyfeed::icons(['document.send' => 'send']);
Storyfeed::aggregateGrammar(['repeat.document.send' => ':actor sent documents :count times']);
```

become:

```php
use App\Models\Document;
use Storyfeed\Facades\Story;
use Storyfeed\Grouping\GroupBuilder;

Story::for(Document::class)->verb('send')
    ->headline(':actor sent :object to :target')
    ->anonymousHeadline(':object was sent to :target')
    ->icon('send')
    ->grouped(fn (GroupBuilder $group): GroupBuilder => $group
        ->repeat(':actor sent documents :count times'));
```

With Erica as actor, Order agreement as object, and Finance as target, the
single activity still reads “Erica sent Order agreement to Finance”. Three
sends still read “Erica sent documents 3 times”. An anonymous send still
reads “Order agreement was sent to Finance”.

Remove the corresponding old entries in the same edit. Leaving both declarations
can hide a missing migration behind an old value. Keep the original provider
in version control so you can restore it while diagnosing a difference.

#### Keep Application Configuration in the Provider

Keep custom checks, named feed registrations, parties, axes, and middleware
aliases in the provider. They configure the application rather than one story.
Story definitions can attach middleware, but alias and group registration stays
global. Keep explicit verb-enum registration if it supplies vocabulary beyond
the definitions you are moving.

Group callbacks are another current exception: the aggregate registry accepts
closures receiving `GroupSlice`, but `GroupBuilder` and `Group::headline()`
accept strings only. Keep those callback entries in the provider; do not pass
a closure to `repeat()`. Preserve existing `FeedHeadline` translation objects
and singular headline callbacks through the corresponding headline methods.

Do not put raw `Storyfeed::grammar()` or other registry calls in the feed file.
`storyfeed:cache` refuses hand-written registry calls there because they would
stop running when the file is cached.

#### Verify Each Move

Clear an existing manifest with `php artisan storyfeed:clear` before validating
changed definitions. Run `php artisan storyfeed:list -v` to inspect the new
keys, group headlines, source, and middleware. It cannot prove that the old
registries had the same behavior.

Repeat the registry inventory and compare the relevant keys and values.
Compare the saved payloads as well: headlines, anonymous wording, icons, group
counts, and wildcard behavior. Callback descriptions or registry-key equality
alone do not prove equivalent rendered output.

Run `php artisan storyfeed:doctor` for coverage gaps. Use `--stubs` only to repair
findings you have verified. Once the comparisons pass, rebuild the manifest
with `php artisan storyfeed:cache` if your deployment uses it.

## v0.10.0 — The slot that was read as an instruction (2026-09-10)

Two doctor checks, both from the same discovery: a check can be entirely right
about the database and still wrong about what the reader will do next — and a
third that counts rows nothing else will ever mention. A switch,
from the first upstream issue a consumer filed. A second switch, from a doc
that described a deletion the code had never done. And a new read-time resolver
contract, which exists because two consumers read out every `Feedable` they had
and one of them turned out to be returning `null` from all of them — folded into
`Feedable` itself before this release, so the interim never ships. And doctor's
severity axis, re-drawn so that `--fail-on=error` fires on a feed rendering wrong
today — which it never did. And a fourth check that reads no rows at all: a
grouping recipe that omits the verb is told at boot that it has opted out of
aggregate grammar, rather than weeks later by a group rendering a bare count.
And one payload key made plural while it still had no readers.

And a name taken back: `FeedLink` was deleted with the older `toFeedLink()`
contract on 2026-09-05 because it had stopped being a link — it had grown a
label and a modal flag. It returns as a label and an optional href and nothing
else, so that a stored detail can say "my title is a way in" without a consumer
reaching into a renderer's markup to add one.

### Added

- **`MediaSlot` and three forwarding helpers on `InteractsWithFeed`** (additive).
  `Storyfeed\MediaSlot` is a string-backed enum with three cases — `Icon`,
  `Preview`, `Image` — spelled as the payload spells `entity.media`'s image
  slots. `feedMediaIcon()`, `feedMediaPreview()` and `feedMediaImage()` on the
  trait return the matching case and nothing else: no resolver is called, no
  image is minted. No payload key changes and the AS2 document is untouched.

  Why: `FeedImage` is what `feedMedia()` *returns* and not what `toFeed()`
  stores, because a src ages. So a stored detail that wants the entity's
  picture cannot hold one; what it can hold is a *reference* to a slot the
  resolver fills at read time — `image: $this->feedMediaIcon()` stores the
  string `icon`, and a renderer draws `entity.media.icon`, already minted
  beside it. The enum is core's because the slots are core's; core learns no
  detail's name or shape from it. `url` is deliberately not a case: it is
  where the tap goes, not a picture of the thing. The first form to use it is
  `storyfeed/ui`'s `MediaObject`.

- **A doctor check that needs no traffic: `axes`.** An axis recipe that omits
  `v` opts out of aggregate grammar, and until now nothing said so where it is
  authored. Grouping does not stop two verbs sharing a group — grammar does:
  aggregate templates are keyed `axis.verb` and resolved from the group's HEAD
  MEMBER, so on an axis that does not pin the verb the sentence a group renders
  is chosen by whichever member sorts first and then asserted over members that
  did something else. Two new codes, both `Warning`:
  `axes.verbless_no_grammar` (no verb-agnostic key is registered for the axis,
  so its groups fall to the singular headline or to a bare count — with a `Fix`
  offering `<axis>.*` and the tokens the recipe actually pins), and
  `axes.verbless_per_verb_grammar` (a key naming a verb the axis cannot
  promise; no `Fix`, because the two ways out are a recipe change that rewrites
  every hash on the axis and a rewritten sentence that only taste validates).
  Closure-recipe and row-backed axes are skipped — `pins()` declares tokens
  rather than the mask, and this check would rather miss a gap than deny one.
  The four built-in axes all pin `v`, so an app that has not authored an axis
  sees nothing.

  Why it matters more than its severity suggests: it is answered from the
  REGISTRY ALONE, at boot, before a single group has formed. Every other
  coverage assertion we ship can only speak about pairs that clustered on rows
  that exist. A consumer keyed an axis `'oa!:oid!:d'` to put "everything about
  this photo today" in one group, got an upload and a moderation approval in
  it, and met the consequence weeks later as "why does my group render as a
  bare count". `Warning` rather than `Error` under the new severity rule: the
  check deliberately reads no rows and no feeds, so it cannot claim anything is
  wrong on a surface that exists today — when rows prove it, `aggregates.missing`
  already says so at `Error`.

- **`glyph_intent` on the activity and group node** (additive). A free-form,
  app-owned string beside the glyph token — `success`, `danger`, whatever the
  renderer's palette speaks — or `null`, which is what every node carries until
  the app opts in. Registered through `Storyfeed::glyphIntents()` on the same
  `type.verb → type.* → *.verb → *.*` ladder as `icons()` but in a registry of
  its own, so `'*.finalize' => 'success'` is said once while each type keeps its
  own token; a Story declares `intent()`, the fluent and array forms take
  `->intent()` / `'intent'`. Core names no intents and no colours, and the AS2
  document never carries it (the vocabulary has no term for it). A manifest
  cached before this release is still read; re-run `storyfeed:cache` once a
  story gains an intent.

  Why: a bare token is a shape, and a shape is enough while the glyph is a badge.
  The plugin is about to make it the primary on an activity-centric rail, where
  a feed whose verbs cluster renders a column of identical discs — and that gets
  filed as the renderer being broken. The pre-package implementation carried a
  `variant` for exactly this; only the intent was missing from the ladder.

- **`FeedLink` — a label, and where a tap on it goes** (additive). A value
  object with two fields, `label` and an optional `href`. A null href means
  "the entity this belongs to", resolved at read time against `entity.url`,
  so the common case stores no location at all — the same rule that keeps a
  `src` out of a snapshot, applied to a route. An explicit href is the escape
  hatch for a target the entity's own resolver cannot know; it is stored and
  it ages, and that is the consumer choosing it knowingly. `FeedLink::from()`
  refuses to coerce a plain string, so a field widened to `string|FeedLink`
  cannot turn titles written before the widening into links.

  Why: a consumer needed a way into the thing a row was about, had only a
  renderer's view file to express it in, and every registered form gets detail
  chrome — so three rows in one viewport each grew a bordered card containing
  the words "Open the conversation", heavier than the words they were a way
  into. The defect was not the chrome; it was that the vocabulary could not
  say "this title is a way in".

  The name is a reuse. The previous `FeedLink` was removed on 2026-09-05
  because it "stopped being a link once it grew a label and a modal flag" —
  it died of scope creep, and the name is taken back for what it always meant.
  Nothing ever stored one, so there is no repeat of the detail vocabulary fork
  where two same-named classes held different shapes in rows already written.
  The class carries the tripwire: the day a modal flag, an icon or a target
  attribute is proposed for it, the name is wrong again.

### Breaking

- **`media.attachment` is now `media.attachments`, a list.** Three days after
  it landed, and before any consumer read it — both live consumers were
  grepped — the typed non-image slot changes shape from one optional
  `FeedResource` to an ordered list of them. `FeedMedia::make(attachments:
  [...])`, `->attachments([...])`, and the `$attachments` property replace
  the singular forms; the payload key is `media.attachments`, always present
  on a media object and `[]` when the entity has only images, so every key of
  a media object is once again present and `media: null` still answers "any
  media" in one check. Order is the resolver's, kept end to end. On the wire
  the property stays AS2's `attachment` — the vocabulary term is
  non-functional, so many values are one property holding an array, and it
  is emitted as an array even for one value so a peer parses one shape.
  Absent when the list is empty, as before. A stray non-`FeedResource`
  element is a `TypeError` at the call site.

  Why now: AS2 treats `attachment` as one-or-many and the singular was the
  narrower reading, a block listing four files needs four live hrefs, and
  the payload contract freezes at v0.3. Nothing had stamped the key, so this
  is the last day the change is a rename rather than a migration.

- **`--fail-on=error` now fires on a feed that is rendering wrong today.** Every
  doctor finding is re-classified on one question: does it describe something
  currently wrong on a surface that exists? Until now `Error` was emitted by
  exactly four codes — `tables.missing`, `columns.missing`,
  `manifest.uncompilable` and `doctor.check_failed` — all structural, so the
  gate fired only when the schema or the runner was broken. A consumer proved
  it by unregistering an entire enum in production: exit 0. Meanwhile
  `--fail-on=warning` fired on verbs declared and never recorded. The axis was
  loaded *structural vs semantic*, and the thing a consumer most wants to gate
  on — a broken sentence on a real dashboard — had no severity of its own. One
  sat on an owner's screen for weeks.

  **Nine codes move up to `Error`**, so a CI job on `--fail-on=error` that was
  green may go red on upgrade, and that red is a surface that is wrong now:
  `grammar.missing` (a recorded pair with no template: null headlines),
  `roles.never_carried` (a template naming a role its rows never carry: the
  placeholder rendered as content), `aggregates.missing` (a cluster that formed
  with no aggregate grammar — the broken-sentence case; when reachability is
  unknown it keeps the full severity, as before), `manifest.stale` (the cache
  every surface renders through is serving text the source no longer says),
  `recording.disabled` outside `testing` (the feed is frozen), `entities.unresolvable`,
  `entities.not_model` and `entities.unfeedable` (rows on screen with no label
  and no link), and `doctor.unknown_check` (a typo in `--only=` ran nothing, which
  is doctor's own coverage going missing — the same shape as `check_failed`).

  **One code moves down to `Info`:** `parties.unused`. A party with no activities
  is on no surface, the same shape as a declared verb nobody has recorded; the
  typo it hints at is read from the pair of lines, both still printed. Two
  findings that were already `Info` lose the sentence that said so —
  `aggregates.latent` no longer says "nothing renders wrong today" and
  `dangling.*` no longer ends "nothing here is broken" — because the severity
  now says it. No code is renamed, no check detects anything different, and
  `Report::toArray()` keeps its shape; only the `severity` values move.

  What stays a `Warning` is real and not yet biting, or degraded the way the
  read path was designed to degrade: a missing icon (an absence, not a wrong
  sentence), a row that is genuinely gone, an auth model that has not published
  yet, an unpinned aggregate token the check cannot see forming, a verb no
  restricted feed decided. `Info` is latent by construction.

  Why: a report where the true positives are ten per cent of the output trains
  its reader to skim, and a gate whose failure mode nobody tested is a gate
  nobody has. `--fail-on=error` is now the line a consumer can adopt on day one
  at zero and trust to go red for the reason they care about.

- **The activity and group node key `icon` is now `glyph`.** Same value, same
  resolution (`type.verb → type.* → *.verb → *.*`), same position in the node; only
  the name changes. A renderer reading `node.icon` reads `null` from this release
  until it reads `node.glyph` instead. Nothing else moves: `entity.media.icon` is
  untouched, the `Storyfeed::icons()` registry and `icon()` resolver keep their
  names, a Story class still declares `icon()`, and the AS2 document never carried
  the key.

  Why: `payload.md` says *the slot is the meaning* and uses `icon` on `entity.media`
  with Activity Streams 2.0's definition — a small representational **image**. The
  same document used `icon` on the node for a verb-resolved **glyph token** like
  `bi-truck`. One word, two meanings, one JSON document, and the moment one
  component draws both the word is doing two jobs. `glyph` is what the token is: a
  symbol from a set, not a picture at a URL. `verb_icon` was the other candidate and
  lost twice — it keeps the colliding word, and the token resolves on
  `(object_type, verb)`, not the verb alone. Cheap before the freeze, impossible
  after.

- **One contract.** `Feedable` is now `toFeed()` + `static feedMedia(FeedContext):
  ?FeedMedia`. `Contracts\HasFeedMedia`, `Feedable::toFeedLink(array)`, `FeedLink`
  and `FeedMedia::fromLink()` are **removed**, and `Support\LinkResolver` no longer
  falls back. Rename the method to `feedMedia()`, read `$context->data(...)` instead
  of `$data[...]`, and return a `FeedMedia`. Roughly thirteen classes across the two
  pilots plus the reference renderer. (#6)

  **THIS BREAK IS SILENT, NOT FATAL — read this before you upgrade.** An earlier
  draft of this entry promised a fatal at class load. That is wrong, and the
  reference renderer proved it on six models. `Concerns\InteractsWithFeed` supplies
  a default `feedMedia()` returning null, so a model that still declares
  `toFeedLink()` **satisfies the interface perfectly well** — the old method simply
  becomes dead code nobody calls, and every `entity.url` for that model goes
  **null** while the suite stays green. Nothing throws.

  So the upgrade check is not "did it boot". It is: **assert a URL.** A suite that
  never asserted one — which the reference renderer's did not, in its entire
  history — will not notice. `phpstan` does report the stale method, but on a
  project carrying pre-existing errors the signal is invisible in the noise.

  The interim was announced as additive until v1. It is folded now because two
  contracts were a DX cost every consumer paid for months to buy a migration that
  had to happen anyway, and because folding early is *cheaper in total
  migrations*: the second pilot had not moved at all and was waiting on an
  upgrade guide, so it migrates once, against the final shape, instead of once to
  the interim and again at v1. Everything still open — `$context->model()` (#4),
  the viewer question, media expansion — arrives as an accessor on `FeedContext`
  or a slot on `FeedMedia`; neither touches the interface again.

  **`Concerns\InteractsWithFeed` now supplies `feedMedia()` returning `null`**, so
  `implements Feedable` + `use InteractsWithFeed` compiles on first save with only
  `toFeed()` left to write, and a model that has nowhere to point declares nothing.
  It deliberately does *not* default `toFeed()`: a missing link is a state; a
  missing label is a defect, and a guessed label would write a degraded snapshot
  the reader could not tell from a bug. `Models\Party` answers `null` itself
  because it does not use the trait.

  Three things the contract now says in its docblock that it did not before, all
  raised by a consumer running it in production: a resolver **may be called for
  entities that are never rendered as links** (group exemplars go through the
  same presenter), so it must stay cheap and side-effect-free; **`default =>
  null` is not optional** for a resolver that matches on `$context->feed()`, because
  an unhandled match on an ad-hoc builder or in the AS2 serializer degrades to no
  link silently; and **a resolver's URL is per-feed authority** — a kitchen feed's
  signed link is correct for that feed and must never be served on another, so a
  payload is cached per feed or not at all. `docs/payload.md` carries that last
  one in full.

- **`Support\Noun` is now `Storyfeed\FeedNoun`, and `phrase()` is gone.** The class
  is consumer-facing — `FeedNoun::trans('nouns.delivery')` is the documented way to
  register a translated noun — so it follows the convention every other value object
  on the contract surface already follows: `FeedEntity`, `FeedContext`, `FeedMedia`,
  `FeedImage`. The prefix is provenance before collision: an unprefixed `Noun` in an
  application's `use` block reads like something the framework provides, and
  `Support\` reads like plumbing, which tells the importer the wrong thing about what
  they hold. Transcriptions under `ActivityStreams\` keep W3C's bare spelling on
  purpose; that is the other half of the same convention. **The migration is one
  line**: `use Storyfeed\Support\Noun;` becomes `use Storyfeed\FeedNoun;` and every
  `Noun::` becomes `FeedNoun::`. There is no alias — the break is taken now, while it
  costs one `use` line, rather than after the surface is documented further. (#7)

  **`phrase()` — "1,204 clauses" — is removed in the same breath.** The rung stopped
  printing its number (below), which left it with no caller in core, and nothing in
  the docs ever taught it: `of()` and `trans()` are the registration surface,
  `form()` the selection. Its one claim to stay was the thousands grouping, and that
  grouping was `number_format()` — right in English, wrong in Polish ("1 204") and
  German ("1.204"), an English guess shipped on the app's behalf, which is exactly
  what this class refuses to do for plurals. An app that wants the number said
  composes it with its own locale-aware formatter:
  `Number::format($n).' '.FeedNoun::form($noun, $n)`. One break, not two.

### Added

- **`storyfeed:doctor` reports `grouping.uncurated`** — activities that have
  grouping rows but no winning axis stamped on any of them. The read path
  degrades these honestly (nothing stamped falls back to `repeat`), so they are
  visible but stuck on the fallback axis and can never join the `actors`,
  `targets` or `object` cluster they belong to.

  It exists because `grouping.ungrouped` goes **silent** on exactly this case:
  `storyfeed:trickle` converges imported rows by calling `WriteGroupings` and
  not `CurateCluster`, so a converged import has candidate hashes, no winner,
  and no ungrouped finding — it is no longer ungrouped. That was survivable
  while the hourly repair walked all of history and eventually stamped them
  anyway. Now that the schedule is windowed it is not, so the finding says
  whether the rows are inside the window (the next run handles it) or older
  than it (nothing will, run `storyfeed:curate` with no flags). Silent when
  `grouping.curate` is off, and row-backed buckets are excluded on both sides —
  a composite parent is stamped `winner => null` by construction.

- **The authenticated actor now travels with a queued job.** An activity published
  from a queued listener recorded no actor, because `Auth::user()` on a worker is
  null and always was. The identity existed at dispatch and was simply never
  carried. `Support\QueuedActor` captures a morph alias and a scalar key at
  `Context::dehydrating()`, hidden so attribution plumbing never enters normal log
  context, and the worker applies that pair directly — so a story still records who
  did it even after the user row is gone; a live model is looked up only for the
  ordinary snapshot path.

  **Precedence is the careful part, and nothing you already configured changes.**
  An explicit `->actor()` and `->anonymously()` are both decided before any of this
  runs. A configured application resolver — runtime or config, including
  `Storyfeed::as()` — keeps its authority untouched. Only where nothing else has an
  opinion does the transported identity speak, and there it speaks *ahead of*
  `parties.fallback`, because a known initiator must not become "System" merely
  because the worker has no session. An app can opt a context scope out with
  `Context::addHidden(QueuedActor::KEY, null)`.

- **Per-role group exemplar limits.** `grouping.exemplar_limits` is keyed by
  singular role and defaults to `3` for all seven, which is what the payload has
  always produced. It exists because one `->take(3)` was the right default and the
  wrong ceiling for a surface where the objects carry the pictures and the actors
  do not — raising `object` to `6` shows six objects while every other role stays at
  three. Exemplars still draw from the loaded children, so `children_limit` bounds
  them; an invalid or missing limit falls back to `3` rather than to nothing.

- **The reserved-key convention, stated in the contract and guarded by a test.**
  `docs/payload.md` now says what `$thread`, `$detail` and `$v` always meant and
  nothing had written down: *a `$`-prefixed key in `data` is not the app's. Core
  strips the ones core owns and passes every other one through untouched.* Nothing
  about the payload changes. The second clause is the load-bearing one — a
  well-meaning "strip every reserved key" on the read path would have passed every
  existing test and deleted a paying customer's payload — so
  `tests/ReadPath/ReservedKeysTest.php` now pins it: an unknown `$`-key survives to
  `node.data` exactly as recorded, beside a `$thread` that is stripped, and a detail
  arrives with its own `$detail` and `$v` intact. `$` stays: it is the established
  spelling for reserved keys in a bag the user also fills (JSON Schema, MongoDB,
  Vue), and an `sf:` prefix was rejected because the `data` column has no
  `@context` to expand it — it would look like published vocabulary and be a string
  with a colon.

- **The AS2 document carries `summary` — the sentence the grammar always had.** An
  activity document now emits AS2's own `summary`, the grammar's singular template with
  snapshot labels substituted at the boundary, or the closure-rendered headline where
  that is what exists: `"summary": "Sally Nguyen confirmed Delivery #1042 for Acme Co."`.
  Core's own first examples are activities carrying exactly this shape, and a document
  with `actor`, `object` and `target` and no `summary` is spec-valid and reads as
  nothing in a generic client. Additive and wire-only: **the payload does not change,**
  the token grammar stays (AS2 cannot link an entity inside `summary`, which is why the
  payload carries a template), and no `sf:` term was minted. The key is **absent, never
  partial** — a token that cannot be filled (a role the row lacks, an anonymous actor,
  an un-snapshotted entity, a plural or invented token, a throwing closure) withholds
  the whole sentence rather than emit `:actor` as prose. One language, the author's:
  templates are raw by contract, so there is nothing to put in a `summaryMap`. Encoded
  as HTML once, whole. `ActivityStreams\Property` gains `Summary`. See
  `docs/activity-streams.md`, `summary`.

- **`Contracts\FeedDetail` — the spec for a value an app records inside `data`, so
  any renderer can draw one without depending on the package that defined it.** A
  **detail** is app data with a conventional form: a field change, a quoted passage,
  a file's facts, written once at record time where the domain knowledge is. It
  carries two reserved keys of its own — `$detail`, the form's name, and `$v`, its
  version — and lands at the app's own key inside the app's own map.

  **Core owns the spec and ships no implementation, now or later.** There is no DTO
  here, no registry, no reserved payload key, no `record()` parameter and no Activity
  Streams mapping. Core never reads a detail, strips one, upgrades one or validates a
  name against anything. An activity recorded from a detail is indistinguishable from
  one recorded from the array that detail produces, which is exactly what lets the
  vocabulary evolve on a library's timeline instead of being frozen with a payload
  that is about to freeze at v0.3. The first library of prefabricated forms is
  `storyfeed/ui` (free, MIT); any renderer can draw a conforming detail
  by shape, and an app may write its own and owe nothing to either.

  **The versioning rule is the OPPOSITE of `FeedThread`'s, and the difference is
  structural rather than a preference.** Read side by side they look like an
  inconsistency, so the branch is written into the interface's docblock where someone
  about to "fix" one of them will see it: **does core own the key?** Core owns
  `$thread`, so core finds it, upgrades it and strips its `$v` — a renderer never
  learns core versions anything. Core does not own a detail's key and cannot even
  find it without walking the app's map, so `$v` travels to the renderer and **the
  renderer upgrades**. Same rule, two keys, two answers.

- **A `details` doctor check: which forms are actually in the column, and the two
  ways one can be malformed without anything failing out loud.** `details.form` is
  Info — a census of the vocabularies an app is storing and where, which is the
  thing you want before migrating one. `details.unversioned` is also Info: a missing
  `$v` is version 1 **by definition**, so those rows read correctly today and will
  keep doing so; emit the key anyway, because later the unversioned rows already
  exist. The two Warnings are the silent failures — `details.version_ambiguous`,
  where a form declares version 2 on some rows and nothing on others so the
  unversioned ones take an upgrade path meant for an older shape and render
  plausible, wrong output; and `details.untokenized` / `details.malformed_token`,
  a map that meant to be a detail and carries no usable name, so no renderer ever
  draws it and nothing anywhere says so.

  **Nothing it reports is an Error and the exit code is unchanged.** A malformed
  detail is fail-open by design — the activity still renders, minus a preview — and
  a diagnostic that turned that into a failed build would contradict the rule it is
  checking. It is also silent on an app that records no details, and it deliberately
  does **not** report an unknown form or a payload that mismatches its version:
  both would require core to learn a vocabulary, which is the thing `FeedDetail`
  exists to avoid.

- **The stored `$thread` map is versioned.** It now carries `"$v": 1` alongside its
  five keys, and `FeedThread::fromArray()` normalizes a stored value to the current
  shape at read time (`FeedThread::version()`, `versionOf()`, `upgrade()` — the same
  contract a detail has had since its first commit). A
  **missing `$v` is version 1, forever**: that is the definition of every row written
  between `d992c13` and this change, not a fallback, and nothing is migrated or
  backfilled. Those rows are correct; only their self-description was missing.

  **The payload does not change.** `node.thread` still carries exactly its five keys
  and no `$v`, and neither does `data` or the Activity Streams document. Core owns
  `FeedThread` and upgrades before anyone downstream looks, so a renderer sees one
  shape forever and never branches on a version — which is the whole reason the
  version stays in storage. A `$v` on the node would be a sixth key every renderer
  gains, none can act on, and, in a contract that freezes at v0.3, nobody can
  take back.

  **READ THIS BEFORE YOU BUMP: your feed will churn once.** A consumer whose healer
  reruns periodically and replaces any activity whose payload "derives differently
  now" will find that **every stored thread row differs from its rebuild** the first
  time it runs against this core, because the rebuild writes `$v` and the stored row
  does not. It will therefore replace all of them, once. **That churn is one-time and
  convergent, not a defect** — the second pass finds nothing — but on a production
  feed it looks alarming, so it is worth knowing before it happens rather than
  after.

  The one thing that legitimately breaks is a test asserting on the **column**:
  `$activity->data['$thread']` gains a key, and any assertion comparing a node's
  `thread` to that stored map now differs by `$v`. The stored side is the side that
  changed; assert the node.

- **`FeedThread` — one home for the utterance a row is about and the size of the
  conversation around it.** `->thread(FeedThread::make(text:, by:, kind:, replies:,
  truncated:))` on the activity builder; a new `thread` key on every activity node
  (and on a group's children), `null` until an activity opts in. Additive — a
  renderer that ignores it behaves exactly as before.

  **The bug it exists for.** A consumer's row read "· 1 reply" in its headline and
  quoted, underneath, a passage that was not the reply — it was the thread's opening
  question. The count came out of a grammar closure; the quote came out of a renderer
  detail. Two homes, no shared truth, so they could disagree and did. Nothing about
  either half was wrong on its own, which is why nobody found it until a reader did.

  **It is ACTIVITY-scoped, and that is the load-bearing decision.** The utterance to
  show differs per row for one and the same thread: the opened row shows the opening
  question, the replied row shows the newest reply, the settled row shows the opening
  again labelled as the question it answered. An entity-scoped object could not
  express that — it would carry one utterance for every row about that thread, and
  the first feed with two rows would make one of them wrong.

  **Why core and not the renderer.** AS2 already has this vocabulary: `replies` is a
  property of an Activity and `inReplyTo` is one too. Compare the detail forms
  `Excerpt`, `Change` and `Fields`, which have no AS2 term and are correctly
  the renderer's. `Excerpt` is not replaced: it stays the generic one-passage form,
  hung off an entity's snapshot. The tell for which you want is `replies` — no
  conversation to count, no thread.

  **`kind` is the consumer's word, not an enum** — 'asked', 'raised', 'flagged'. Core
  cannot know which a domain uses, and a fixed vocabulary would be wrong in the first
  app that needed a fourth word. Same doctrine as verbs staying free-form strings.

  **Storage is the reserved `$thread` key inside the `data` column** — no migration,
  `$`-prefixed as the adapter's `$detail` is, and stripped back out on the read path
  so the payload's `data` is exactly what `data()` was given. `data()` and `thread()`
  are order-independent; neither clobbers the other.

  **AS2: `replies` only, and no `sf:` term was minted.** The count serializes as a
  `Collection` carrying `totalItems` — AS2's own property with exactly this meaning.
  The utterance does not travel: `content` belongs to an object, not to an activity's
  presentation of one, and a peer reading `content` here would take it for the
  activity's own body. `by`, `kind` and `truncated` stay behind with it.
  `ns.storyfeed.dev` is add-only forever, and a term named for a shape we are still
  learning is a permanent commitment to this week's spelling; a conservative document
  that omits a fact is repairable.

  Truncation is the consumer's — core has no business finding sentence ends in
  someone else's prose, and `truncated` only tells a renderer whether to mark it.
  Rendering is the renderer's, including suppressing `by` when it repeats the row's
  actor, which needs the actor and so needs a presenter.

- **`dangling` — a doctor check that counts grouping and participant rows whose
  activity no longer exists, trashed included.** These rows are the residue of
  the `forceDeleteFromFeed()` bug fixed below: a bulk hard delete fired no model
  events, so the rows that pointed at those activities stayed behind. Nothing
  will ever mention them otherwise. The read path reaches a grouping or a
  participant row only through a live activity, so they are inert; `storyfeed:prune`
  walks activities rather than their rows, so it never sees them either. Invisible
  to the feed and invisible to the sweeper is the shape doctor exists for.

  Reported as **Info, with no fix**, and both are decisions. Nothing renders wrong
  because of a dead row — no feed is shorter, no entity page is missing anything —
  and Warning is the level that fails `--fail-on=warning`; a dead row that will
  never be read is not "something wrong or about to degrade". The only remedy
  would be deleting them, and whether the package should ever do that is a
  decision not yet made: the operator who surfaced this family of findings runs
  an operations vault under a standing rule of no pruning. So the check counts,
  says what the count means, and stops. The count is still worth having: it is
  the evidence that the bulk paths are behaving, and a number that grows after
  the fix means some other hard-delete path has started leaving rows behind.
  Named `dangling` rather than `orphans` because the trickle already calls an
  activity an orphan when its *entity* has gone, and `--prune` retires those; a
  check using the same word for a different thing would point at the wrong
  command. Silent on a healthy install.

- **Superseding keeps history, and now says so — `storyfeed.replace.delete`.**
  `publishAndReplace()` retires the earlier rows for its `(object, verb)` with a
  plain `delete()` on a model that soft-deletes, so a superseded activity has
  always stayed in the table with `deleted_at` set. The published docs said
  hard-deleted. The docs lane found the disagreement while drafting the
  "latest wins" page, and asked the right question: which one was intended?

  The soft delete was, and it stays the default. A superseded row is history —
  "this was true and is not any more" — and an operations vault that
  supersedes a status tick fifty times a day still wants to answer "what did it
  say at 14:02?". The row leaves the feed and every query the package makes;
  its participant rows go with it, because `involving()` is an index over rows
  that exist; its grouping rows stay, inert, because curation and the read path
  only ever reach a grouping through the live activity it points at, and
  `storyfeed:prune` sweeps them with the activity. Nothing about that changes
  for an app that sets nothing.

  What is new is the choice. `'replace' => ['delete' => 'force']` hard-deletes
  the superseded rows inside the publish transaction, grouping rows and
  participant rows included — there is no DB-level cascade, by design, and a
  hard-deleted activity may leave nothing behind pointing at it. It is for the
  app where a busy repeatable verb would otherwise accumulate trashed rows for
  the life of the table and nothing ever reads them back. Same idiom as
  `recording.enabled` and `trickle.prune`: the keeping default is on
  everywhere, the destructive one is an explicit word in config, never an env
  flip. Any other value throws on the first `publishAndReplace()` rather than
  guessing — before anything is written, and whether or not there is yet
  anything to supersede, because a typo that only bit on the second publish
  would ship.

  Two questions the finding raised, answered while in there and needing no
  change: the trickle does **not** walk soft-deleted rows (it queries through
  the default scope, so a superseded row can neither be re-snapshotted nor
  counted as an orphan), and nothing on the read path reaches them with
  `withTrashed()` — the only callers are prune, the participants backfill, the
  demo seeder's reset, and `forceDeleteFromFeed()`, all of which mean it.

- **`unrestricted()` — a world feed says so, and doctor believes it at the right
  volume.** An operations portal carried eleven permanent `feeds.unclassified`
  warnings, unresolvable by design: its portal feed declares no allowlist on
  purpose, because a world feed that quietly dropped a verb would be lying about
  being one. Technically right, practically noise — the audience decision *was*
  made, and it was "everyone". A feed can now write that down:
  `fn ($feed) => $feed->unrestricted()->summary()`. It is not a filter and not a
  widening; it changes no query, and a call site can still narrow downstream.
  What it changes is severity: a verb named by no restricted feed is reported as
  **`feeds.unrestricted`, Info**, when a registered feed declares itself the
  world, instead of `feeds.unclassified`, Warning. It stops failing
  `--fail-on=warning`; it does not stop being reported.

  What was asked for first, and refused by the consumer themselves once they saw
  it: a declaration that made covered verbs *decided*. That reintroduces the hole
  the `feeds` check was written around — green on day one and green on the day
  someone records `order.margin_note` — because it would auto-decide every verb
  that does not exist yet, and the check's whole value is firing for the person
  who did not write it. So declaring changes the severity and never the silence.
  Omitting an allowlist stays a Warning, since forgetting is not the same act as
  declaring, and `->only([...])->unrestricted()` throws at boot rather than
  letting the read path honour the filter while doctor honours the word. Same
  shape as `aggregates.latent`: reported, no Fix, Info not Warning.

- **`hydration` — every Feedable whose resolver loads its model, named.**
  `$context->model()` is a real capability with a real bill, and the bill was
  invisible: nothing in a payload, a test or a page said that a feed loads
  models. It would have shown up as a slow surface months later, blamed on
  whatever shipped most recently. Doctor now names the classes that pay, as
  **Info** — hydrating is a legitimate choice, not a defect, and a report that
  warns about a decision the author made on purpose is the report people stop
  reading. On an app where no resolver asks, the check says nothing.

  **How it knows.** Three detection strategies were on the table (#5). Static
  analysis of the resolver body loses the first time a resolver delegates to a
  helper. A declared marker relies on the author remembering, and the whole
  point is the author forgetting. The runtime flag `ModelHydrator::requested()`
  is accurate, but a page's map dies with the page, so doctor would only ever
  see what happened to render before it ran. So doctor **runs the resolver
  itself**: each Feedable is handed a `FeedContext` whose identity map was built
  disabled and asked for its media once per registered feed plus once unnamed,
  the way an ad-hoc builder and the AS2 serializer ask. A disabled map records
  the request before it consults the switch, so the probe learns who asks with
  no query and nothing loaded. That is read-only by contract, not by hope —
  `feedMedia()` is documented as a pure function of its context and is already
  called for group exemplars that are never painted.

  The probe uses the newest snapshot recorded for the alias as its
  representative row. A class with no snapshot yet is probed with an empty one,
  and a resolver that throws on *that* is passed over in silence — it has never
  run, and a naive `$data['id']` throwing on nothing is not evidence. A resolver
  that throws on its **own** snapshot is `hydration.opaque`, Info: an unanswered
  question is not a clean answer. `hydration.model` names the class, the alias
  and the feeds it was seen hydrating under, and says so when
  `storyfeed.hydration.enabled` is off. `hydration.page` reads the most recent
  default page of activities and counts the hydrating classes on it — one query
  each — because a page's cost is per page, not per app, and "this page pays
  two" is a number an operator can hold against a slow-query log. What no probe
  can count is nested access past a hydrated model; the `model()` docblock
  already calls that the N+1 it is.

- **`entities` — a model that fills a feed role and cannot be resolved, named
  row by row.** `surface` checks a model that *implements* Feedable and never
  appears. Nothing checked the mirror: a model that *does* appear and implements
  nothing. The sharpest case is the host app's own `User` — the package fills the
  actor role from the authenticated user automatically, so it is the one model an
  integrator never wires up by hand and was never told about. An operations
  portal found every action its operator had taken rendering degraded in their
  own audit vault, and the trickle counting the rows as unresolved on every run.

  Four causes, four codes, because the fix differs each time:
  `entities.unresolvable` (the alias resolves to no class), `entities.not_model`
  (it resolves to something that is not Eloquent), `entities.unfeedable` (a model
  with no `Feedable`), and `entities.missing` (a Feedable whose row is gone, or
  hidden by a global scope — the same verdict the trickle reaches, so the rows
  named are exactly the rows it counts, and would delete with pruning on). Each
  names the role, the alias, the class, the activity count and example activities
  to go and look at — "8 entities, 1 missing" was accurate and unactionable, and
  the consumer had already built the named version for themselves. The row-level
  cause is sampled, never scanned: fifty uncached ids per role and alias, one
  `whereKey()` per class. A row that is present and uncached is `backlog`'s
  business and is left to it.

  `entities.auth_model` needs no table and no traffic: if the configured
  authentication model is not Feedable, the first doctor run says so, not the
  day after go-live. It is skipped when `storyfeed.actor_resolver` is configured,
  because then the auth model may never be the actor; a runtime
  `resolveActorUsing()` closure is not visible to it, and the recorded-alias pass
  catches whatever that closure chooses once it runs. This is the one finding a
  fresh install may meet before writing a line — deliberately, since it is the
  line it needs to write.

  Both checks are additive, never throw, never write, and degrade to silence on
  a database that is not there. Both are `--only=`-able by name, and both are
  the same idea as the read-mode checks before them: report what a feed actually
  does, so a surface's behaviour is a fact someone can read rather than infer.

- **The door the pilots did not need.** `FeedContext::model()` hands a resolver its
  live model — lazy, and batched per class across the page. Neither production
  consumer reads anything outside `$data` today, and it is added anyway, on sixteen
  years of having wanted it: a snapshot is per-row storage, so a fact copied into it
  to save a query goes stale and has to be trickled, and the model itself was only
  ever withheld on cost. The cost is now flat. The presenter already holds a snapshot
  for every entity on the page, so it seeds an identity map with the complete
  `(type, id)` set before any resolver runs; the first Customer to ask loads every
  Customer on the page in one `whereKey()`, every later one is a map hit, and a
  resolver that never asks pays nothing. Measured on a twenty-node page across three
  classes: one hydrating class is one extra query, two is two, `with: ['customer']`
  on top is three, and the same relation read without `with:` is thirteen — the
  nested-access footgun the docblock warns about, priced. (#4)

  An accessor, not an injected parameter: a signature that quietly hydrated would
  make a page slower with nothing at the call site to say so, and a signature cannot
  express `with:`. Every way it cannot resolve is `null` and none of them throws —
  row gone, soft-deleted (`withTrashed: true` opts in, on classes that soft-delete),
  unresolvable alias, a batch that threw (reported once), or hydration switched off
  with the new `storyfeed.hydration.enabled = false` for a surface that needs a
  no-queries guarantee. The AS2 serializer resolves one activity at a time and has
  no page to seed from, so there the call is a single lookup: correct, not amortised,
  and stated in its docblock so nobody benchmarks it as a regression. The map is per
  payload build — `NodePresenter::forPage()` is a copy, for the reason `forFeed()`
  is — so a singleton-bound presenter cannot serve one page's models to the next.

  One consequence, documented rather than discovered: the label comes from the
  snapshot and the link from the live row, so after a rename a node can read with
  the old name while linking to the new record. A resolver that has paid for the
  model can close that gap by returning a `label:` from it. `docs/payload.md`
  carries the whole statement.

- **The array that could not grow.** `Feedable::toFeedLink(array $data)` had
  stopped being about links — it returns a url, a label override, link
  attributes and a modal hint — and it could not learn anything new, because in
  PHP a parameter added to an interface method breaks every implementation. Two
  applications running this package in production inventoried all thirteen of
  their `Feedable` implementations to settle what a replacement had to carry.
  Not one of them read anything outside `$data`; one returned `null` from every
  model because the same snapshot renders on three surfaces and the right URL
  depends on who is reading.

  `feedMedia(FeedContext $context): ?FeedMedia` is the successor. It landed as
  an opt-in `Contracts\HasFeedMedia` with `toFeedLink()` kept as the fallback,
  and was folded into `Feedable` before release — see **Breaking** above.
  `Support\LinkResolver` is the one seam the payload presenter and the AS2
  serializer both route through, so they cannot drift and neither knows more
  than "a `FeedMedia` or null". (#2, #6)

  `FeedContext` is a value object rather than more parameters, so the next thing
  it carries costs an accessor instead of a break.

- **The surface that declares itself.** `FeedContext::feed()` reports the
  registered name of the feed being read, so a resolver can return a different
  URL per surface — a signed operational link here, a public one there — from
  one snapshot. It is **declared, never sniffed**: not the request, not the
  route, not a panel, not who is logged in. Feeds render with no request at all
  (queued digests, console, the AS2 serializer, tests), a Livewire poll arrives
  through a shared endpoint that says nothing about the page, and a payload that
  varied by request would have no stable cache key. (#3)

  An ad-hoc builder reports `null`, and so does the AS2 serializer — a
  federation document has no surface and must not vary by one. A resolver's
  `default =>` arm is for both.

- **One feed, one name, whatever door.** A registered key now wins over the
  class-derived name everywhere: `'kitchen' => CustomerFeed::class` makes that
  class `'kitchen'` whether the read entered by key, by `CustomerFeed::make()`,
  or by class-string. Before this the constructor door reported `'customer'` and
  a resolver's `match` could be right on one page and silently wrong on the
  next. Compare against `CustomerFeed::name()` and the arm survives both a class
  rename and a key rename.

  A class registered under no key keeps its derived name, which is canonical
  because it is the only one. **`Feed::name()` now consults the container**, so
  a bare unit test asserting the derived name for a registered class will see
  the key instead; without a container bound it degrades to the derived name
  rather than throwing.

- **AS2.0 property vocabulary.** `ActivityStreams\Property` transcribes the nine
  properties the serializer actually emits, and `ActivityStreams\Extension\ExtensionTerm`
  defines the `sf:` namespace — one term, the app-level verb, because
  `ns.storyfeed.dev` is add-only and naming a term commits it before the code
  that emits it exists. `orderedItems` is the JSON-LD list alias for `as:items`
  rather than a term of its own, so its `iri()` says so while its value keeps
  the emitted spelling. Adoption in the serializer is a separate pass.


- **Recording is a switch, and the switch has knobs.** A consumer's 3,270-test
  parallel suite on Postgres deadlocked intermittently — eight `40P01`s in one
  run — because every test that exercised anything publishing a story wrote to
  seven tables, and autovacuum on `feed_snapshots` collided with the next
  worker's `migrate:fresh`. The tests that asserted on the feed were 43 of ~160
  files. Everything else was paying for rows it never read. (#1)

  The ask was a default that flips under `testing`. **Declined, on purpose.** A
  feed that silently records nothing in one environment breaks every feature
  test that renders a feed page, and env-flipped defaults are the "green in
  tests, empty in production" class of bug — the existing `verbs.strict: null`
  is a warning about that shape, not a model for it. What shipped instead is
  what Telescope, Pulse, spatie/laravel-activitylog and laravel-auditing all
  ship: a config key that is **on everywhere by default**, and runtime toggles
  that override it for one process.

  `storyfeed.recording.enabled` (`STORYFEED_RECORDING_ENABLED`, default
  `true`). Off, every `publish()` — the builder, `Storyfeed::record()`, a Story,
  a `PublishesToFeed` event, `->publish()` on a verb enum, a composite —
  composes its `Activity` and returns it **unsaved**: `uid` and `published_at`
  stamped, `exists` false, `id` null, so every call site stays
  source-compatible and Eloquent's own `exists` is the tell. No id is invented
  because an invented key can be handed to a foreign key. No party row is
  inserted for a string actor (parties resolve at association time, before
  `publish()` can decline — a muted suite that still inserts `feed_parties` is
  not muted), `ActivityPublished` is not dispatched, and Feedable models stop
  refreshing snapshots on save, which was the churn. Nothing throws. The
  development-time assertions still run: muted is not blind, and a quiet suite
  still catches a typo'd verb. Reads are untouched.

  `Storyfeed::stopRecording()` / `startRecording()` / `isRecording()`, and the
  scoped `withoutRecording(fn)` / `recording(fn)`, which restore the
  **previous** state — not the opposite one — including when the callback
  throws. Runtime state lives on the manager singleton, so it dies with the
  container between tests. **`Storyfeed::fake()` outranks the switch**: an
  explicit fake still captures with recording off, because a fake that honoured
  a global mute would fail `assertPublished()` for a reason nothing in the test
  file explains.

  Two traits in `Storyfeed\Testing`, picked up through Laravel's own
  `setUp{Trait}` convention: `RecordsStories` opts a class or a Pest directory
  back in (`uses(RecordsStories::class)->in('Feature/Feed')`) in a suite muted
  through `phpunit.xml`; `WithoutRecording` is the other direction. The whole
  recipe is two lines and no test is edited.

  A `recording` doctor check, because a switch left off in production is the
  quietest failure this package has — every feature keeps working and the feed
  simply stops. Warning outside `testing`; Info under it, so a suite whose feed
  assertions pass against zero rows is at least said out loud.

  Independently of all of the above, the testing docs now carry the Postgres
  note: `feed_snapshots` is high-churn by design, and a parallel suite should
  set `autovacuum_enabled = false` on the feed tables in test databases.

- **`roles` — a template may not name a role its activities never carry.** An
  operations portal was rendering a literal italicised "somewhere" inside its
  sentences. That is the `absent` placeholder doing exactly what it was built to
  do: a template named `:target`, the activities carry none, and the renderer
  politely printed the word rather than breaking.

  Which is the problem. A reader cannot tell "the target is unknown" from "this
  sentence should never have mentioned a target" — the authoring bug renders as
  **content**. Three checks already touched grammar without catching it:
  `Coverage` asserts a template exists, `AggregateTokens` validates aggregate
  tokens against axis pinning, `AggregateCoverage` covers clustered pairs.
  Nothing compared a **singular** template's tokens against the roles its
  activities actually have.

  Data-driven, like `Coverage` and for the same reason: reasoning about which
  roles an app's activities carry has been wrong in practice. **Two codes**,
  because the roles are not equivalent. `roles.always_anonymous` is Info for
  `:actor` — a null actor has a documented meaning, never conflated with a system
  actor, so the sentence still reads and this is reportage.
  `roles.never_carried` is a Warning for `:object`, `:target` and `:context`:
  their placeholders exist only so a template naming a missing role "still
  reads", which is precisely the behaviour that hid this for as long as it hid.

  Accumulated per **resolved template** rather than per pair, so a `*.*`
  catch-all naming `:target` is judged against everything it actually renders
  instead of being condemned by the first pair that lacks one. Only the **never**
  case is reported — a role carried by some activities is the placeholder earning
  its keep, and warning there would bury the finding. Closure templates are
  skipped rather than guessed at, and no Fix is offered: the remedy is authorial,
  and a stub here would be the wrong instrument.

  It is a debt rather than a discovery. Those rows sat inside a group this
  package started closing by default; they were visible on the dashboard
  yesterday and are behind a click now. Closing groups removed an app's ability
  to see its own broken sentences — the surface was doing this check informally,
  the package took it away, so doctor owes it deliberately.

- **The slot is the meaning.** The first image any consumer put in a snapshot
  was a dish photo, and the story was meant to LEAD with it rather than describe
  it. `FeedMedia` now carries four image slots — `icon`, `image`, `preview`, and
  `url` itself, which accepts a `FeedImage` as well as a string — and the slots
  are Activity Streams 2.0's own property names with AS2's own definitions. A
  photo object is `url` (the full image) plus `preview` (the derivative you paint
  in a list). Two URLs, on purpose: a single anonymous "media" field would have
  made every dense feed fetch the full image, and every renderer guess from the
  role what the picture was for.

  `FeedImage` is `src`, `mediaType`, `width`, `height`, `alt`. The snapshot
  carries the intrinsic facts and the resolver mints the `src` live, so nothing
  already recorded needs re-recording. Named arguments and fluent setters both
  work — `FeedMedia::make(url: $full, preview: $thumb)` or
  `FeedMedia::make($href)->preview($thumb)` — and the properties are
  `private(set)`, so the value is still immutable from outside.

  On the payload this is **`entity.media`, additive**: `null` when no slot is
  set (which is every resolver written before today), otherwise an object with
  all four keys. `entity.url` keeps its frozen string shape; when the resource
  is itself an image, `media.url` says so with its dimensions. On the AS2
  document each slot is a `Link` object carrying `mediaType`, `width` and
  `height` — the reason `Property` grew seven cases and `ns.storyfeed.dev` grew
  none. Degradation is unchanged: no snapshot, no resolver call, no media; a
  throw is reported and the entity arrives with nothing. What a grouped node
  does with its exemplars' previews is deliberately not designed yet.

### Changed

- **The hourly `storyfeed:curate` no longer walks all of history. Default
  behaviour changes on every install.** The schedule now runs
  `storyfeed:curate --window=2`, bounded by the new `storyfeed.curate.window`
  config value. Running the command by hand is unchanged: no flag still means
  the whole table.

  Why: the schedule registered `storyfeed:curate` with no arguments, and the
  command's `--window` default is "everything". So twenty-four times a day,
  forever, every install re-curated every activity it had ever recorded — about
  thirteen queries per activity at 10,000 rows, and worse as clusters grow,
  because the sweep is quadratic in cluster size rather than linear. One
  consumer generated 7,023,664 queries in a month, 98.8% of its database usage,
  against 1,546 requests and zero exceptions. Nobody was browsing the feed; the
  cron was the whole load.

  Why *two* days specifically: every axis this package ships keys on the day the
  activity was published (`:d`), so a cluster belongs to one day and only an
  activity published on that day can join it. A past day's cluster is closed —
  re-deciding it reaches yesterday's answer. Two days covers today plus
  yesterday, for timezone slop and late arrivals.

  **Read this paragraph before upgrading if you register a custom axis, or if
  you import history.** An axis whose key does not include `:d` has no closed
  clusters and needs a window wide enough to cover the age of activity that can
  still join a group — raise `storyfeed.curate.window`, or set it to `null` (or
  `0`) for the unbounded pass this package shipped before. And activities that
  never went through the publish path — a bulk import converged by
  `storyfeed:trickle`, or history predating an axis you have since added — are
  not curated by publish and may be older than any window: run
  `php artisan storyfeed:curate` with no flags after an import or an axis
  change, as `docs/backfilling.md` already told you to.

- **The noun rung no longer prints a number. Rendered output changes.** A group
  headline the rung generated used to read "Jasper Tey updated 2 terms sheets to
  current doctrine"; it now reads "Jasper Tey updated terms sheets to current
  doctrine". Same rows, same payload, different sentence — if a test or a
  screenshot of yours pins the old text, it changes.

  Why: in production that sentence rendered directly above a disclosure reading
  "Show all 5". The 2 counts sheets, the 5 counts acts, and nothing on screen says
  so. Two readers who knew the mechanism both read it as a bug, and a second
  reader reproduced the verdict independently on a 7-versus-9 case. The distinct
  count is the most truthful number available and the worst one to display. On
  the same screen a fully-pinned row with *no* number in the sentence, over
  "Show all 9", read perfectly. A sentence with no count over a counted
  disclosure reads clean; a sentence with a *different* count reads broken.

  The count survives only to select the plural form — "terms sheets" over "terms
  sheet", and in a three-form locale the right one of three — which is still a
  fact about how many there are. `count` and `distinct` in the payload are
  untouched; this is presentation, not contract. **Authored templates are
  untouched**: `:count` in your own aggregate grammar still prints and is still
  formatted by the renderer, at the end of the clause where an author puts it —
  the mid-sentence substitution the rung performs is what cannot carry a number.
  `FeedNoun::form()` is the number-free selection the rung now uses; `phrase()`,
  which used to produce "1,204 clauses", was kept at first for a caller that wanted
  the number said and then removed with the rename (see Breaking).

- **`aggregates` asks whether anything can actually read the pair.**
  `AggregateCoverage` warned for every clustered `(axis, verb)` pair with no
  aggregate grammar, regardless of whether any surface in the app would ever
  render that axis. A consumer got eight warnings on a `->live()` dashboard: five
  `object.*` and one `targets.*`, and live reads only `repeat` plus authored
  composites — so six of the eight templates it asked for by name could never
  have fired, and `--stubs` would have printed six unrenderable registrations.

  `Diagnostics\Reachability` reads each **registered** feed's declared mode, and
  a pair nothing can read is reported as `aggregates.latent` rather than as a gap
  to go fix. **Latent is not an all-clear and not silence**: the pair is still
  reported, under its own code, because a cluster forming with no template is
  worth knowing about and becomes a real gap the instant a surface changes mode.
  It carries no Fix, because printing an unrenderable stub is the exact harm
  being closed.

  It is only ever said when the registry can actually say it. With no feeds
  registered, or one feed that will not inspect, every pair reverts to the plain
  warning plus an `aggregates.reachability_unknown` note. **Caveats are emitted
  first**, so nothing below them can be read as a complete answer by someone who
  stopped at the first warning — silence that reads as coverage is the failure
  this check has already committed twice.

  Mode is a presentation default rather than a safety property, since any call
  site may override a feed's declared mode, so this only ever says "unreachable
  **as declared**", and says that out loud. `FeedBuilder::declaredMode()` joins
  `declaredVerbFilter()` as an `@internal` read-back seam; both exist because
  tooling has to see what a feed declared.

  **Known and not fixed**: the clustered query still selects winner rows only,
  while live mode reads every repeat row regardless of winner — so a
  live-readable repeat pair whose rows lost curation stays invisible. That is the
  mirror of the bug closed here, it is pre-existing, and it wants a failing test
  before a fix rather than more reasoning about a check that has now misled three
  times.

### Fixed

- **Feed timestamps carry microseconds. There is a migration to run.**
  `published_at` was created as a whole-second column, so two activities
  published milliseconds apart were tied in storage and the tiebreak — id, or
  a grouping hash — decided which came first. That is not a tiebreak problem.
  The chronology was discarded at write, before any tiebreak ran, and no
  ordering rule downstream could get it back. A consumer's audit surface asked
  "which happened first" of two renames in one second and got an answer that
  depended on how the feed was being read; another rewrote our ordering in
  their own code and got it wrong in a way that looked settled.

  Two halves, and both are required — the thing most likely to be half-shipped
  here is a wider column that changes nothing. The columns are `timestamp(6)`,
  and the Activity model writes through `Y-m-d H:i:s.u` (`Support\Chronology`),
  because Laravel's grammar format is whole seconds on every driver and a wider
  column filled through a narrower format is a change that looks shipped and
  does nothing. The format applies to every date column on the model, so
  `created_at`, `updated_at` and `deleted_at` widen with it. So does
  `feed_participants.published_at`, a copy of the activity's that exists to
  order by, and both timestamps on `feed_removals`, which the model's format
  writes and which MySQL would otherwise round `.7` up into the next second.
  Batches, snapshots, groupings, parties and meta are left alone: nothing
  orders by their timestamps and each is written by its own model.

  Three things that had to move with it, each a place a whole-second value was
  hiding in the read path. A bare Carbon bound into a `WHERE` is formatted by
  the grammar, not the model, so `published_at <= now()` would have compared
  `.000000` against a row at `.400000` and hidden it until the second turned
  over — every date bind in core now formats through the column's own format.
  `cursorPaginate()` stringifies a Carbon parameter through `__toString()`,
  whole seconds again, so `log()` now applies the same keyset predicate by
  hand and mints the same cursor with the value the row actually holds. And
  SQLite compares the column as text, which is chronological exactly when
  every value has the same shape — the migration pads legacy values to the
  new width there.

  **Publish and run the migration**: `add_precision_to_feed_timestamps`. On
  MySQL and PostgreSQL it widens the columns in place; existing rows keep
  `.000000`, and a row published later in the same second now sorts ahead of
  them, which is correct — it was published later. No `curate --rehash`:
  grouping pins the publication *day*, which microseconds do not move, and
  the suite asserts the hash of a whole-second row and a `.999999` row in the
  same day are equal. No `sync_token` bump and no cursor invalidation: a
  cursor minted before the upgrade says `12:00:00`, the row it came from now
  says `12:00:00.000000`, and both sides normalize so the position lands where
  it was minted — asserted for `log()` and for both grouped-mode predicates.
  Payload shape is unchanged; `published_at` on a node was already
  `toISOString()` with six fraction digits, they are just no longer zeros.
  MySQL ≥ 5.6.4, MariaDB ≥ 5.3, PostgreSQL always, SQLite always.

  What this does NOT do is change the tiebreak. The `live()`/`summary()` solo
  tiebreak already descends by id to match `log()` (v0.9.0, 2026-08-26); the
  group tiebreak `(bucket, hash) ASC` stays, because a hash carries no
  recency and reversing it would reorder every tied page while making none
  more correct. A tie is now a genuinely simultaneous pair, or a bulk import
  that stamped one instant across a batch, and inside one the order is stable
  and agrees with its own cursor — which is all a tiebreak can promise.

  The suite can now run against a real engine — `STORYFEED_TEST_DB=mysql` or
  `pgsql` with the connection in `STORYFEED_TEST_*` — and this change was run
  green on MySQL 8.4, PostgreSQL 18 and SQLite.

- **Curation re-decided every settled cluster on every publish, and the cost was
  quadratic in cluster size.** `CurateCluster::resettle()` — the sweep that
  upgrades a cluster's members when it crosses a threshold — selected "stale"
  members as `winner IS NULL OR winner = false` on the axis being examined.
  `false` is the correct settled state of a member whose winner is a
  higher-priority axis, but it is indistinguishable from "never decided", so
  for an axis that was eligible and lost on priority the sweep re-settled
  every member, on every publish and every `storyfeed:curate` pass, forever,
  and changed nothing. The docblock's *"once a cluster has settled this
  selects nothing"* was true only of the axis that wins. Eligible losers are
  the common case the moment a feed has any density: five actors uploading to
  five projects makes every member one.

  Measured on the publish path, which every consumer pays on every write, and
  on a full curate pass, as queries per activity:

  |                          | publish, before → after | curate, before → after |
  |--------------------------|-------------------------|------------------------|
  | 120 singletons           | 45 → 46                 | 11 → 8                 |
  | 5 actors × 5 targets × 1 | 49 → 44                 | 42 → 9                 |
  | 5 actors × 5 targets × 4 | 80 → 41                 | 132 → 9                |
  | 5 actors × 5 targets × 8 | 121 → 40                | 252 → 9                |

  Two changes, no schema, no config, no payload. `settle()` now compares the
  stamps to the decision before writing, so a settle that changes nothing
  costs one read instead of two writes (the one extra read on a brand-new
  activity's own settle is the singleton `45 → 46`). And "stale" on an
  eligible axis now means *no winner on that axis or any axis that outranks
  it* — decidable from the three states the column already has, which is why
  a settled loser stops looking stale and the sweep goes back to the
  amortized O(1) it claimed.

  The predicate assumes winners only move up, which is true while clusters
  grow and false after a delete or a composite claim. Those paths never went
  through the sweep and still do not; the comments where they settle members
  directly now say why, because the indirection looks like redundancy. The
  tests pin convergence before cost: a member stamped for a lower axis it
  genuinely earned is upgraded when a higher cluster becomes eligible, the
  inline sweep produces the same stamps as re-curating from scratch, a delete
  still downgrades survivors, and then one more member into a settled cluster
  costs the same at twelve members as at thirty-six. The harness that found
  the quadratic is committed under `workbench/bench/` so the next change to
  `CurateCluster` can see its cost, not just its correctness.

  `storyfeed:curate --rehash` is unchanged and remains the explicit "re-decide
  everything". The W108 window is now the convenience it was meant to be
  rather than the thing containing the quadratic term.

- **A summary page spent 290ms proving there was nothing to find.** `soloStream()`
  selects activities carrying no winning grouping row — legacy, imported, or
  awaiting the trickle — and it asked for that as a single antijoin over a
  predicate containing an `OR` and a correlated subquery. MySQL answered it by
  reading about five grouping rows per activity out of the clustered index,
  fifty thousand times.

  The shape of the cost is the part worth knowing: **that query is slowest
  exactly when your feed is healthiest.** On a fully curated database no
  activity is solo, the result set is empty, and `LIMIT 31` can only stop early
  if solos are *found* — so the better curated the app, the further it scans. It
  is also why a deep page is cheaper than the first one.

  The predicate is now expressed as the disjuncts of an antijoin, one per shape,
  so each probe is a covering index lookup on an index that already exists and
  the first match short-circuits the rest. No migration, no new index, no
  payload or config change. On MySQL 8.4 at 50,000 activities the first summary
  page goes from 689ms to 529ms; at 10,000 it goes from 217ms to 193ms.

  Two candidate indexes were measured and both rejected — one bought nothing
  because the optimizer short-circuits the `OR` and never executes the subquery
  it targeted, and the other the optimizer refused to choose without a hint the
  package cannot ship.

  `notSolo()` deliberately sits beside `winning()` and the two must agree: a new
  disjunct in one without its mirror in the other makes activities vanish from
  the read path. Nine tests pin the equivalence across eight grouping-row shapes
  in both read modes.

- **The summary page's group aggregate now reads a window of history, not all
  of it.** A group ranks by the `published_at` of its newest member, and
  `groupStream()` found that by joining every eligible activity to its winning
  grouping row on every page — on MySQL 8.4 at 50,000 activities, about 290ms
  of the page, and no index moved it. A cursor did not help: the cursor
  predicate is a `HAVING` over the aggregate, so page 100 cost what page 1 cost.

  The aggregate now runs over the newest 16×limit eligible activities first,
  then 256×limit, then unbounded. The window is exact, not approximate: every
  group whose newest member lies inside it appears with its true latest, and
  every group that does not ranks after every group that does, so a window that
  fills a page is a correct page. Under a cursor, groups with an eligible member
  newer than the cursor are excluded by an antijoin, and the page's groups are
  recounted in one bounded query. On the newsroom fixture the first window is
  enough on every page measured.

  MySQL 8.4, 50,000 activities, page size 30, median of five: page 1 goes from
  about 510ms to about 246ms, page 100 from about 450ms to about 173ms. The
  aggregate itself goes from 290ms to 6ms; what remains of the page is the solo
  query's proof that nothing is uncurated (115ms at page 1), which this change
  does not touch. No migration, no new index, no payload change. A `query()`
  callback now runs once more per page (the window's floor probe).

  `WindowedGroupStreamTest` walks whole feeds through both the windowed and the
  unbounded aggregate — summary and live, several seeds, scope and verb filters,
  same-instant ties, solos, soft-deleted and future-dated members, uncurated
  fallbacks — and asserts every page identical, cursors included.

- **`Date::use(CarbonImmutable::class)` made publishing impossible.** Laravel offers
  it as an application-wide setting, and an app that takes it gets `CarbonImmutable`
  back from every model date cast. `CarbonImmutable` does not extend
  `Illuminate\Support\Carbon`, so `Actions\AssignToBatch` — which reads
  `$activity->published_at` straight off the model and passes it on — raised a
  `TypeError` on the first publish:

      AssignToBatch::resolveOpenBatch(): Argument #2 ($publishedAt) must be of
      type Illuminate\Support\Carbon, Carbon\CarbonImmutable given

  Not a corner case: for those apps, nothing could be recorded at all. The four
  hints that receive a value from a model cast now take `Carbon\CarbonInterface`,
  which both classes implement, and every call they already made — `copy`, `gt`,
  `max`, `subMinutes` — was on that interface the whole time.

  It survived this long because **no test had ever set the date class**. One
  `beforeEach` would have caught it months ago; the suite is large and it was
  monolingual. There is now coverage for publish, batching, feed read and the
  stale-batch close under immutable dates.

- **A batch is announced once, not once per caller.** Closing was written twice —
  inside the publish transaction and again in the sweeper — and both copies read
  the row, wrote `closed_at`, then dispatched `BatchClosed` and bundled composites.
  Nothing made the *transition* the contended thing, so two callers arriving
  together both announced it. `Actions\CloseBatch` now issues an
  `open()->update()` and reports whether that statement affected a row; the
  database arbitrates and a stale reader loses quietly. A PostgreSQL 18 probe
  produced six events for three batches before and three after, in every run.
  MySQL and MariaDB are untested.

- **The public models declare their relation generics.** Every `morphTo()` on
  `Activity` (all seven roles), `Batch::actor()`, `Snapshot::model()`,
  `Grouping::activity()` and `Activity::groupings()` shipped without types. Our own
  analysis runs at level 5, where `missingType.generics` does not fire; consumers
  run Larastan at 6 or 7, where it does — so eleven relations were clean here and
  noisy in every app that installed the package. Docblocks only; no behaviour
  changes. The `cached*` relations were already annotated this way.

- **A resolver that throws for a whole class is now reported once per page, not
  once per entity on it.** `Support\LinkResolver` caught a throwing
  `feedMedia()` and called `report()` every time, and a resolver that throws
  almost never throws for one row — it reached for a panel, or the
  authenticated user, and a queued digest has neither. A worker rendering a
  hundred rows about one broken class wrote a hundred identical reports, and if
  the listener then failed, a hundred copies of its exception landed in
  `failed_jobs` with them. The first failure of a class is reported; every later
  entity of that class degrades in silence, and a SECOND broken class still
  reports, because the second class is news. (#9)

  **`LinkResolver::resolve()` is no longer static.** The dedupe needed a scope,
  and `once` is only right if the thing that remembers dies with the page —
  a static memo would have made the second digest about the same broken class
  report *nothing at all*, which is a different bug. So the class takes its
  scope where `ModelHydrator` takes its identity map: `NodePresenter::forPage()`
  holds one for the page it presents, `ActivitySerializer::activity()` takes one
  per document (threaded as an optional argument, because that serializer is
  resolved from the container and must not keep a memo between calls), and
  `CollectionSerializer` passes one across the page of documents it builds. A
  presenter run and a serializer run therefore never share one. Nothing else in
  the read path moves: a broken resolver still returns null, the entity still
  arrives labelled and unlinked, and the activity is still never withheld.
  Consumers calling `LinkResolver::resolve()` directly — it is a `Support`
  internal, and nothing in the payload contract names it — construct one first.

- **The package's own events now wait for the commit they describe, and a
  queued listener's job no longer carries the actor's hidden attributes.**
  `ActivityPublished`, `ActivityDeleted` and `BatchClosed` implement Laravel's
  `ShouldDispatchAfterCommit` — the rule `Listeners\PublishFeedActivity` has
  always stated for the consumer's event, applied to the package's three. With no
  transaction open nothing changes: dispatch is immediate. Inside a consumer's
  `DB::transaction()` the event waits for the *outermost* commit, and a rollback
  fires nothing. Before, `publish()` inside a consumer's transaction dispatched at
  a savepoint while the docblock said "committed", and the lazy batch close fired
  `BatchClosed` from *inside* the publish transaction, so a queued digest listener
  could run against a batch that was still open or whose close was rolled back.

  Separately, a queued listener's `CallQueuedListener` serializes the event as-is,
  and an Activity fresh from `publish()` carries the actor, object and target the
  builder associated — `$hidden` governs `toArray()`, not `serialize()`. One
  `ActivityPublished` job measured 6,760 bytes and contained the actor's email and
  `remember_token`. The events now shed loaded relations in `__serialize()` only,
  so the same job is 2,752 bytes and carries the Activity alone; a synchronous
  listener is handed the same object it always was, relations intact and at no
  query. Not `SerializesModels`, on purpose: re-fetching by key is exactly wrong
  for `ActivityDeleted`, and the worker's copy of a pruned row would throw.

  One consequence inside the package: the curation and composite-release
  listeners on `ActivityDeleted` now run after the commit too, by which point
  `forceDelete()` has reset its transient `isForceDeleting()` flag. Both actions
  now also read `exists`, which `SoftDeletes` clears on a hard delete before the
  event fires and never on a soft one, so a force delete inside a transaction still
  releases and cleans up as one outside it always did.

- **Force-deleting a `Feedable` no longer leaves grouping and participant rows
  pointing at activities that do not exist.** `InteractsWithFeed::forceDeleteFromFeed()`
  was a single bulk `forceDelete()`, and a bulk query fires no model events, so
  every `feed_groupings` and `feed_participants` row for those activities
  survived with a dead `activity_id`. It was the one hard-delete path with no
  opt-in in front of it — `replace()` defaults to soft, the trickle prunes only
  when asked — and it fires for every `Feedable` that is force-deleted. The rows
  now go in the same operation, before the delete, through a new
  `Actions\ForgetActivities` that does the bookkeeping `PruneActivities` and
  force-mode supersede were each doing inline. Still one bulk delete per chunk,
  deliberately: per-model deletes would buy the events back with a query per
  activity on exactly the path that exists to be fast.

  Existing installs may already carry orphans from this path. Nothing on the
  read path reaches a grouping or participant row except through a live
  activity, so they are inert; `storyfeed:prune` does not sweep them because it
  walks activities, not their rows. The `dangling` doctor check (above) counts
  them. `PruneActivities` and force-mode supersede now go through
  `ForgetActivities` too, so the three bulk hard-delete paths share one
  bookkeeping step rather than three copies of it; they already agreed on what
  that step was, and nothing about what any of them removes has changed.

## v0.9.0 — Grouping says which day, and a group speaks for its members (2026-08-26)

Cut because a consumer needed this work in production and had no released
version to require. The alternative was pinning a live portal to dev-`main`,
which puts an unreviewed package change into a client-facing deploy the next
time anything unrelated ships.

Every item below was found by somebody **rendering** the payload rather than
reasoning about it. Between two renderers and an operations vault they turned up
a destructive default that arrived by following the install instructions, a
promise the payload made and left every renderer to keep for itself, and an
ordering that reversed itself on a mode switch.

### Changed

- **Pruning in the trickle is now opt-in, and off by default.** This is the one
  that matters. An activity whose role could not be resolved was **deleted** by
  the scheduled worker, by default — and the documentation recommends running
  that worker every fifteen minutes, so the destructive behaviour was what an
  installer got by following the instructions and reading no further.

  A consumer found the cost. In their portal **every** activity their operator
  had performed carried an unresolvable actor, because their `User` was not
  `Feedable` — so an entire class of "things the operator did" was queued for
  removal by a worker whose documented purpose is snapshot convergence. Their
  standing rule is no pruning at all: it is an operations vault and they need it
  for audit. Soft deletes make it recoverable, but the rows leave the feed
  silently and retention force-deletes them later.

  An unresolvable role is nearly always a missing `Feedable`, which is a bug in
  the app, and **deleting the evidence of a bug is a poor way to report it**. So
  the default counts them instead: `unresolved` in the action's return and in
  `storyfeed:trickle`'s output, which names the likely cause in two short lines
  rather than one wrapped paragraph — a console that truncates a paragraph drops
  the half that names the fix, and the half that names the fix is the reason for
  printing anything. `storyfeed.trickle.prune`, or `--prune`, turns deletion back
  on for an app that genuinely wants it. The flag is read as "on or defer", never
  as "off", so passing nothing cannot override an app that switched pruning on in
  config.

  **The starvation that made deletion look necessary is handled rather than
  inherited.** An orphan can never gain a cached id, so it matches `uncached()`
  forever, and a standing population of them would fill a limit-sized page every
  run and starve every newer row behind it — which is exactly why deleting them
  looked like the tidy answer. A run that steps over an orphan now keeps
  fetching, excluding what it has already examined, until it has done `limit`
  real snapshots or reached a bounded ceiling of five times `limit` rows
  examined. The ceiling is what stops a table that is entirely orphans from
  turning one run into a full scan. There is a test for precisely the case:
  three orphans, one good row, a budget of two, and the good row still gets
  snapshotted.

- **The solo tiebreak now descends, matching `log()`.** `soloStream()` ordered
  `published_at desc, id ASC` while `logPage()` has always ordered
  `published_at desc, id DESC`. Two activities published in the same second came
  back one way round in `log()` and the other way round in `live()` — nothing
  nondeterministic, an exact **reversal** on a mode switch, which is why a
  consumer's rename test flipped rather than flickered when they turned grouping
  on. On an audit surface "which happened first" is the question, and rows
  sharing a timestamp are routine on seeds and bulk imports. The cursor
  comparison flips with it: `id <` where it was `id >`.

  **Groups keep ascending**, and the first attempt at this flipped them too,
  which was wrong and the suite said so within a minute. A group's tiebreak is
  (axis, hash): arbitrary-but-stable naming, not recency. Reversing it reorders
  every tied page — the `actors` group and the `repeat` group swap places —
  while making no page more correct. `rank` sorts every group before every solo
  at a shared timestamp, so the two streams are never tiebroken against each
  other and each only has to agree with its own SQL and its own cursor. A
  tiebreak that carries no meaning should not be churned for symmetry with one
  that does.

  Reaching the branch at all meant deleting the grouping rows in the test: an
  ordinary recorded activity carries a winning grouping row, so in a grouped mode
  even a lone one is read as a group of one. The solo branch belongs to imported
  rows, rows predating the install, and rows awaiting the trickle — which is also
  exactly where same-instant ties cluster, because a bulk import stamps a whole
  batch with one timestamp.

### Added

- **A group node carries its pinned roles as singulars** (additive).
  `aggregateTokens('repeat')` lists `:actor` as safe — the axis key pins actor
  identity, so it is homogeneous by construction — and `safeSingularFallback()`
  admits a singular template on that basis. But `groupNode()` emitted roles
  **only** as exemplar lists, so a renderer meeting `:actor` had to know to reach
  into `exemplars.actors[0]`.

  Two renderers met it and handled it differently. The Vue one quietly
  reconstructs the singular; another renderer drew the **anonymous**
  branch — "The link sent to Someone was opened 5 times", sitting directly above
  five member rows naming the recipient correctly, on an audit vault. A promise
  the payload does not keep is the payload's bug, and "Someone" is a shrug with
  the authority of a fact.

  Group nodes now carry `actor`, `object`, `target` and `context` alongside the
  exemplar lists. The guard is deliberately belt-and-braces — pinned by the
  registry **and** one distinct entity in fact — because a custom axis declares
  its own pins, and a mis-declared one must degrade to the exemplar list rather
  than name one member on behalf of all of them. Additive: new keys on group
  nodes, nothing changed on activity nodes, so a renderer that ignores them
  behaves exactly as before. The frozen-shape contract test was updated
  deliberately, which is the only reason it exists.

- **`:verb` is a pinnable token.** It needs one field rather than an identity
  pair, and the verb is in four of the five inferred axis keys, so every member
  of such a group shares it by exactly the construction that makes `:actor` safe
  on `repeat`. Its absence from `Field::PINNABLE` was an omission, not a
  decision, and it under-claimed twice: an aggregate template naming the verb was
  refused for a group where naming it was simply true, and a renderer meeting an
  ungrammared group could not ask whether the verb was sayable — so it said
  "31 activities" where "31 clause.added activities" was available and honest.

- **`->data()` takes a typed DTO and stores a plain array.**
  `->data(LinkFetch::from($request))` with a spatie/laravel-data object, or
  anything else `Arrayable`. `FeedEntity` has accepted `Arrayable` for snapshot
  data since it was written; the activity's own payload had not, so the two
  halves of "describe this in a DTO" disagreed depending on which side of the
  seam you were on.

  The doctrine is the verb ladder's, applied to data: **the typed thing is an
  authoring convenience and storage stays plain.** An activity recorded from a
  DTO is byte-identical to one recorded from the array that DTO produces, which
  is what the first test asserts and the reason it is the test worth having — a
  DTO can be introduced or removed later with no migration, and no renderer can
  tell which was used. Nothing downstream learns a type: the payload still hands
  `data` over uninterpreted. Widened on both authoring surfaces, since a verb
  enum's `->data()` forwards to the builder's and a signature that disagreed with
  the thing it forwards to is a trap for whoever finds the shorter one first.

### Also

- **The grouping day is cut in a named zone, and it is written down because
  nothing on screen can say which one it was.** The `d` segment of an axis key is
  `published_at->toDateString()` — the application's zone, at publish time. A
  renderer's day headings are cut in its **display** zone, at read time. When
  those disagree the **group** wins: a burst straddling midnight in the reader's
  zone stays one group under one heading, because its members were bound together
  before any renderer had a zone to have an opinion in.

  A consumer proved it with seven opens of one link either side of midnight in
  Ontario — four on the 26th locally, three on the 27th, all seven the 27th in
  UTC — rendering as one group under "Today" with over half of it belonging to
  yesterday. The rows are ordered, the count is right, and the run reads as
  today's. There is nothing to notice, which is the entire reason the note
  exists.

  Not fixed, and deliberately: the grouping day is a publish-time value written
  into a hash, and it cannot know a read-time zone that may differ per reader.
  Making the two agree means taking the day out of the key, which is a different
  design with different costs and not one to adopt in passing. What an app can do
  is set `app.timezone` to the zone its feed is read in, so both cuts land in the
  same place — storage is unaffected either way, since only the derived date
  string reads the zone.

## v0.8.0 — Feed classes, and a scope that cannot leak (2026-08-23)

**The first stable tag.** The `v0.8.0-alpha.2` pre-release carried an earlier
draft of these notes; this section is that release plus the twenty-odd commits
that landed after it. The `v0.8.0-alpha.1` notes stay where they are, below.

The alpha.1 lane shipped the allowlist half of audience scoping. This one ships
the SCOPE half — the half that fails open — plus the two places a scope could
already be escaped entirely: a `query()` callback's `orWhere`, and an AS2.0
route that never had a scope to begin with.

### Removed

- **The AS2.0 collection route, `GET {prefix}/feed`.** It ran
  `Activity::query()->published()->cursorPaginate()` — **every published activity
  in the system**, unscoped, with no verb allowlist and no named feed behind it.
  An app that switched the AS2.0 routes on exposed its whole activity table over
  HTTP, in a package whose entire v0.8 milestone is about deciding who may see
  which verbs. The route predated named feeds and was never reached by them: it
  built its own query, so neither the allowlist nor the `query()` nesting change
  above ever applied to it.

  It was removed rather than scoped or documented. There is no way to make it
  safe without deciding **which named feed backs it**, and that is a design
  question rather than a patch — while it is open, a firehose nobody can switch
  on cannot leak. It returns when the question is answered.

  The single-activity route `GET {prefix}/activities/{uid}` **stays**: it is
  addressed by an unguessable ULID rather than enumerable, and `published()`
  gates it.

  **Serializing a collection is unaffected.** `Serialization\CollectionSerializer`
  still emits `OrderedCollection` / `OrderedCollectionPage` with `partOf`, the
  opaque `next` cursor and no `totalItems` — the shape is AS2.0 roadmap work and
  none of it was the problem. Its `feed(?string $cursor, int $limit)` method,
  which built the unscoped query, is replaced by
  `collection(CursorPaginator $page, string $iri, ?string $cursor = null)`: the
  activities and the IRI both come from the caller now, so the class has no way
  to reach past what it was handed. Coverage of the collection shape moved from
  the HTTP tests to `CollectionSerializerTest`, against the serializer directly.

### Added

- **`Storyfeed\Feed`** — one class per audience, the declarative form of a named
  feed. The subject is a typed **constructor** parameter and `CustomerFeed::make($order)`
  is the only way in, so PHP itself refuses to build an unscoped feed; nothing in
  the package has to enforce it. `define()` declares what the feed is about
  (verbs, mode, limit) and must not touch constructor state, because
  `storyfeed:doctor` reads it without being able to supply a subject; `scope()`
  binds what only a request can supply. Closures remain first-class and both
  forms compile to one registry. See `docs/feeds.md`.

  A closure preset can carry the allowlist; it cannot carry the scope, because it
  runs at boot before any subject exists. The two halves fail in opposite
  directions and only one fails safe: forget the allowlist and a customer sees
  too little, forget `->involving($order)` and a customer sees **every order in
  the system**, correctly verb-filtered and entirely plausible. That asymmetry is
  the whole reason this class exists.

- **Scope is locked once bound.** Re-binding a role on a scoped Feed —
  `->context($someoneElse)` — throws rather than silently swapping the scope the
  surface was built on. Narrowing stays open: another `only()`, a `query()`, a
  different mode. `only(A)->only(B)` was already `A ∩ B`, so the allowlist half
  came free. **Only Feed classes lock anything** — plain builders, closure
  presets and `$model->storyfeed()` are untouched.

- **`make:feed`** — generates a Feed with its typed constructor already written,
  which is the step people skip and the step the guarantee rests on.
  `--from-doctor` writes **one** class with the undecided verbs commented out:
  one feed per verb would have been a restricted feed naming its verb, which
  `FeedCoverage` counts as decided, so the generator would have turned the check
  green while nobody decided anything. The generated file deliberately cannot
  make the check pass.

- **`Exceptions\FeedMisconfigured`** — the four ways a Feed class can be wrong,
  each naming the fix: a subject feed reached by name, a Feed that takes a
  subject and never binds it, a re-bound role on a locked scope, and a
  registered class that is not a Feed.

- **A PHPStan rule for `Feed::make()`.** `CustomerFeed::make()` with no arguments
  was only ever an unconditional runtime `ArgumentCountError`: `make()` forwards
  variadically to a reflected constructor — it has to, because the constructor
  varies by subclass and that variance is the feature — so an analyser saw a
  variadic and said nothing. `Storyfeed\PHPStan\FeedMakeArityRule` resolves the
  static call against the constructor it will actually reach and checks arity
  where the call is written. Apps get it automatically through
  `phpstan/extension-installer`; no configuration. Arity only — argument types
  are already PHPStan's business. Nothing about the runtime changed.

- **`Testing\FeedAudience`** — "this feed cannot render this verb", as an
  assertion in the app's own suite: `assertRefuses('customer', 'order.margin_note')`,
  `assertAllows()`, `assertAllowsOnly()`. An app adopts named feeds because it
  fears leaking an internal verb to a customer-facing surface, and until now the
  only thing standing between that fear and production was a registration in a
  service provider nobody re-reads.

  It is a different question from the `feeds` doctor check, and both are worth
  asking. `FeedCoverage` asks whether every verb is **decided** — named by
  somebody's allowlist or denylist — which is vocabulary hygiene, answered across
  the whole registry, and can be entirely green while the customer feed renders
  `order.margin_note`, because being denied in the *admin* feed counts as decided.
  This asks whether **this** feed shows **this** verb.

  It reads the feed's **declaration** rather than its rows, through the same
  `inspect()` seam doctor uses — so one class works identically under
  `Storyfeed::fake()` and against real tables, and can inspect a subject feed
  whose constructor a test cannot satisfy. The empirical form (publish the verb,
  read the feed, assert it is absent) was rejected: it passes vacuously whenever
  the fixture happens to lack the verb, which is the normal case for precisely
  the verb you are afraid of.

  Underneath it, `VerbFilter::admits()` — the PHP twin of `applyTo()`'s SQL, with
  a parity test over eight presets and seven verbs so the two cannot drift.

- **`storyfeed:demo` — a seeded demo tenant, so a demo never needs production
  data.** The position it makes practical: **a feed is PII from its first row,
  and this package will never ship a redactor.** Snapshots are written at publish
  time, so redacting a feed for a screenshot means either rewriting history or
  filtering at presentation — and the second is the one thing the read path must
  not do. Worse, redaction fails open: it protects the field you remembered, and
  the field you forgot is the one on the projector.

  ```bash
  php artisan storyfeed:demo --days=30 --seed=4    # reproducible history
  php artisan storyfeed:demo --fresh               # clear the last one, seed again
  php artisan storyfeed:demo --clear               # remove it all, seed nothing
  ```

  It publishes through `Storyfeed::activity()` like application code, so party
  resolution, snapshotting, grouping and inline curation all really run — a demo
  that shortcut the write path would be showing an audience code nobody executes.

  **The whole cast is Parties**, not application models: no migrations, no
  factories, no domain coupling, so it seeds identically in any app. Entities are
  properly typed (`Person`, `Organization`, `Document`, …) so the AS2.0 surface is
  part of the demo rather than a page of `Service` nodes. What the trade costs is
  documented rather than hidden — every entity shares the `storyfeed.party` morph
  alias, so a seeded demo cannot show type-keyed grammar or a link resolver
  pointing at real records; pass your own models to `DemoSeeder` if you need them.

  **Deterministic**: the same `--seed` produces the same feed down to the minute,
  so a demo can be *rehearsed* and a screenshot in a doc still matches what a
  reader seeds tomorrow. Randomness is an LCG carried on the screenplay rather
  than `mt_rand()`, so seeding cannot disturb anything else in the process.

  **The days are shaped, not sampled.** A uniformly random feed reliably produces
  a wall of solo nodes, because grouping needs a burst of the same verb by the
  same actor on the same day to have anything to collapse. Each day composes a
  morning upload burst (repeat), a comment thread (actor collapse), an afternoon
  of task closing (target collapse) and scattered singles. One seed fills a world
  feed, a context feed and an actor feed.

  **Teardown is the half that has to be trustworthy.** Every seeded verb carries
  a `demo.` prefix and `--clear` matches on that and nothing else — no truncation,
  no JSON path expression, no "delete everything published before X". It cannot
  reach a row your application published, on any driver, and a test pins that by
  publishing a real activity, seeding, clearing and asserting the real row
  survives. The prefix is visible in dev tools and invisible in the rendered
  headline. Production is guarded by Laravel's own confirmation, so it behaves
  like `migrate:fresh`.

  **Seeding and rendering are two opt-ins**, and the second is easy to miss in
  the worst way: `config('storyfeed.demo.enabled')` registers the demo grammar at
  **boot**, and without it the feed you just seeded renders group nodes with
  empty headlines in every process that is not the seeder. The command warns when
  it seeds with the flag off. Off by default, because these verbs in an app's own
  registry are noise in doctor's feed coverage.

  See `docs/demo-data.md`, including what seeding does *not* solve: it makes the
  feed safe, not the rest of the application.

### Changed

- **`query()` callbacks are now always nested — a top-level `orWhere` can no
  longer widen a feed.** This is a behaviour change, and it changes emitted SQL.

  Callbacks registered with `FeedBuilder::query()` were applied at the top level
  of the candidate query. Because AND binds tighter than OR, a callback whose
  first move was `orWhere` became a *sibling* of everything the builder had
  already applied, and the read compiled to:

  ```sql
  where (published and involving and theirs) or (their other thing)
  ```

  An app could therefore surface **unpublished (including scheduled-for-later)
  activities**, or activities **outside the scope it asked for** — another
  tenant's, another model's — from a feed that read as correctly scoped in PHP.
  Nothing in the page announced it: the payload was well formed, the counts were
  internally consistent, and the extra rows looked like ordinary feed entries.

  This was a bug rather than a feature. `query()` is documented as the way to
  *narrow* the candidate activities; there has never been an intended way to use
  it to widen past `published()` or past the role scope, and no page shape
  depended on the escape. It predates the v0.8 feeds work.

  v0.8.0-alpha.1 already nested callbacks, but **only when a verb allowlist was
  active** — so whether your callback was safe depended on whether some other
  part of the feed happened to call `only()`/`except()`. The nesting is now
  unconditional.

  **What changes in the SQL.** A feed with no `query()` callback is byte-for-byte
  unchanged. A feed whose callbacks only ever AND gains one pair of parentheses
  around them and is unchanged in meaning — `and not "verb" = ?` becomes
  `and (not "verb" = ?)`. A feed whose callback used a top-level `orWhere` changes
  in meaning, which is the point: the OR is now confined to the group the
  callback built, and that group AND-s against the publish gate, the role scope
  and any verb allowlist. `query()` can narrow a feed and can never widen it.

  If you were relying on the old shape to deliberately reach past a scope, the
  supported way is a second feed read, or a `query()` callback that names the
  wider set inside its own closure. Nothing else in the read path moved.

- **`storyfeed:doctor` now reads a single `verb()` as a restriction rather than
  an open feed.** `FeedCoverage` inspected `verbFilter()`, which only
  `only()`/`except()` populate — so a preset written as `->verb('confirm')`
  looked wide open: it classified nothing, and a typo in it hid the real verb
  exactly as a typo'd allowlist entry does, with neither reported.

  Closed through the existing seam rather than by reading the same state a second
  way: `FeedBuilder::declaredVerbFilter()` folds the single verb in as an allow
  rule — identical semantics, the same equality in the same SQL — so `mentions()`,
  `literals()` and `admits()` all keep working and no consumer has to remember to
  ask about `verb()` separately. `admits()`/`isVerbRestricted()` and
  `Testing\FeedAudience` go through it too.

- **A `--only=` name that matches no check is now a warning, not silence.**
  `--only=grammer` ran nothing and reported nothing, which reads as a clean bill
  of health: an app gating CI on `--only=` got a green build from a check that
  never executed — the vacuous pass the testing helpers refuse by design, sitting
  in the diagnostic layer itself.

  A finding rather than a throw, deliberately. The registries guarded below are
  called once at boot with literals; `doctor()` takes runtime input that may
  already be whatever an operator typed after `--only=`, and killing a scheduled
  health check would be a worse bug than the one being closed. It is also the
  rule Doctor already lives by one level down — a check that throws becomes a
  finding rather than taking the run with it. **Warning** severity, because that
  is the entire fix: an Info would leave the build green and the vacuous pass
  alive, with a line in the report that merely *looks* like the system noticed.
  The message lists the valid names. Tested through the exit code under
  `--fail-on=warning`, which is what proves the bug closed rather than annotated.

- **Doctor names the ungrouped rows the trickle can no longer reach.** The silent
  half of a two-command trap, both commands individually correct. An app that
  bulk-inserts history has no grouping rows; `storyfeed:trickle` is what converges
  them, but it only looks at `uncached()` activities and `storyfeed:rebuild`
  caches every one of them. Run rebuild first and the import is ungrouped forever
  — a wall of solo nodes — while doctor reports a **clean** backlog, because the
  backlog counts uncached entities rather than missing groups. A trap that is
  silent in the exact tool an adopter runs to check their migration is the worst
  shape a trap can have. The finding names the way out (`storyfeed:curate --rehash`)
  and the sequence that caused it.

  It asks the strategy rather than counting absence. Under the shipped axes every
  activity groups — `repeat` requires no roles, so even a bare verb emits a hash
  — but `NullStrategy` ships and `grouping.strategy` is swappable, so an app that
  turned grouping off has a whole table of legitimately ungrouped rows. Screaming
  at those would get the check disabled and take the real signal with it. Absence
  is the alarm's size, a bounded re-run of today's strategy is its evidence, and
  the message quotes both numbers rather than extrapolating one from the other.

### Fixed

- **`FeedBuilder::for()`'s tombstone taught an API that never shipped.** Its
  message pointed at `CustomerFeed::involving($model)` / `::context($model)` —
  the role-named entry API drafted and then discarded in favour of `::make()`.
  Two docblocks carried the same discarded draft. A test now extracts every
  `Class::method()` and `->method()` reference from both tombstone messages and
  asserts each one resolves, so a tombstone is free to be rewritten and unable
  to lie. It matters where it stands: a tombstone is what a person reads when
  they are already confused.

- **Five registries accepted a list where they document a map, and each one
  failed silently in its own way.** `Storyfeed::verbs(['order.placed'])` — the
  list form instead of the documented map — registered the **integer `0`** as the
  verb and `order.placed` as its activity type, which `normalizeTerm()` then
  preserved verbatim, because extension types must round-trip. The app ends up
  with a vocabulary doctor believes in and `verbs.strict` rejects every real verb
  against. All five now throw, and each message names the map form and the enum
  form, because a message that cannot show the right call is not worth throwing:

  - `verbs()` — the case above.
  - `grammar()` — the same bug in its quietest form: key `0` matches no
    `(type, verb)` pair that will ever be asked for. Every headline stays null,
    nothing throws, and doctor reports the grammar as **missing** — pointing at
    the templates the developer is looking straight at.
  - `aggregateGrammar()` — the same, for the collapsed forms.
  - `icons()` — the same.
  - `objectTypes()` — key `0` is not a morph alias, so a list registers a mapping
    nothing ever asks for: activities serialize with no AS2.0 object type and the
    JSON-LD reads as merely under-specified rather than misconfigured.

  Found by writing tests for `FeedAudience` and hitting the first one, then by an
  audit for the shape; the fifth was found only by that audit. It is the argument
  for fixing rather than documenting: nobody can be relying on this, and it bites
  on day one. The `@param` key type on `verbs()` was corrected to `array-key`
  alongside — PHPStan was right that the guard contradicted the annotation, and
  the cost of that lie was the bug.

- **`Storyfeed::verbs(SomeEnum::class)` throws when the enum is not a `FeedVerb`.**
  The class-string form returned `[]` for an enum that forgot
  `implements FeedVerb` / `use AsFeedVerb`, and for a class-string that does not
  exist at all — registering **no** vocabulary, silently. Doctor then reported
  `verbs.undeclared`, which reads as "you have not declared a vocabulary yet" to
  someone who just did, on the line above. Both cases now name what is wrong and
  both accepted forms.

### Also

- `storyfeed:doctor` findings that name a feed now carry `file:line`. Closures
  reflect too, so both forms get it; the class form's advantage is a stable
  identity that survives someone reordering the provider array.
- `README.md` states the pre-1.0 reality plainly — not announced, breaking
  changes without a deprecation cycle, pin a commit rather than a range — and
  carves out the two things that do not move: the payload contract and the MIT
  commitment.
- The README's code is pinned by a test: a rename now fails a build instead of
  reaching a stranger. It is the most-copied artifact in the project and the one
  nobody re-reads after renaming a method — the same reasoning as the `for()`
  tombstones. Behaviour, never string-matching: each test *executes* the calls in
  the shape the README teaches them, so a wording change is free and a rename is
  not. Verified non-vacuous — renaming `PendingActivity::by()` fails 7 of the 10.
- The suite runs under `--parallel`. `ContextDocumentTest` called a helper defined
  in `SerializationTest.php`, which works only when both files load into the same
  process, so `vendor/bin/pest --parallel` failed on it and neither file could be
  run alone. Pre-existing, and it cost a confusing minute every time someone
  iterated on the AS2 layer. `serialize_one()` moved to `Pest.php`.

## v0.8.0-alpha.1 — audience scoping (2026-08-18)

The first tag since `v0.6.0-alpha.1`. It carries two milestones: the v0.7
authoring-DX work, which was written but never tagged, and v0.8 audience
scoping. There is no separate v0.7 tag — the work is in this one.

### Added — audience scoping (v0.8)

- **`Storyfeed::feeds([...])`** — named feed presets, declared once at boot in the
  same shape as grammar/axes/verbs/icons/stories/checks. Entered via
  `Storyfeed::feed('customer')` and `$model->storyfeed('customer')`; an unknown
  name throws `Exceptions\UnknownFeed` rather than falling back silently.
- **`only()` / `except()`** on any `FeedBuilder` — verb allow/denylists taking
  strings, `FeedVerb` cases and backed enums in one list, with trailing-`*`
  prefix wildcards. Unknown verbs never throw; repeat calls **intersect**, so a
  preset cannot be widened downstream.
- **`Diagnostics\Checks\FeedCoverage`** — every verb must be *decided*: named in
  the allowlist or denylist of at least one **restricted** preset. An open preset
  classifies nothing. The verb universe is `registeredVerbs()` ∪ verbs actually
  recorded, because the leak case is the verb nobody declared. Warning severity,
  so `--fail-on=warning` is the CI guardrail.

Additive throughout: the payload contract does not move, and an app that never
calls `feeds()` emits byte-identical SQL and sees no new findings. Group counts
and the distinct-role counts behind ":actors and 3 others" recompute **inside**
the filter. It filters events, not fields — recording discipline stays
load-bearing. See `docs/feeds.md`.

## v0.7 — authoring DX (released as part of v0.8.0-alpha.1)

### Added

- **`Storyfeed\Story`** — one class per activity type, compiling down into the
  existing registries. Authoring one activity type went from seven places to one
  file. Ad-hoc forms (`StoryDefinition`, `'type.verb' => [...]`) for cases where a
  class is ceremony. See `docs/stories.md` and `docs/upgrading-to-stories.md`.
- **`make:story`** — generates a Story, reading the object and verb from the
  `{Object}Was{Verbed}` convention and writing both into the file. `--from-doctor`
  scaffolds one per unauthored pair doctor observed.
- **`Contracts\PublishesToFeed`** — domain events publish to the feed via one
  interface-registered listener. See `docs/publishing-from-events.md`.
- **`Storyfeed::doctor(): Report`** — findings as data. `storyfeed:doctor` gains
  `--json`, `--stubs` (paste-ready registrations), `--only=`, `--list` and
  `--fail-on=`. `Storyfeed::checks([...])` registers app checks.
- **`storyfeed:stories`** — the publish-site inventory: what publishes, and what
  is declared but does not.
- **`storyfeed:cache` / `storyfeed:clear`**, registered with `php artisan
  optimize` and `optimize:clear`.
- **`GrammarCoverage::assertCoversPossibleAggregates()`** and
  **`StorySurface::assertNoUnwiredSurface()`**.
- `Axis::requiredRoles()` / `appliesToRoles()`, `StoryfeedManager::axesApplicableTo()`
  and `possibleAggregatePairs()` — axis applicability derived from the compiled
  recipes rather than reasoned about.
- New doctor checks: `freshness` (nothing published in N days), `surface`
  (declared surface that publishes nothing), `manifest` (a stale story cache).
- `storyfeed.grammar.strict` — publishing a `(type, verb)` with no headline throws
  in local/testing, like `verbs.strict`. Production is never gated.

### Changed

- `storyfeed:verbs --used` now renders the same `VerbDrift` check doctor uses, so
  the two commands cannot disagree.
- `verbs.undeclared` warns only once an app has declared a vocabulary, and dead
  vocabulary is reported only for app-declared verbs — reporting the 29 shipped
  defaults buried the signal.


All notable changes to `storyfeed` will be documented in this file.
