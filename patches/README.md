# Flarum 2.0.2 image candidate

This image tests the dependency and runtime transition, **not a site upgrade**. The Docker context includes the site entrypoint, `src/` and `resources/`; it does not certify a migrated installation. Authorization mapping, PWA key/subscription transition and persisted sitemap settings require separate integration before migration. Do not point the candidate at existing data. The legacy release workflow is unchanged.

## Reproduce

```sh
docker build -t forum:integration .
node tests/site-js/verify.mjs
node tests/site-js/passkey.mjs
bash tests/image/smoke.sh forum:integration
```

The build downloads public artifacts and checks locked advisories. The test needs local MySQL 8.4, Bash, OpenSSL and jq. It uses a fresh internal network and a disposable volume; it does not expose ports. Installation and migrations are explicit, never part of startup. The installer alone uses a writable disposable layer. Mounts must provide readable config, writable storage and assets for `www-data`, and a Redis data directory owned by `redis`. Queue and scheduler require explicit `START_QUEUE=true` and `START_SCHEDULER=true` respectively; leave off until driver and job isolation are verified.

The three `dev-main` aliases mirror the committed `packages/` directories, not remote branches. Keep them with both Composer files. SEO and Syndication remain pinned prereleases. A bare Composer install is insufficient: the dependency stage applies `sh patches/apply.sh` once to a clean vendor tree. Review upstream and resulting hashes independently on every update. Audit does not cover local changes or browser bundles.

## Patch boundaries

- **APPROVE-01**: FoF 2.0.0 claims a nullable per-post marker and increments the author counter in one transaction. Hidden posts are skipped. Old posts are not backfilled: historical reapproval needs separate reconciliation.
- **UP-01**: Upload 2.1.2 restores `fof_upload_prefix` and empty Markdown alt text. The repository rejects SVG MIME and SVG document roots before adapter storage. This is not a general polyglot detector; temporary upload files still exist during inspection.
- **AVA-01**: Remote avatar import is disabled in the patched provider-import path until the HTTP transport guarantees pinned, bounded requests. Local avatar uploads remain available.
- **TX-01**: API creates lock the actor before the discussion and keep creation inside a transaction. Post insertion locks the discussion, assigns `allocated_number + 1`, advances that counter, then inserts inside `performInsert`'s transaction. A false insert result throws so the counter rolls back. The migration adds and backfills the counter while all writers are stopped; it creates no trigger. Direct SQL imports are offline only and require a full counter backfill before writers resume. Queued messages continue through the PHP post model and use the same counter protocol; they must not write `posts` directly. Deleted tail numbers are not reused because the counter retains the highest allocated number. Read state remains an atomic upsert plus locked read. Events can run before commit; do not blindly retry. Restore a complete matching snapshot on failure, not a down migration.

The smoke test covers nine enabled extensions, a synthetic admin posting race, veto rollback, direct approval listener calls, Upload repository and template checks, the site initializer, paginated sitemap privacy, Redis cache reads and writes, and queue insertion. It does not certify concurrent moderator requests, browser behavior, delivery, S3, queue processing, historical numbering, or full rollback. TX-01 regression scenarios also need a frozen RR snapshot while a separate connection writes through the PHP post model, parallel replies, event posts, direct SQL import followed by offline backfill, and confirmation that a clean install has the counter column and no trigger.
