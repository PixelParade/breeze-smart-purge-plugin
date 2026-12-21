# Smart Purge for Breeze Cache

Intelligently purges CPT archives, taxonomies, and page-builder hub pages when content changes in Breeze Cache.

**Org repo:** [PixelParade/breeze-smart-purge-plugin](https://github.com/PixelParade/breeze-smart-purge-plugin)  
**wordpress.org slug:** `smart-purge-for-breeze-cache`  
**License:** GPLv2 or later (see [LICENSE](LICENSE))

## Repository layout

```
breeze-smart-purge-plugin/
├── smart-purge-for-breeze-cache.php   # Main plugin file (bsp_ prefix)
├── readme.txt                         # WordPress.org readme
├── includes/
│   ├── github-updater.php             # Agency / MainWP builds only
│   └── agency/                        # Early features — MainWP clients only
├── assets/wporg/                      # Directory icons/banners (SVN assets/)
├── .distignore                        # Dev exclusions (both builds)
├── .distignore.wporg                  # Excludes agency paths from wp.org zip
└── .github/workflows/                 # Staging deploy, Plugin Check, releases
```

## Audiences

| Audience | Lane | Doc |
|----------|------|-----|
| MainWP client sites | Agency GitHub Release zip | [docs/MAINWP_ROLLOUT.md](docs/MAINWP_ROLLOUT.md) |
| Staging | `main` branch CI | [docs/ACCESS.md](docs/ACCESS.md) |
| External users | wordpress.org | [docs/WPORG_SUBMISSION.md](docs/WPORG_SUBMISSION.md) |

## Development workflow

1. Clone the repo and copy `.env.deploy.example` → `.env.deploy.local` (gitignored).
2. Edit `smart-purge-for-breeze-cache.php` (agency hooks in `includes/agency/`), commit, push to `main` — staging auto-deploys.
3. Tag `v*` for agency GitHub Release zip — clients update via the GitHub updater (not MainWP Upload .zip).
4. Publish wporg zip to SVN when the public subset is ready.
5. See [docs/GITHUB_SETUP.md](docs/GITHUB_SETUP.md), [docs/MAINWP_ROLLOUT.md](docs/MAINWP_ROLLOUT.md), and [docs/WPORG_SUBMISSION.md](docs/WPORG_SUBMISSION.md).

## Cloudflare resets and Edge Page Caching (1.1.18)

Breeze resets the **whole** Cloudflare cache (`Breeze_CloudFlare_Helper::reset_all_cache()`, Cloudways microservice
`purge-fpc-domain`) on every `breeze_clear_all_cache` and on its timed `breeze_purge_cache` cron ("Purge Cache After").
That empties images, CSS, JS and fonts too. The microservice has no HTML-only, prefix or tag purge (checked in Breeze
2.6.8: only `purge-fpc-domain`, `purge-fpc-sub-dir`, `purge-fpc-url`), so the choice is reset-all or nothing.

[includes/edge-cache.php](includes/edge-cache.php) decides per automatic purge:

| Edge Page Caching | Automatic Purge All / timed purge | Manual Purge All / Purge Cloudflare |
|---|---|---|
| Off | No Cloudflare reset (HTML is in Breeze disk cache + Varnish, which are still purged) | Reset |
| On | Reset once per request; repeats within 120 s become one trailing reset (cron) | Reset |
| Unknown | Reset (old behaviour) | Reset |

- **Detection:** with Edge Page Caching on, Cloudflare edge requests carry `X-CF-EDGE` (Cloudways' Varnish VCL
  `wordpress.vcl` pipes them past Varnish; see wpcp-debug `investigations/2026-12-18-north-american-properties-nap-1286624-oom-nap-crawl.md`).
  `template_redirect` records the last time PHP saw the header, and the last anonymous GET that came through
  Cloudflare (`CF-Ray`) without it, in autoloaded option `ppspb_edge_state` (each field written at most hourly).
  Header seen in 48 h = on; only plain Cloudflare requests in 48 h = off; neither = on. Breeze itself never reads
  this header; the signal is Cloudways' VCL behaviour. **Confirmed in production 2026-12-18** on
  server 1286624: through Cloudflare, 11 Edge-Page-Caching-on sites showed `HTTP_X_CF_EDGE` + `HTTP_CF_RAY`; the
  edge-off site (naproperties.com) showed only `HTTP_CF_RAY`; a direct origin request showed neither. Later the
  same day, 46 live sites matched: every edge-on site edge=1 cf=1, every edge-off site (NAP, TST, Buckeye RV) edge=0
  cf=1 (wpcp-debug `investigations/2026-12-18-1286624-edge-cache-audit.md`).
- **Override:** setting *Cloudflare Edge Page Caching* (Auto / On / Off), filter `ppspb_edge_page_caching_active`
  (wins over the setting), `ppspb_edge_detection_window`, `ppspb_edge_purge_debounce_seconds`,
  `ppspb_edge_purge_is_explicit`; action `ppspb_edge_purge_gate` reports each decision.
- **Gate:** Breeze's request goes out by raw cURL, so `pre_http_request` cannot stop it. Instead, around
  `breeze_clear_all_cache` and `breeze_purge_cache` (priorities `PHP_INT_MIN` / `PHP_INT_MAX`) the plugin pre-marks
  this home URL in Breeze's private per-request dedup map `Breeze_CloudFlare_Helper::$processed_home_urls`, so
  Breeze's own `reset_all_cache()` returns early, then removes the mark. No Breeze callback is unhooked. If a future
  Breeze drops that map, nothing is suppressed (Breeze purges as before) and the settings screen shows a warning.
  Multisite network/inherited purges use a different key and are not gated.
- **Edge on, Breeze_Admin not loaded** (MainWP child / front-end requests): `ppspb_force_cloudflare_flush`
  (priority 20) still resets Cloudflare; Breeze's dedup makes it free when Breeze already did.
- **Recommendation:** on edge-on sites keep Breeze "Purge Cache After" long (e.g. 10080 min); each timed purge still
  empties the edge, static files included.

## Edge on but HTML not cached: s-maxage warning (1.1.19)

[includes/edge-headers.php](includes/edge-headers.php). Breeze's "Browser Cache" `.htaccess` block sets
`ExpiresByType text/html "access plus 0 seconds"` (mod_expires, so `Cache-Control: max-age=0`). Breeze 2.6.x no longer
adds `s-maxage`, so on Edge-Page-Caching sites Cloudflare BYPASSes every HTML page (found on XLC, CFC, KPM, Altix
2026-12-18). Fleet scan the same day: HTML with **no** Cache-Control and HTML with `max-age=0, s-maxage=N` both HIT;
only `max-age=0` without `s-maxage` bypasses.

- The header is Apache's, so PHP `headers_list()` cannot see it. The plugin reads the site's `.htaccess`: an active
  HTML max-age=0 rule (ExpiresByType text/html 0 s, or `Header set Cache-Control` with max-age=0/no-cache/no-store/
  private) and no active `s-maxage=N` (N > 0) anywhere = at risk.
- Warns only when edge is confirmed on (header seen, or forced) and Breeze's Cloudflare integration is active.
  Settings screen (with the fix block) and Site Health (critical).
- **Check Cloudflare now** (admin-post `ppspb_edge_live_check`): two `wp_remote_get` calls to the home page through
  Cloudflare; verdict caching / bypass / challenged / no_cloudflare / inconclusive, kept a day in transient
  `ppspb_edge_live_check`. A live "caching" result overrides the file reading.
- The live check also reads the browser lifetime of the home page (`max-age`, else `Expires` minus `Date`; s-maxage
  ignored). Over an hour (filter `ppspb_edge_browser_ttl_limit`) = warning on settings and Site Health: on
  2026-12-18 ten sites that switched to Hybrid had Cloudflare holding `max-age=2592000` + `Expires` +30 days HTML from
  the switch window, so browsers keep the page and purges cannot reach them. Fix: origin back to `max-age=0`, then
  purge Cloudflare.
- `private` / `no-store` / `no-cache` beat `s-maxage` (Breeze's Hybrid block appends `s-maxage=2592000` to every
  response, private pages included). A Hybrid Breeze block with that append reads as not at risk.
- Fix (outside Breeze's markers): `# BEGIN PP edge s-maxage` / `<IfModule mod_headers.c>` /
  `Header append Cache-Control "s-maxage=86400"` / `</IfModule>` / `# END PP edge s-maxage`. Shown, never written.

## Breeze lifetime advice and scan hygiene (1.1.18)

- [includes/breeze-lifetime.php](includes/breeze-lifetime.php): when Breeze `breeze-b-ttl` is 1-1440 minutes, the
  settings screen and Site Health recommend 10080. **Set to 7 days** (admin-post `ppspb_breeze_ttl_7d`, nonce +
  `manage_options`, single site only) writes `breeze_basic_settings` `breeze-b-ttl` (and `breeze-ttl` if present),
  `breeze_varnish_cache` `breeze-ttl`, calls `Breeze_ConfigCache::write_config_cache()`, then replaces the
  `breeze_purge_cache` event with one at now + lifetime, so nothing purges immediately. Never automatic.
- **Keep N minutes** (1.1.20, admin-post `ppspb_breeze_ttl_keep`, nonce + `manage_options`) stores the current
  lifetime in `ppspb_breeze_ttl_kept` (not autoloaded) and hides the advice and the Site Health recommendation while
  Breeze still has that lifetime. For the sites kept at 720 minutes on purpose (2026-12). Breeze is not touched.
- Smart Scan skips pages that are not published or are password-protected (filter `ppspb_scan_page_skip_reason`).
  Noindex pages (Yoast, Rank Math, SEOPress, The SEO Framework, AIOSEO legacy meta) stay mapped, because visitors
  still see them and skipping them would leave them stale; the scan log flags them `[NOINDEX]` so copies such as
  `/about-copy/` can go to Ignored URLs (Kevin, 2026-12-18). Last scan time: option `ppspb_last_scan`
  (older installs: parsed from the scan log); rescan suggested after 90 days.

## End-user documentation

[readme.txt](readme.txt)
