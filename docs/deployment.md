# Deployment & Orchestration Guide (Flarum 2.1.2)

For upgrades from 2.1.0, follow the [offline migration and rollback contract](spec/changes/flarum-2-1-2-upgrade.md). Republish assets to regenerate preview JavaScript. Rollback requires the matching database and volume snapshots, not just the previous image.

`flarum-0x` publishes a single container image containing PHP 8.5-FPM, Nginx 1.30, and Supervisor. Production orchestration stays in your own deployment repository; this guide documents the container contract for running it with MySQL 8.4 LTS and Redis 7.

## Core Services

| Service | Requirement |
|---|---|
| **App (`flarum-0x`)** | Pin an immutable digest: `ghcr.io/0xffff-one/flarum-0x:<short-sha>@sha256:<digest>` (never floating `:latest`). |
| **Database** | MySQL 8.4 LTS with `ngram_token_size=2` for CJK full-text search. |
| **Cache / Queue / Session** | Redis 7 (recommended; configured via `FLARUM_REDIS_*` or `redisConfig`). |

## Persistent Volumes & Runtime Mounts

- `/data/flarum/assets` (writable by `www-data`, UID/GID `82`): compiled JS/CSS assets, avatars, and static site assets.
- `/data/flarum/storage` (writable by `www-data`, UID/GID `82`): logs, sessions (when file-backed), and persistent sitemaps (`/data/flarum/storage/sitemaps`, symlinked from `public/sitemaps`).
- `/run/flarum` (recommended `tmpfs`, e.g. `1m`, `uid=82,gid=82`, mode `0750`): compiled single-file runtime config when `FLARUM_CONFIG_MODE=env` is enabled.

## Recommended Configuration (`OPS-05`: `FLARUM_CONFIG_MODE=env`)

Set `FLARUM_CONFIG_MODE=env` and mount secrets read-only (e.g. via Docker Compose `secrets:` at `/run/secrets/*`) instead of storing plaintext credentials in environment variables or bind-mounted `config.php`:

```yaml
services:
  flarum-0x:
    image: ghcr.io/0xffff-one/flarum-0x:<short-sha>@sha256:<digest>
    tmpfs:
      - /run/flarum:rw,noexec,nosuid,size=1m,uid=82,gid=82,mode=0750
    environment:
      FLARUM_CONFIG_MODE: "env"
      FLARUM_URL: "https://forum.example.com"
      FLARUM_DB_HOST: "mysql"
      FLARUM_DB_NAME: "flarum"
      FLARUM_DB_USER: "flarum"
      FLARUM_DB_PASSWORD_FILE: "/run/secrets/db_password"
      FLARUM_REDIS_HOST: "redis"
      FLARUM_REDIS_PASSWORD_FILE: "/run/secrets/redis_password"
      START_QUEUE: "true"
      START_SCHEDULER: "true"
    secrets:
      - db_password
      - redis_password
    volumes:
      - flarum-assets:/data/flarum/assets
      - flarum-storage:/data/flarum/storage
```

At container startup, `start-app.sh` invokes `build/app/render-config.php` once to compile `FLARUM_*` and `*_FILE` values into `/run/flarum/config.php` (`0640`). PHP-FPM runs with `clear_env = no` and `opcache.validate_timestamps = 0`, keeping the compiled array resident in OPcache with zero per-request disk I/O. See [docs/spec/changes/ops-05-env-config-secrets.md](spec/changes/ops-05-env-config-secrets.md) for the complete variable list (including S3/R2, `imgproxy`, and `FLARUM_CUSTOM_HEAD_FILE`) and fail-closed validation rules.

## Upgrade, Migration & Cache Safety

1. **Pull and pin by digest**: Verify the candidate digest against the [release gate](release-gate.md) before rollout.
2. **Offline migrations only**: Migrations never run automatically on container boot. If a release includes schema changes, fence writers in an approved maintenance window and run `/start-app.sh site-migrate --offline` (see [patches/README.md](../patches/README.md#站点迁移)).
3. **Never run `php flarum cache:clear` on shared Redis**: It triggers Redis `FLUSHDB` and drops active sessions and queued jobs. Use `/start-app.sh publish-assets` (or `/start-app.sh recompile-assets` when rebuilding JS/CSS bundles).
4. **Health check**: Nginx inside the app container serves `/get-health` (returns `alive`) when requested with the configured site `Host` header.
