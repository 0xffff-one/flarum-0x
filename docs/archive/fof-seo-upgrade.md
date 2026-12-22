> **Historical record (Flarum 1.8)**: Retained for provenance only (`v17development/flarum-seo` → `fof/seo` 1.8 cutover). For the active Flarum 2.0.2 baseline, see [docs/README.md](../README.md) and [docs/spec/site-customizations.md](../spec/site-customizations.md).

# Flarum 1.8: v17development SEO → fof/seo 3.0.6

## 1. Fence the cutover

Before **any** successor boot (including probes, CLI and workers), block traffic at the edge with maintenance mode. Suspend automatic rollout/restarts and cron, drain queues and stop all workers and web replicas. Keep DB and cache available. No mixed versions. Stay fenced on any failure.

Record both image digests. Take a restorable database and persistent files snapshot. Separately save the exact `settings.extensions_enabled` JSON, SEO settings, `seo_meta` count and group grants for both permission names. Use the configured table prefix. Stop on conflicting grants. Capture expected public titles and restricted test cases.

## 2. Change the ID using the old image

Run one-shot shells as `www-data` from `/var/www/flarum` with the normal config and volumes, no startup scripts. Include `public/assets` in the backup. Compare the list with the saved SQL value before writing. Never flush Redis or run `cache:clear`.

```sh
set -eu
php <<'PHP'
<?php
$c = (require 'site.php')->bootApp()->getContainer();
$s = $c->make('flarum.settings');
$ids = json_decode($s->get('extensions_enabled'), false, 512, JSON_THROW_ON_ERROR);
if (!is_array($ids) || count(array_unique($ids)) !== count($ids) || in_array('fof-seo', $ids, true)) {
    throw new RuntimeException('Unexpected enabled IDs; inspect offline');
}
$index = array_search('v17development-seo', $ids, true);
if ($index !== false) {
    $ids[$index] = 'fof-seo';
    $s->set('extensions_enabled', json_encode($ids, JSON_THROW_ON_ERROR));
}
if ($c->bound('cache.settings')) {
    $cache = $c->make('cache.settings');
    $cache->forget('flarum:settings');
    if ($cache->has('flarum:settings')) throw new RuntimeException('Still cached');
}
PHP
```

Exit the old shell. Verify SQL against the snapshot: only that position changes; if disabled, leave disabled.

## 3. Successor image, still offline

Run as `www-data` on the serving volumes. After the last CLI command and before any HTTP boot, quarantine generated files on each volume:

```sh
set -eu
php flarum migrate
php flarum assets:publish
save=$(mktemp -d /data/flarum/storage/seo-backup.XXXXXX)
mkdir "$save/locale"
for f in /data/flarum/storage/locale/*; do
    [ ! -f "$f" ] || mv "$f" "$save/locale/"
done
manifest=/data/flarum/assets/rev-manifest.json
[ ! -f "$manifest" ] || mv "$manifest" "$save/"
```

Use the actual assets mount if different. Preserve uploads. Recheck ordered IDs after migration (core syncs extension order), `seo_meta` rows and settings. When enabled, verify the same groups now hold `fof-seo.canConfigure` instead of `seo.canConfigure`.

Start only private web traffic. Warm forum and admin pages to regenerate assets. Verify JS/CSS load, translated titles, canonical URLs, descriptions and social metadata. Check allowed and denied editor roles. As a guest confirm private discussions expose no title, excerpt or structured data. Only then restart workers, resume scheduling and reopen traffic.

## 4. Roll back before reopening

Keep maintenance active, stop all successor processes and restore the matching database, assets and old image offline. Confirm the exact saved ID order and grants. In the old shell run only the `$c` initialization and `cache.settings` block above, not the substitution. Move generated locale files aside again after CLI. Repeat private checks before reopening. Never purge either extension or run down migrations: they can drop `seo_meta`.
