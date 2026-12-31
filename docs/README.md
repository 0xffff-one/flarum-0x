# Documentation Index · Flarum 2.1.2 Baseline

This repository is anchored on **Flarum 2.1.2** (PHP 8.5 / MySQL 8.4 LTS / Redis 7). Documents are separated into the active 2.1.2 baseline and historical 1.8 migration records.

## Active 2.1.2 Baseline

| Document | Scope |
|---|---|
| [AGENTS.md](../AGENTS.md) | Specification workflow, L1–L4 customization ladder, and public-repo guardrails |
| [docs/spec/site-customizations.md](spec/site-customizations.md) | Single source of truth for all site customizations (`ASSET` / `FEATURE` / `SEC` / `CORE` / `OPS`) and verification scenarios |
| [docs/spec/check.mjs](spec/check.mjs) | Automated validator for spec prefixes, ID coverage, markdown links, fork `UPSTREAM.md` records, and `patches/manifest.json` |
| [patches/README.md](../patches/README.md) | L3 minimal vendor patch rules, local reproduction steps, and offline site migration commands |
| [docs/release-gate.md](release-gate.md) | CI build separation and manual digest-pinned promotion gate |
| [docs/deployment.md](deployment.md) | Container orchestration contract (MySQL 8.4, Redis 7, `OPS-05` `tmpfs` secrets mode, upgrade & cache safety) |

### Accepted Spec Change Proposals (`docs/spec/changes/`)

| Proposal | Status | Summary |
|---|---|---|
| [flarum-2-site.md](spec/changes/flarum-2-site.md) | Accepted | Flarum 1.8 → 2.0.2 migration specification and L1–L4 convergence |
| [ops-05-env-config-secrets.md](spec/changes/ops-05-env-config-secrets.md) | Accepted | Dual-mode `FLARUM_CONFIG_MODE=env` (`*_FILE` secrets + compiled `tmpfs` `/run/flarum/config.php` + OPcache) and `ASSET-03` empty `img_proxy_base` guard |
| [flarum-2-1-2-upgrade.md](spec/changes/flarum-2-1-2-upgrade.md) | Accepted | 2.1.2 client request guard, permission and color migrations, XSLT retirement |
| [flarum-2-1-upgrade.md](spec/changes/flarum-2-1-upgrade.md) | Accepted | Flarum 2.0.2 → 2.1.0 security upgrade (`GHSA-g8hf-fmf3-cg3x`), `fof/pwa` 2.1.1 alignment, and `CORE-02` patch rebase |
| [assets-disk-s3.md](spec/changes/assets-disk-s3.md) | Accepted | `flarum-assets` & `flarum-icons` on `disk_s3` with per-disk public URL overrides, extension-first MIME detection, and local-staged concurrent S3 sync |
| [xslt-polyfill-static-asset.md](spec/changes/xslt-polyfill-static-asset.md) | Superseded | 2.1.0 static polyfill retired in 2.1.2 |
| [sitemaps-disk-redis.md](spec/changes/sitemaps-disk-redis.md) | Accepted | Pluggable `disk_redis` Flysystem 3 driver moving `flarum-sitemaps` off local container storage |
| [ops-02-fpm-queue-tuning.md](spec/changes/ops-02-fpm-queue-tuning.md) | Accepted | Explicit PHP-FPM pool bounds, OPcache `max_accelerated_files`, and bounded `queue:work` lifecycle |
| [l4-forks-lazy-loading.md](spec/changes/l4-forks-lazy-loading.md) | Accepted | On-demand KaTeX CSS loading in MathRen and dynamic `import()` lazy chunks for Diff and Passkey |

## Historical Records (Flarum 1.8)

Retained for auditability and provenance; no longer active operational guides on the 2.1.2 baseline:

- [archive/flarum-core-1.8.16-upgrade-plan.md](archive/flarum-core-1.8.16-upgrade-plan.md) — Historical 1.8.9 → 1.8.16 vendored-core upgrade plan (superseded by standard Composer `flarum/core` 2.1.x)
- [archive/fof-seo-upgrade.md](archive/fof-seo-upgrade.md) — Historical 1.8 cutover runbook from `v17development/flarum-seo` to `fof/seo`
