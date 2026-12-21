=== PixelParade Smart Purge for Breeze Cache ===
Contributors: kevpress88
Tags: cache, purge, breeze, cloudflare, performance
Requires at least: 6.0
Tested up to: 7.2
Stable tag: 1.1.20
Requires PHP: 7.4
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Intelligently purges CPT archives, taxonomies, and page-builder hub pages when content changes in Breeze Cache.

== Description ==

By default, Breeze aggressively caches content. When you update a custom post type, it only clears the cache for that specific post. This leaves your important hub pages - like post grids, custom taxonomy archives, and page builder layouts - serving stale content to users.

**PixelParade Smart Purge for Breeze Cache** acts as a traffic controller for your cache. The built-in Auto-Scanner detects which pages are querying specific post types, ensuring Breeze safely clears the cache for the parent pages and associated taxonomies whenever a post is updated.

### Key Features
* **Smart Auto-Scanner:** Automatically detects Gutenberg, Elementor, Bricks, Beaver Builder, Oxygen, WPBakery, and Divi post grids to map custom post types to their respective hub pages.
* **Manual Overrides:** Easily define custom URL paths that should be purged when a specific post type is updated.
* **Synchronous Cloudflare Purging:** Optionally bypass the default WP-Cron delay so cache purges happen instantly on "Update".
* **Automated Taxonomy Purging:** Automatically detects and purges associated taxonomy archive URLs when a post is modified.
* **Frontend Breeze toolbar:** Logged-in editors see the same Breeze purge menu on the public site, plus per-page clear cache.
* **Edge-aware Cloudflare resets (Cloudways):** Breeze's automatic "Purge All" (plugin updates, settings saves) and its timed purge reset the whole Cloudflare cache, images and CSS included. Smart Purge detects whether Cloudflare Edge Page Caching is on and skips that reset when it is off; when it is on, repeats within two minutes are merged.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` (folder name must match your install path), or install through the WordPress plugins screen from a zip file.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Ensure the [Breeze](https://wordpress.org/plugins/breeze/) cache plugin is active.
4. Navigate to **Settings > Smart Purge** to run your first Smart Scan and configure your mappings.

== Frequently Asked Questions ==

= Does this replace the Breeze cache plugin? =
No. This is an add-on for [Breeze Cache](https://wordpress.org/plugins/breeze/). Breeze must be installed and active.

= Which page builders does the Auto-Scanner detect? =
Native Gutenberg blocks, Elementor, Bricks Builder, Beaver Builder, Oxygen (JSON meta), WPBakery, and Divi (shortcode grids). Other builders can use manual URL mappings in the settings screen.

= Why does Smart Purge suggest a 7-day Breeze lifetime? =
Breeze's default "Purge Cache After" is 1440 minutes. Each timed purge empties the whole page cache, so every page is cold until it is visited again, and a cold page needs a full WordPress build. Smart Purge already clears the edited page and its hub pages on every save, so a longer lifetime keeps pages fast without serving stale content. The plugin only recommends it; click **Set to 7 days** on its settings screen to apply it.

= Why did Cloudflare stop being purged after plugin updates? =
Since 1.1.18, when Cloudways Cloudflare **Edge Page Caching** is off, Cloudflare only holds static files (images, CSS, JS, fonts), and HTML lives in Breeze's disk cache and Varnish, which are still purged. Smart Purge therefore skips Breeze's full Cloudflare reset on automatic purges. Detection: Cloudflare edge requests carry an `X-CF-EDGE` header when Edge Page Caching is on; if none was seen in 48 hours but plain Cloudflare requests were, the edge counts as off. With no evidence either way it counts as on. Force it under **Settings > Smart Purge > Cloudflare Edge Page Caching**, or with the `ppspb_edge_page_caching_active` filter. Manual "Purge All" and "Purge Cloudflare Cache" clicks always reset Cloudflare.

== Changelog ==

= 1.1.21 =

* Agency updater: the GitHub release is now offered when WordPress checks for updates from WP-CLI (plugins load inside a function there, so the updater used to file the release under an empty plugin key and no update was offered). It also clears the older wordpress.org directory entry that WordPress can list for this plugin by name.

= 1.1.20 =

* Breeze lifetime advice: a **Keep N minutes** button next to **Set to 7 days** hides the advice for sites that need a short lifetime on purpose (event lists, feeds, live availability). It stores the choice only; Breeze is not changed and nothing is purged. The advice returns if the lifetime changes.
* The lifetime advice now names forms with a WordPress nonce as a reason to keep a lifetime under a day: a nonce expires after 12 to 24 hours, so a form on an older cached copy can fail to submit.
* Guard against a Breeze race: when Breeze has scheduled its timed purge twice (two requests at once), Smart Purge keeps the earliest and removes the extra one, in admin and cron requests. Seen on a live site, where it doubled the full purges.

= 1.1.19 =

* Edge Page Caching health: when Cloudflare Edge Page Caching is on but the site's .htaccess sends HTML with `max-age=0` and no `s-maxage` (Breeze's browser-cache block in Breeze 2.6.x), the settings screen and Site Health warn that Cloudflare is not caching HTML and show the `.htaccess` block that fixes it. The plugin never edits `.htaccess` itself.
* **Check Cloudflare now** button: requests the home page twice through Cloudflare and reports whether HTML is cached (HIT) or bypassed.
* The same check warns when Cloudflare serves the home page with a long browser cache lifetime (`max-age` or `Expires` over an hour; filter `ppspb_edge_browser_ttl_limit`): visitors' browsers keep that copy and no purge reaches them.
* `private`, `no-store` and `no-cache` now count as not cacheable even when `s-maxage` is appended to them.

= 1.1.18 =

* Cloudflare: Breeze's automatic Purge All (plugin-update batches, settings saves) and its timed "Purge Cache After" purge no longer reset the whole Cloudflare cache when Cloudways Edge Page Caching is off. Breeze disk cache and Varnish are still purged.
* Edge Page Caching detection from the `X-CF-EDGE` request header (48-hour window, one autoloaded option written at most hourly); override with the new **Cloudflare Edge Page Caching** setting or the `ppspb_edge_page_caching_active` filter.
* Edge on: still resets Cloudflare after a Purge All, once per request; further automatic resets within 2 minutes are merged into one trailing reset (`ppspb_edge_purge_debounce_seconds`).
* Breeze lifetime advice: when Breeze "Purge Cache After" is one day or less, the settings screen and Site Health recommend 7 days, with a **Set to 7 days** button (updates Breeze's lifetime and Varnish lifetime, rewrites Breeze's config, and moves the next timed purge 7 days out; nothing is purged). Never changed automatically.
* Smart Scan skips password-protected pages and flags pages marked noindex (Yoast, Rank Math, SEOPress, The SEO Framework, AIOSEO legacy) as [NOINDEX] in the scan log. Noindex pages are still purged, since visitors can see them; move true copies to Ignored URLs.
* Settings screen shows the last Smart Scan date and suggests a rescan after 90 days (no automatic rescan).
* Settings screen says plainly when Cloudflare is not detected (nothing to gate).
* Unit tests now load the include files (tests bootstrap defines `ABSPATH`).

= 1.1.17 =

* Prefix migration: `bsp_*` → `ppspb_*` (wordpress.org review); one-time options migration for existing sites.
* wordpress.org package: text domain and folder slug `pixelparade-smart-purge-for-breeze-cache`; directory icons excluded from plugin zip.

= 1.1.16 =

* Settings: expandable per-type checkboxes to hide individual utility CPTs from the table and scans.
* Docs: staging SSH user matrix and efficient agent workflow in ACCESS.md.

= 1.1.15 =

* Admin settings: fix footer-enqueued scan/save handlers when DOMContentLoaded already fired.
* Live scan log: progress transient and status polling during Smart Scan.
* Staging deploy: chmod plugin directory after SCP so admin CSS/JS are not 403.

= 1.1.14 =

* WordPress.org review: enqueued admin settings CSS/JS; literal text domains for Plugin Check.
* Frontend Breeze toolbar without ReflectionClass; ajaxurl via wp_enqueue.
* Display name: PixelParade Smart Purge for Breeze Cache; dual wporg zip build (pending vs approved slug).

= 1.1.13 =

* Settings screen uses tabs: Smart Purge (main) and Plugin Updates (agency builds).
* Problem/Solution intro is collapsed behind "What does Smart Purge do?" on the main tab.

= 1.1.12 =

* Plugin icons use a fully transparent background (no checkerboard frame); admin and MainWP display uses object-fit: cover.

= 1.1.11 =

* Plugin icons bake checkerboard padding into the PNG so spacing shows on Updates, View details, and MainWP Favorites (CSS cannot paint through img transparency).
* Added scripts/build-padded-icons.py to regenerate icon sizes from artwork.

= 1.1.10 =

* Plugin icon assets include transparent padding on all sides; admin CSS uses contain and a checkerboard tile behind the icon.

= 1.1.9 =

* Plugin icon uses object-fit: cover on Updates and View details; ships 512px retina icon asset.

= 1.1.8 =

* Activation notice adds a Review settings button linking to Settings > Smart Purge.
* Simplified Plugin Updates panel for public GitHub Releases (PAT form removed from settings UI).

= 1.1.7 =

* Fix squished plugin icon and banner in Dashboard → Updates and View details (correct 256×256 and 1544×500 asset dimensions).

= 1.1.6 =

* GitHub Releases include standalone `icon-128x128.png` and `icon-256x256.png` assets for MainWP Favorites.
* MainWP dashboard mu-plugin script seeds the Favorites / Manage Plugins icon for agency installs.

= 1.1.5 =

* Updates screen and Plugins list now show the plugin icon (GitHub updater passes icons; standard assets path).
* GitHub update cache clears when WordPress checks for updates; Refresh update check button on settings screen.

= 1.1.4 =

* Auto-scanner: detect WPBakery and Divi shortcode post grids (in addition to Gutenberg, Elementor, Bricks, Beaver Builder, Oxygen).
* Admin notice when legacy or duplicate plugin folders are present after fleet rollout.
* Public GitHub releases: agency updater works without BSP_GITHUB_TOKEN.

= 1.1.3 =
* Agency bootstrap auto-resolves GitHub update token (wp-config, server env, or encrypted settings field).
* Settings screen shows agency GitHub update status for MainWP client installs.

= 1.1.2 =
* Fix GitHub Release plugin updates when the repository is private (authenticated asset download).

= 1.1.1 =
* Plugin folder and text domain aligned to `smart-purge-for-breeze-cache` (wordpress.org slug).
* Settings screen under **Settings → Smart Purge** (admin page slug updated).
* Security hardening for admin scan log output.

= 1.0.0 =
* Initial public release.
* Smart Auto-Scanner for Gutenberg, Elementor, Bricks, and Beaver Builder hub pages.
* Manual and ignored URL mappings per post type.
* Automated taxonomy archive purging.
* Optional synchronous Cloudflare purge on post update.
* Frontend Breeze admin bar integration with per-page clear cache.
* Requires the Breeze Cache plugin (`Requires Plugins: breeze`).
