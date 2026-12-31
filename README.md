# Flarum 0x

Customized [Flarum 2.1.2](https://github.com/flarum/flarum) distribution for the [0xFFFF Community](https://0xffff.one/), built on PHP 8.5, Nginx 1.30, MySQL 8.4 LTS (ngram), and Redis 7.

## Documentation & Spec Index

- **[docs/README.md](docs/README.md)** — Full documentation map (active 2.1.2 baseline vs. historical 1.8 records)
- **[docs/spec/site-customizations.md](docs/spec/site-customizations.md)** — Single source of truth for all site customizations (`ASSET` / `FEATURE` / `SEC` / `CORE` / `OPS`)
- **[AGENTS.md](AGENTS.md)** — Specification workflow, L1–L4 customization ladder, and public-repo guardrails
- **[patches/README.md](patches/README.md)** — Minimal L3 vendor patch policy, verification, and offline site migrations
- **[docs/release-gate.md](docs/release-gate.md)** — CI image verification vs. manual digest-pinned promotion gate
- **[docs/deployment.md](docs/deployment.md)** — Container orchestration guide (MySQL 8.4, Redis 7, `OPS-05` `secrets:` + `tmpfs` mode)

## Architecture & Customization Layers

`flarum-0x` tracks standard upstream `flarum/core` (`2.1.2`) and third-party extensions via exact-pinned `composer.json` + `composer.lock`, organizing all site-specific behavior along a four-layer ladder:

| Layer | Location | Responsibility |
|---|---|---|
| **L1 · Declarative Config & Official Extenders** | `extend.php`, `resources/` | Official Flarum extenders, custom Less/JS (`resources/less/`, `resources/js/`), Apple Web Clip / mobile viewport tags, `AccessTokenResource` IP display, Sitemap resource filtering |
| **L2 · Site Code (Always Loaded)** | `src/{Asset,Feature,Security,Core}/`, `migrations/` | Container overrides, model events, and listeners unconditionally loaded after extensions (S3/R2 Flysystem 3 driver with concurrent local-staged asset sync, Redis Flysystem 3 driver for sitemaps, signed `imgproxy` + image-size probing, SVG upload rejection, OAuth avatar blocking, self-hosted `hljs-loader` / `twemoji` CDN overrides, legacy XML repair, concurrency-safe post numbering & approval counters) |
| **L3 · Minimal Vendor Patches** | `patches/` + `patches/manifest.json` | Strictly bounded patches where no official hook exists (two `retained` patches for `CORE-02` posting and tag locks; enforced by `node docs/spec/check.mjs`) |
| **L4 · Managed Third-Party Forks** | `packages/<vendor>/*` | Upstream-unmaintained extensions updated to Flarum 2.x (`hikarilan/flarum-passkey-login`, `the-turk/flarum-diff`, `the-turk/flarum-mathren`), each with an `UPSTREAM.md` provenance and exit record and pre-built `js/dist/` assets |
| **Container & Runtime Layer** | `Dockerfile`, `build/` | Single-image PHP 8.5-FPM + Nginx 1.30 + Supervisor runtime, `OPS-05` compiled `tmpfs` config mode, optional queue (`START_QUEUE=true`) and scheduler (`START_SCHEDULER=true`), non-privileged `www-data` execution |

## Configuration Modes (`OPS-05`)

The container supports two configuration modes:

1. **File mode (default)**: Mount a readable `/data/flarum/config.php` (backward-compatible with existing installs and local dev).
2. **Environment + File-Secret compiled mode (`FLARUM_CONFIG_MODE=env`)**: At container startup, `start-app.sh` invokes `build/app/render-config.php` to compile `FLARUM_*` environment variables and `*_FILE` secret files (e.g. Docker `secrets:` mounted read-only under `/run/secrets/*`) into a single pure-PHP array file at `/run/flarum/config.php` (`0640`, recommended on a `tmpfs` mount). PHP-FPM runs with `clear_env = no` and `opcache.validate_timestamps = 0`, keeping compiled config resident in OPcache shared memory with zero per-request disk I/O or plaintext secret env vars. See [docs/spec/changes/ops-05-env-config-secrets.md](docs/spec/changes/ops-05-env-config-secrets.md) for the full variable and fail-closed contract.

## Local Verification & Testing

Production images are built without Node.js and validated end-to-end against MySQL 8.4 and Redis 7:

```sh
# 1. Spec, link, fork provenance, and patch manifest checks
node docs/spec/check.mjs

# 2. Release gate workflow policy checks (offline)
node tests/release-gate-check.js

# 3. Frontend bundle checks (Passkey, Admin, KaTeX)
node tests/site-js/verify.mjs
node tests/site-js/passkey.mjs
node --test tests/site-js/admin.mjs
node tests/site-js/katex.mjs

# 4. Full Docker build (composer audit --locked --no-dev) + MySQL 8.4 / Redis 7 integration smoke
docker build -t flarum-0x:local .
node tests/site-js/api-path.mjs flarum-0x:local  # offline client regression, Node 24
bash tests/image/smoke.sh flarum-0x:local
# Repeatable migration and rollback with a local 2.1.0 image:
# bash tests/image/smoke.sh flarum-0x:local <previous-image-id>
```

## Production Deployment Notes

- **Pin immutable digests**: Deploy `ghcr.io/0xffff-one/flarum-0x:<short-sha>@sha256:<digest>` rather than floating `:latest` tags (see [docs/release-gate.md](docs/release-gate.md)).
- **Explicit offline migrations**: Migrations never run automatically on container start. In an approved write-stopped window, run `/start-app.sh site-migrate --offline` (or `--fresh` on a new install); see [patches/README.md](patches/README.md#站点迁移).
- **Never run `php flarum cache:clear` on shared Redis**: It triggers Redis `FLUSHDB` and evicts active sessions and queued jobs. Use `/start-app.sh publish-assets` or `/start-app.sh recompile-assets` instead.
- **Database**: MySQL 8.4 LTS with `ngram` parser for CJK full-text search.

## Contribution

Issues and Pull Requests are welcome:

- Read [AGENTS.md](AGENTS.md) and [docs/spec/site-customizations.md](docs/spec/site-customizations.md) before changing site behavior.
- Run `node docs/spec/check.mjs` and relevant tests before opening a PR.
- Discuss ideas on the [0xFFFF Community](https://0xffff.one/).

## Contributors

<a href="https://github.com/0xffff-one/flarum-0x/graphs/contributors">
  <img src="https://contrib.rocks/image?repo=0xffff-one/flarum-0x" />
</a>

## References

- [Flarum Community](https://discuss.flarum.org/)
- [Flarum Documentation](https://docs.flarum.org/)
- [Extending Flarum](https://docs.flarum.org/extend/)

## License

Open-source software licensed under the [MIT License](https://github.com/flarum/flarum/blob/master/LICENSE).
