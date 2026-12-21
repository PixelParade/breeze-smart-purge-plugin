---
description: Cloudways MCP for Breeze staging â€” IDs and project notes (details in wpcp-debug docs/CLOUDWAYS-MCP.md)
---


# Cloudways MCP (Breeze Smart Purge)

**MCP:** `cloudways-full` in **project** `.cursor/mcp.json` (FULL-scope Access Token). Not in global `~/.cursor/mcp.json`.  
**Staging:** `breeze-smart-purge.pixelparade.dev` â€” server `1305358`, app `6528457`  
**Canonical reference:** `C:\Users\kevin\Projects\wpcp-debug\docs\CLOUDWAYS-MCP.md` (discovery, PHP-FPM, API gaps â€” do not duplicate here)  
**Staging access matrix:** `docs/ACCESS.md`  
**Discovery rule:** user-global `~/.cursor/rules/cloudways-mcp.mdc`

## Project-specific

| Task | Tool / note |
|------|-------------|
| Purge cache after deploy | `app_purge_cache` |
| php.ini (`disable_functions` for Novamira) | `server_settings_get` â€” **not** FPM; prefer SSH WP-CLI |
| PHP-FPM pool | `app_fpm_settings_get` (extended `apps`) |
| Browser wp-admin check | Dashboard SSO (API SSO unresolved Jul 2026) â€” `ACCESS.md` |
| WP Manager addon | `addon_activate` id `21`; no MCP SSO tool |

Before **unsupported**: run discovery per `CLOUDWAYS-MCP.md`. Novamira binding: `novamira-mcp-safety.mdc`.