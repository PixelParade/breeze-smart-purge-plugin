---
description: Operational runbook for Smart Purge for Breeze Cache
---


# Ops runbook â€” Smart Purge for Breeze Cache

## Repos and lanes

- **Canonical repo:** `PixelParade/breeze-smart-purge-plugin` at `breeze-smart-purge-plugin/`.
- **Staging:** `breeze-smart-purge.pixelparade.dev` â€” verify hostname before remote changes.
- **Three lanes:** `main` â†’ staging CI (agency tree); tag `v*` â†’ agency zip on GitHub Releases â†’ client **GitHub updater**; wporg zip â†’ SVN for external users. See `docs/MAINWP_ROLLOUT.md` and `docs/WPORG_SUBMISSION.md`.
- **MainWP clients:** agency build only â€” never wordpress.org install for this plugin. Optional `BSP_GITHUB_TOKEN` / `PPSPB_GITHUB_TOKEN` for rate limits.
- **After initial fleet:** do **not** MainWP Upload .zip / bulk zip install for agency updates â€” seed once with a zip that includes the updater, then only tag `v*` + GitHub Release; clients update via Plugins â†’ Update.

## Auto-review: agent rewrite + retry (not the user's job)

When Auto-review **blocks, warns, or fails classifying** a shell/MCP action, **the agent** must fix it â€” never dump Auto-review text on the user or ask â€œshould I be concerned?â€

| Kind of block | Agent mustâ€¦ | Agent must **not**â€¦ |
|---------------|-------------|---------------------|
| **Classifier** (command shape: cfg converter, secrets+mutate, opaque multi-step shell, PowerShell `curl` hang risk) | Rewrite into a safer form and **retry right away**. Prefer Novamira/Cloudways MCP over shell `mcp.json` reads; use `curl.exe -s -m 30`. Max **2** `requestSmartModeApproval` on the *same already-safe* retry. | Leave the warning for the user to interpret; ask whether to proceed without rewriting |
| **Policy gate** (commit/push/`v*` without explicit ask; unauthorized push to `main`; unnamed production/MainWP mutate) | **Stop**. Leave work local or ask once for explicit publish/target confirmation. See `git-publication-safety.mdc`. | Retry with `requestSmartModeApproval` to force-publish or bypass the gate |

- **User-global:** `~/.cursor/rules/auto-review-autocorrect.mdc`
- **This repo (alwaysApply):** `.cursor/rules/auto-review-retry.mdc` â€” Smart Purge examples + classifier vs policy split
- **Publication gates:** `.cursor/rules/git-publication-safety.mdc` â€” `git commit` / `git push` / `v*` only when the user **explicitly** asks. Docs-only / wordpress.org **SVN prep** â†’ leave files local; do **not** auto-push to `main` (staging CI).
- **Agency release gate below** answers *when* a requested agency bump may publish (after smokes). It does **not** authorize commit/push for unrelated doc/SVN work.

## Mandatory agency release gate (do not skip)

Before **commit + push** of an agency plugin bump, and before **tag `v*` / GitHub Release** (clients auto-update via the GitHub updater) â€” and **only if the user asked to commit/push/release**:

1. **Smoke staging** (`breeze-smart-purge.pixelparade.dev`) â€” must pass.
2. **Smoke pixelparade.co** (MainWP site ID **16**) â€” must pass.
3. **Only then** commit + push to `main`, then tag `v*` + GitHub Release.

Do **not** tag or announce a release if either smoke fails. Full checklist: `docs/MAINWP_ROLLOUT.md` Â§ Agency release checklist; smoke items: `docs/TESTING.md` Â§ Agency smoke checklist.

**How staging gets the candidate before commit:** prefer SCP/Novamira hotfix of the changed files for a pre-commit smoke (then commit so the next CI run does not overwrite uncommitted fixes). Pushing WIP to `main` for CI deploy is fine for iteration, but the **version-bump commit, push of that bump, and `v*` tag** wait until both smokes pass.

**Agency smoke (lightweight):**

| Target | Must confirm |
|--------|----------------|
| Staging | Deployed `Version:` matches candidate; Settings â†’ Smart Purge loads; `settings.js` / `settings.css` **200** (or WP-CLI simulate scan/save); homepage + wp-admin â€” no PHP fatal |
| pixelparade.co | MainWP sync / `get_site_plugins` (site **16**) or browser/SSO: plugin **active** at expected version; Settings loads; **one** folder `smart-purge-for-breeze-cache` (no duplicates/junk) |

## Staging verification (pre-approved for agents)

Read-only checks on `breeze-smart-purge.pixelparade.dev` (WP-CLI, Novamira, Cloudways cache purge, browser snapshot) are auto-allowed â€” see `docs/ACCESS.md`. Never echo passwords or API keys in output.

## What works / what doesn't (staging Jul 2026)

**Works**

- Novamira MCP â€” `read-file`, `edit-file`, `run-wp-cli` on staging (project `.cursor/mcp.json` only).
- Cloudways MCP â€” `app_purge_cache`, `app_list`, `app_get`, `app_credentials` (usernames only in output).
- SSH / WP-CLI as **`cursor-user`** (`STAGING_SSH_USER`); plugin path under `tyaxssmjcp` folder.
- GitHub Actions deploy â†’ `chmod 755` on plugin dir (fixes asset 403).
- Manual Cloudways dashboard SSO for wp-admin browser checks.
- `curl.exe -s -m 30` on Windows.

**Blocked or unreliable**

- Shell `Get-Content` / `ConvertFrom-Json` on `~/.cursor/mcp.json` â€” Auto-review *run cfg converter*; use MCP instead.
- Cloudways WP Manager SSO via REST/API â€” OAuth works; automated SSO URL still wrong; no MCP `wp_manager` toolset.
- Agent Chrome / DevTools â€” separate session; not logged in as you.
- PowerShell `curl` alias â€” hangs without timeout.
- Plugin assets **403** â€” plugin dir **744**, not Cloudflare WAF; fix permissions.

**SSH naming:** login = **`cursor-user`**; disk folder = **`tyaxssmjcp`**; server master = **`master_jkzyxsmfqk`** (avoid for app deploy).

## After every deploy or significant PHP change

1. `cd public_html && wp plugin list | grep smart-purge`
2. Homepage and wp-admin load without critical error.
3. Browser check: settings screen and Breeze toolbar while logged in.
4. Confirm `Version:` in deployed `smart-purge-for-breeze-cache.php`.

Emergency hotfix: SCP to `public_html/wp-content/plugins/smart-purge-for-breeze-cache/` without waiting for CI.

## Logs (staging)

| Source | Command / path |
|--------|----------------|
| WP-CLI | `wp plugin list` |
| WP debug | `wp-content/debug.log` |
| Server | `../logs/*error.log` |
| CI | `gh run view <id> --log-failed` |

## Staging deploy

- **Efficient staging test:** get the candidate onto staging (SCP/Novamira for pre-commit smoke, or `git push origin main` â†’ **Deploy to Staging** CI). Does **not** update MainWP clients (those need tag `v*` + GitHub Release for the updater). For agency **version bumps**, both smokes must pass before the release commit/push/tag â€” see **Mandatory agency release gate** above.
- **Novamira hotfix:** only for tiny pre-commit tweaks (`assets/admin/settings.js`, `.css`). Always follow with commit + push after smokes or the next CI run overwrites. Large-file PHP via Novamira often chunks/stalls â€” prefer CI or SCP for `smart-purge-for-breeze-cache.php`.
- On Windows PowerShell, `curl` is `Invoke-WebRequest` (no timeout) â€” use `curl.exe -s -m 30` for HTTP fetches or agents hang on slow endpoints.
- **After SCP/CI deploy:** plugin root must be mode **755** (not 744) or Apache/`www-data` cannot traverse `wp-content/plugins/smart-purge-for-breeze-cache/` â€” `settings.css` / `settings.js` return **403** (*Server unable to read htaccess file*). Staging workflow runs `chmod 755` post-deploy; manual hotfix: `chmod 755` on plugin root or Cloudways **Reset permissions** â†’ sys_user.
- Application SSH user cannot write `/tmp`; SCP directly to plugin path.
- Cloudways master keys may not match application user keys; Actions may use password or deploy key per `docs/ACCESS.md`.
- Pull script: `scripts/pull-from-staging.ps1` (pscp, then plink fallback).

## PHP / Breeze integration

- jQuery `$()` inside double-quoted PHP strings causes parse errors â€” use single-quoted PHP strings.
- Frontend toolbar: delegate to `Breeze_Admin::register_admin_bar_menu`; load `WP_Screen` before invoke.
- Do not call Breeze `load_admin_scripts` on frontend without a valid screen.

## wordpress.org

- **Approved (Jul 2026):** slug `pixelparade-smart-purge-for-breeze-cache`; contributor **kevpress88**; public https://wordpress.org/plugins/pixelparade-smart-purge-for-breeze-cache
- Display name on directory: **PixelParade Smart Purge for Breeze Cache**; first SVN tag **1.0.0** (agency may stay at **1.1.x** on GitHub).
- wporg zip excludes updater + `includes/agency/` + directory icons (`.distignore.wporg`); see `docs/WPORG_SUBMISSION.md`.
- **Fold agency fixes into wporg:** shared PHP/JS/CSS ship in the wporg zip â€” not agency-only. Rebuild `pixelparade-smart-purge-for-breeze-cache-wporg.zip` then SVN trunk + `tags/X.Y.Z`. Staging CI chmod does not apply to wp.org.
- **Plugin Check CI:** keep `WordPress.WP.I18n.TextDomainMismatch` ignored for intentional `breeze` toolbar mirrors. Do not remove without replacing that approach.
- **Prefix:** public API is `ppspb_` / `PPSPB_*` (review rejected 3-char `bsp_`). Keep `breeze_token_name` localize for Breeze JS â€” reply note if ever re-flagged.
- MainWP client policy: `docs/MAINWP_ROLLOUT.md` â€” never install the wordpress.org slug on agency sites.

## Lessons: first wordpress.org SVN (Jul 2026)

- **SVN â‰  GitHub.** Approving/uploading to wordpress.org does **not** require pushing docs to `main` first. Conversely, committing Cursor helpers to GitHub does **not** update the directory.
- **First public package already folded agency features** into **1.0.0** (scan UI, live log, utility CPT toggles, `ppspb_`). Do not assume you need an immediate second SVN tag after approval unless there is a new public change.
- **Agency 1.1.x vs directory 1.0.0** is intentional version split â€” do not MainWP-install the `.org` plugin on clients.
- **SVN from Cursor works:** portable `svn` + `scripts/wporg-svn-first-upload.ps1` (or `.svn-wporg/` working copy). Username `kevpress88` + **SVN password** (profile Account & Security â€” not the website password). Never commit `.svn-wporg/` or `tools/svn/` (gitignored).
- **Layout:** plugin files at `trunk/` root (no nested slug folder); icons/banners only in SVN top-level `assets/` (from repo `assets/wporg/`), never inside the plugin zip or trunk.
- **Review replies:** stay concise â€” uploaded build + clarifications only; do not paste a full changelog.
- **After approval:** whitelist `plugins@wordpress.org`; future issues are community/automated flags, not full re-reviews.

## Incident: staging admin UI broken after wp.org extract (Jul 2026)

**Symptoms:** Run Smart Scan does nothing; DevTools shows `settings.js` / `settings.css` **403**; log panel static until scan completes.

**Root causes (stacked):**

1. **Footer-enqueued JS + `DOMContentLoaded` only** â€” wp.org review moved inline admin JS to `assets/admin/settings.js` enqueued in footer; handlers registered only on `DOMContentLoaded`, which had often already fired â†’ button dead.
2. **Plugin folder mode 744 after SCP** â€” `www-data` could not enter plugin directory â†’ all assets 403 (Cloudflare on `pixelparade.dev` proxied the same origin error; not a WAF rule).
3. **Novamira hotfix without git commit** â€” next CI deploy to staging could revert JS/PHP fixes until pushed to `main`.
4. **First staging deploy omitted `assets/`** â€” enqueued scripts 404 until workflow included `assets/` (commit `1675c1a`).

**Fixes shipped (v1.1.15):** `bspInitSettingsUi()` runs immediately when DOM ready; scan progress transient + `bsp_ajax_scan_status` polling for live log; post-deploy `chmod 755` in `deploy-staging.yml`.

**Prevention:** Browser check after deploy (Network tab: `settings.js` **200**); never leave staging fixes uncommitted; verify plugin dir is 755 after any SCP.

## Incident: bad zip rollout (Jul 2026)

- Windows-built zips with backslash entry paths created undeletable `smart-purge-for-breeze-cache-XXXXXX/` junk folders on ~37 client sites (files had literal `\` in names; WP/MainWP delete fails).
- Cleanup: SFTP per site â€” `rm` each file with doubled backslashes, then `rmdir`. Temp Cloudways app credentials created via API and deleted afterward. Non-Cloudways sites need host file manager.
- Build scripts now force forward slashes; never use `[System.IO.Compression.ZipFile]` without `-replace '\\', '/'` on entry names. CI runs `scripts/verify-plugin-zip.sh` on every build.

## Incident: duplicate plugin installs (Jul 2026)

**What happened:** Fleet rollout to ~33 MainWP child sites left many sites with **two plugin folders** and sometimes **double-active purge logic**.

**Root causes (stacked):**

1. **Slug rename** â€” Old folder `breeze-smart-purge` + new `smart-purge-for-breeze-cache` installed before old was deleted.
2. **Install without remove-first** â€” MainWP bulk zip install added the new slug; deactivate/delete of legacy slug was a separate step that was skipped or partial on some sites.
3. **Bad zip extract** â€” Backslash paths created a *third* junk directory beside both real folders.
4. **HTTP batch script** â€” `scripts/pp-mainwp-agency-rollout.php` triggered install across many sites in one request; partial failures + retries increased duplicate risk. Prefer MainWP **Upload .zip** UI **only for initial seed** (background per site).
5. **Re-run install** â€” Running bulk install on sites that already had the new slug can add temp folders or confuse MainWP state.

**Symptoms:** Two "Smart Purge" / "Breeze Smart Purge" entries in Plugins; duplicate admin notices; hub pages purged twice; junk folder undeletable from wp-admin.

**Prevention (mandatory before any *initial* fleet zip install):**

1. Build zip: `scripts/build-plugin-zips.ps1` or CI â€” then `bash scripts/verify-plugin-zip.sh smart-purge-for-breeze-cache.zip`.
2. **Never** use MainWP **Plugin URL** with a raw `.zip` link â€” initial seed: **Upload .zip** / Favorites only; thereafter: GitHub Release + updater.
3. **Migrate slug in order:** install new slug â†’ activate â†’ deactivate old slug â†’ delete old slug â†’ MainWP sync. Or skip install on sites that already show `smart-purge-for-breeze-cache`.
4. Spot-check 2â€“3 sites: `wp plugin list | grep -E 'smart-purge|breeze-smart'` and list `wp-content/plugins/` for extra folders.
5. Plugin shows admin error if legacy `breeze-smart-purge` or junk `smart-purge-for-breeze-cache-*` dirs still exist.

**Post-rollout audit (MainWP or WP-CLI on sample sites):**

```bash
wp plugin list --fields=name,status,version | grep -i purge
ls wp-content/plugins/ | grep -E 'smart-purge|breeze-smart'
```

Exactly **one** folder: `smart-purge-for-breeze-cache`. Exactly **one** active plugin file: `smart-purge-for-breeze-cache/smart-purge-for-breeze-cache.php`.

Full checklist: `docs/MAINWP_ROLLOUT.md` Â§ Fleet rollout safety.

## When to update this file

After deploy incidents or auth changes â€” one bullet here. Cloudways MCP/API detail: `wpcp-debug/docs/CLOUDWAYS-MCP.md`. GitHub auth: `wpcp-debug/docs/GITHUB_AUTH.md`. Paths: `docs/ACCESS.md`. Auto-review rewrite+retry: `auto-review-retry.mdc`; commit/push policy gates: `git-publication-safety.mdc` (do not duplicate long tables here).