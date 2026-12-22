# Documentation Index · Flarum 2.0.2 Baseline

This repository is anchored on **Flarum 2.0.2** (PHP 8.5 / MySQL 8.4 LTS / Redis 7). Documents are separated into the active 2.0.2 baseline and historical 1.8 migration records.

## Active 2.0.2 Baseline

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

## Historical Records (Flarum 1.8)

Retained for auditability and provenance; no longer active operational guides on the 2.0.2 baseline:

- [archive/flarum-core-1.8.16-upgrade-plan.md](archive/flarum-core-1.8.16-upgrade-plan.md) — Historical 1.8.9 → 1.8.16 vendored-core upgrade plan (superseded by standard Composer `flarum/core` 2.0.2)
- [archive/fof-seo-upgrade.md](archive/fof-seo-upgrade.md) — Historical 1.8 cutover runbook from `v17development/flarum-seo` to `fof/seo`
