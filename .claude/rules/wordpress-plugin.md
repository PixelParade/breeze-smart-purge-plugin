---
paths:
  - - "**/*.php
description: WordPress plugin conventions for Smart Purge for Breeze Cache
---


# Smart Purge for Breeze Cache â€” WordPress Plugin

## Identity

- **Plugin name:** Smart Purge for Breeze Cache
- **Slug / folder:** `smart-purge-for-breeze-cache` (agency/MainWP); wporg: `pixelparade-smart-purge-for-breeze-cache`
- **Text domain:** agency `smart-purge-for-breeze-cache`; wporg build rewrites to `pixelparade-smart-purge-for-breeze-cache`
- **Main file:** `smart-purge-for-breeze-cache.php` (agency); wporg rename via transform
- **Version:** bump in plugin header only (no separate version constant mismatch â€” keep `PPSPB_VERSION` in sync)
- **Function / options prefix:** `ppspb_` (constants `PPSPB_*`); legacy `bsp_*` options migrate on load

## Architecture

- **Core:** `smart-purge-for-breeze-cache.php` + `readme.txt`
- **Agency lane (MainWP clients):** `includes/github-updater.php` + `includes/agency/` â€” shipped in agency zip, excluded from wp.org via `.distignore.wporg`
- **Function prefix:** `ppspb_` for all functions, AJAX actions, and hooks
- **Options prefix:** `ppspb_` (e.g. `ppspb_settings`, `ppspb_scanned_map`, `ppspb_manual_map`)
- **Dependency:** requires active Breeze Cache plugin (`BREEZE_VERSION` defined; `Requires Plugins: breeze`)

## Builds and audiences

| Build | Zip | Audience |
|-------|-----|----------|
| Agency | `smart-purge-for-breeze-cache.zip` | MainWP clients, staging |
| wp.org | `pixelparade-smart-purge-for-breeze-cache-wporg.zip` | External / directory |

Agency-only code: `includes/agency/bootstrap.php` and siblings. See [docs/MAINWP_ROLLOUT.md](docs/MAINWP_ROLLOUT.md).

## Coding standards

- Follow WordPress PHP coding standards: tabs for indentation, Yoda conditions where appropriate
- Prefix functions, hooks, options, and transients with `ppspb_`
- Never hardcode site URLs or credentials â€” use WordPress APIs (`home_url()`, options, etc.)
- Prefer WordPress hooks and options over custom tables
- Admin UI is inline in `ppspb_render_settings_page()` â€” keep AJAX handlers as `ppspb_ajax_*` at file bottom

## Environments

- **Staging:** `breeze-smart-purge.pixelparade.dev` â€” agency tree from `main`; see [docs/ACCESS.md](docs/ACCESS.md)
- **MainWP clients:** agency GitHub Release + built-in updater (routine); MainWP Upload .zip **initial seed only** â€” [docs/MAINWP_ROLLOUT.md](docs/MAINWP_ROLLOUT.md)
- **wordpress.org:** wporg zip / SVN â€” external users only

## Secrets

- Never commit API keys, SSH keys, application passwords, or `.env` files
- GitHub Actions secrets: `STAGING_SSH_HOST`, `STAGING_SSH_USER`, `STAGING_SSH_KEY` (preferred) or `STAGING_SSH_PASSWORD`

## Dev workflow (agency / MainWP lane)

**Commit/push only when the user explicitly asks** â€” see `.cursor/rules/git-publication-safety.mdc`. Docs / SVN prep stays local until they ask to publish.

**Mandatory gate before agency commit/push and before tag `v*`** (when a release was requested): smoke staging â†’ smoke **pixelparade.co** (MainWP site **16**) â†’ only then commit + push â†’ tag/Release. Details: [docs/MAINWP_ROLLOUT.md](docs/MAINWP_ROLLOUT.md), [docs/TESTING.md](docs/TESTING.md).

1. Edit `smart-purge-for-breeze-cache.php` and `includes/agency/` (agency features); bump `Version:` / `PPSPB_VERSION` / `Stable tag:` when releasing
2. Put the candidate on staging (SCP/Novamira hotfix for pre-commit smoke, or push to `main` for CI deploy) â€” **do not** tag yet
3. **Smoke staging** â€” version, Settings load, assets 200 / WP-CLI scan-save, no PHP fatal
4. **Smoke pixelparade.co** â€” MainWP sync/plugins (site **16**) or browser: active at expected version, Settings OK, no duplicate folders
5. **Only then** commit + push to `main` (staging CI redeploys)
6. Tag `v*` â†’ agency zip on GitHub Releases (clients auto-offer update via updater); rebuild wporg zip for wordpress.org when ready â€” **no** MainWP zip re-rollout

## Site access

- **Remote WP API** â€” project `.cursor/mcp.json` only (gitignored). See [docs/ACCESS.md](docs/ACCESS.md).
- **Cloudways infra** â€” project `.cursor/mcp.json` â†’ `cloudways-full`. Rule: `.cursor/rules/cloudways-mcp.mdc`.
- **SSH** â€” `.env.deploy.local` + `scripts/pull-from-staging.ps1` or GitHub Actions.