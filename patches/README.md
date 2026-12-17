# Flarum 2.0.2 image candidate

This image tests the dependency and runtime transition, **not a site upgrade**. The Docker context deliberately excludes the old root `extend.php`, `src/` and `resources/`. Do not point the candidate at existing data. The site hooks, authorization mapping, PWA key/subscription transition and sitemap settings require separate integration before migration. The legacy release workflow is unchanged.

## Reproduce

```sh
docker build -t forum:integration .
bash tests/image/smoke.sh forum:integration
```

The build downloads public artifacts and checks locked advisories. The test needs local MySQL 8.4, Bash, OpenSSL and jq. It uses a fresh internal network and a disposable volume; it does not expose ports. Installation and migrations are explicit, never part of startup. The installer alone uses a writable disposable layer. Mounts must provide readable config, writable storage and assets for `www-data`, and a Redis data directory owned by `redis`. Queue and scheduler require explicit `START_QUEUE=true` and `START_SCHEDULER=true` respectively; leave off until driver and job isolation are verified.

The three `dev-main` aliases mirror the committed `packages/` directories, not remote branches. Keep them with both Composer files. SEO and Syndication remain pinned prereleases. A bare Composer install is insufficient: the dependency stage applies `sh patches/apply.sh` once to a clean vendor tree. Review upstream and resulting hashes independently on every update. Audit does not cover local changes or browser bundles.

## Patch boundaries

- **APPROVE-01**: FoF 2.0.0 claims a nullable per-post marker and increments the author counter in one transaction. Hidden posts are skipped. Old posts are not backfilled: historical reapproval needs separate reconciliation.
- **UP-01**: Upload 2.1.2 restores `fof_upload_prefix` and empty Markdown alt text. The repository rejects SVG MIME and SVG document roots before adapter storage. This is not a general polyglot detector; temporary upload files still exist during inspection.
- **TX-01**: concurrent inserts with the stock MAX subquery can deadlock. Lock the actor before the discussion on API create, allocate from a locked per-discussion high-water mark, and upsert and lock read state. The MySQL migration requires stopped writers and trigger privileges. The insert trigger includes raw inserts, not moves or renumbering. Deleted tail numbers are not reused. First-read hooks change and events can run before commit; do not blindly retry. Restore a complete matching snapshot on failure, not a down migration.

The smoke test covers eight enabled extensions, a synthetic admin posting race, direct approval listener calls and Upload repository/template probes. It does not certify concurrent moderator requests, extension-wide migration, browser behavior, delivery, S3, queue processing, historical numbering, or rollback.
