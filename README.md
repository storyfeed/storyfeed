<p align="center">
<a href="https://storyfeed.dev/">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/storyfeed/storyfeed/27dd4c0416c31d92f86fdcbfe72d5edad4056a60/art/storyfeed-header-dark.svg">
    <img src="https://raw.githubusercontent.com/storyfeed/storyfeed/27dd4c0416c31d92f86fdcbfe72d5edad4056a60/art/storyfeed-header-light.svg" width="328" alt="Storyfeed">
  </picture>
</a>
</p>

# Storyfeed — Activity Feeds for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/storyfeed/storyfeed.svg?style=flat-square)](https://packagist.org/packages/storyfeed/storyfeed)
[![GitHub Tests Action Status](https://github.com/storyfeed/storyfeed/actions/workflows/run-tests.yml/badge.svg)](https://github.com/storyfeed/storyfeed/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/storyfeed/storyfeed.svg?style=flat-square)](https://packagist.org/packages/storyfeed/storyfeed)

> **Payload v1 is stable.** Its node contract changes additively within payload
> major 1. The package is pre-1.0: PHP APIs, config keys and database columns
> may still change. See the [payload reference](https://docs.storyfeed.dev/reference/payload-contract).

Storyfeed records activities from your Laravel application and reads them back
as a feed: the pattern behind GitHub's dashboard, Slack's activity and social
timelines generally, popularized by Facebook's News Feed in 2006.

<picture>
  <source media="(prefers-reduced-motion: reduce) and (prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/storyfeed/storyfeed/7347b33f7ed7bdc3f551de22baa79d8f7075d229/art/samples/showcase-dark.png">
  <source media="(prefers-reduced-motion: reduce)" srcset="https://raw.githubusercontent.com/storyfeed/storyfeed/7347b33f7ed7bdc3f551de22baa79d8f7075d229/art/samples/showcase-light.png">
  <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/storyfeed/storyfeed/7347b33f7ed7bdc3f551de22baa79d8f7075d229/art/samples/showcase-dark.svg">
  <img src="https://raw.githubusercontent.com/storyfeed/storyfeed/7347b33f7ed7bdc3f551de22baa79d8f7075d229/art/samples/showcase-light.svg" width="800" alt="A Storyfeed feed growing, top first: a booking, then its person, a key-value card and a photo; three volunteers joining fold into one grouped row; photos arrive live and regroup with thumbnails. The camera pulls back: the whole feed is the picture in a row that reads You looked at Storyfeed's README, above earlier looks by others. Someone else's look arrives above yours, still typing, and the camera dives into its typing dots, then cuts back to the opening feed.">
</picture>

Every frame is real output from activities recorded through this package.
Ships with Blade, Vue and React kits in [storyfeed/ui](https://github.com/storyfeed/ui).

Storyfeed grew out of sixteen years of rough implementations across production
applications, where many gaps were left unsolved. This package revisits that
pattern and rebuilds its architecture from scratch, to close those gaps and edge
cases and to align with the W3C's
[Activity Streams 2.0](https://www.w3.org/TR/activitystreams-core/) specification.

## Running a database cell

The suite runs on SQLite by default. CI also runs it on MySQL, PostgreSQL and
MariaDB. To run one of those locally, set `STORYFEED_TEST_DB` (`mysql`,
`pgsql` or `mariadb`) and the `STORYFEED_TEST_*` connection variables
`tests/TestCase.php` reads. On a cloud agent, `.agents/setup` starts local
servers and writes an environment file for each engine:

```bash
set -a; . ~/.storyfeed-pgsql.env; set +a
vendor/bin/pest --parallel --processes=4
```

Use `~/.storyfeed-mysql.env` or `~/.storyfeed-mariadb.env` for the others.
Debian ships MariaDB as its MySQL server, so on an orb the mysql cell runs
against MariaDB. Only CI runs against MySQL 8 itself.

## Storyfeed is a side effect

Your own domain events are the source; the feed is one subscriber. Publish from an app event that implements `Storyfeed\Contracts\PublishesToFeed`. Never put business logic in a listener on `ActivityPublished`, `ActivityDeleted` or `BatchClosed`: they fire only when feed rows change, so not while recording is off, under `Storyfeed::fake()`, or for an idempotent duplicate. Use them for feed presentation only. `storyfeed:doctor` warns about app listeners on them.

## Documentation

Installation, recording, reading, grouping and the payload contract are documented
at **[docs.storyfeed.dev](https://docs.storyfeed.dev)**, which tracks `main` and
changes with it.

- [Composing feed entries](https://docs.storyfeed.dev/cookbook/composing-feed-entries) — the procedure and rules for adding a new kind of entry: headlines, labels, actors, bodies, groups and audiences
- [Roadmap](ROADMAP.md) — what is built and what is in progress
- [Changelog](CHANGELOG.md)
- [Versioning and support](https://docs.storyfeed.dev/project/versioning-and-support) — what each release may change, and how long it is supported
- [The MIT pledge](https://docs.storyfeed.dev/project/mit-pledge) — core and the UI kits stay MIT, with no gated features

## Credits

- [Jasper Tey](https://github.com/jaspertey) / [Tey Labs](https://teylabs.com)
- [All Contributors](../../contributors)

### Image presentation metadata

The body envelope's `$meta` carries rendering choices. On an Image body,
`$meta.size` is one of `thumbnail`, `inline`, `card`, `feature`, or `full`:
`Image::make($url)->size('card')`, or `->withMeta(['size' => 'card'])`.
Unknown names throw `InvalidArgumentException` listing the accepted values.
An absent key means `full` unless the rendering kit supplies a feed default.
An explicit `full` overrides that default. The kits own the lengths and keep
pictures uncropped. This is additive metadata; Image stays at payload version 3.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
The [MIT pledge](https://docs.storyfeed.dev/project/mit-pledge) promises it stays that way.
