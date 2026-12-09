# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
# Run all tests
vendor/bin/pest

# Run a single test file
vendor/bin/pest tests/Unit/TrackerTest.php

# Run a specific test by name
vendor/bin/pest --filter "test name"

# Run the whole suite against the redis driver (needs a local redis; uses db 15)
CACHE_TRACKER_TEST_REDIS=1 vendor/bin/pest

# Lint (Laravel Pint)
vendor/bin/pint

# Build CP assets
npm run build

# Dev CP assets
npm run dev
```

## Architecture

This is a Statamic addon (`thoughtco/statamic-cache-tracker`) that tracks which content items are rendered on each page, then automatically clears those pages from the static cache when content is updated.

### Core Flow

1. **Tracking** — `Http/Middleware/CacheTracker` runs on every GET request. `Tracker/ContentHooks` hooks into Statamic's augmentation lifecycle (via `Asset::hook`, `Entry::hook`, `LocalizedTerm::hook`, etc.) once per worker, and the hooks report "tags" to the `Manager`, which only collects them between the middleware's `startTracking()` and `stopTracking()` (in a `finally`). After a successful response, it stores a `URL → [tags]` mapping via the tracker store. Never register hooks or listeners per request: under Laravel Octane the hook registry and event dispatcher are shared by every request a worker serves.

2. **Invalidation** — `Listeners/Subscriber` subscribes to Statamic save/delete events (entries, assets, terms, navs, forms, globals). When content changes, it dispatches `Jobs/InvalidateTags` which calls `Tracker::invalidate($tags)` to find all URLs containing those tags and clear them from the static cache.

3. **Tag format** — Tags follow patterns like `asset:{id}`, `collection:{handle}:{id}`, `term:{id}`, `form:{handle}`, `nav:{handle}`, `global:{handle}`. Wildcard matching is supported via `*` prefix notation (e.g., `collection:blog:*`).

### Key Classes

- **`Tracker/Manager`** — Core logic. Handles `add`, `get`, `invalidate`, and `flush`, delegating storage to a `Tracker/Stores/Store` on the `static_cache` cache store (or the default store): `RedisStore` when that store uses Redis, otherwise `CacheStore`. On first use it migrates the legacy single-key `tracker::urls` blob.
- **`Tracker/Stores/RedisStore`** — Native Redis: a hash of URL records plus one set per tag. Single-key commands only (cluster safe).
- **`Tracker/Stores/CacheStore`** — Any Laravel cache store: one key per URL, 256 sharded URL index keys, and one bucket per tag. Bucket writes are locked; stale bucket entries are verified and pruned at lookup time. Wildcard tags fall back to a full scan.
- **`Http/Middleware/CacheTracker`** — Hooks into Statamic augmentation to collect tags during rendering. Also fires `TrackContentTags` event for custom integrations.
- **`Listeners/Subscriber`** — Maps Statamic events to tag generation and queues invalidation.
- **`Facades/Tracker`** — Facade for `Manager` (bound as `cache-tracker`).

### Extending

Custom tag sources can be registered via `Tracker::addAdditionalTracker()`, which accepts a closure or class with an `__invoke($tracker, $next)` signature (`$tracker` is the middleware; call `$tracker->addContentTag()`) and runs in a pipeline at the start of each tracked request. To track other hookable models, register their hooks once at boot and call `Tracker::addContentTag()` from them; tags reported outside a tracked request are ignored.

The `TrackContentTags` event can be fired from custom code to inject additional tags into the current request's tracking.

### CP Features

- **Utility** — "Cache Tracker" utility in the CP for manually clearing URLs or wildcards.
- **Bulk Actions** — "View Cache Tags" and "Clear Cache" actions available on entry/term listings.
- **Permissions** — `view cache tracker tags` and `clear cache tracker tags`.

### Testing Notes

Tests use Pest with an `AddonTestCase` base that:
- Enables static caching with `half` strategy
- Creates a default `pages` collection with a `home` entry
- Disables stache disk writes
- Uses SQLite in-memory database

Fixture views live in `tests/__fixtures__/resources/views/`.
