# MS WordPress Abilities

Registers a comprehensive set of WordPress abilities — using the [WordPress Abilities API](https://developer.wordpress.org/apis/abilities-api/) introduced in WP 6.9 — and exposes them via the [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin, so an MCP-speaking AI agent (Claude Desktop, Claude Code, or anything else that can connect to an MCP server) can read and manage a WordPress site's content and configuration through a structured, permission-checked interface.

## Why

WordPress's Abilities API gives plugins a standard way to register discrete, permission-checked capabilities. MCP Adapter turns those into MCP tools any compatible AI client can call. But core ships only a few abilities out of the box (WordPress 7.2 added read-only queries for posts, users and settings), and the official [AI plugin](https://github.com/WordPress/ai)'s features need an AI connector. This plugin fills in the rest: posts and pages, taxonomy, media, users, site settings, plugin/theme management, and a generic REST API bridge for anything not covered by a dedicated ability.

## Abilities included

32 abilities: 29 plugin abilities under `ms-wp-abilities/`, plus 3 WordPress core abilities (`get-site-info`, `get-user-info`, `get-environment-info`) explicitly opted into MCP visibility. Existing `miriamschwab/` names remain callable compatibility aliases with identical schemas and callbacks, for the rest of 1.x; they will be removed in 2.0. New integrations and approval rules should use `ms-wp-abilities/`; the server's generated catalog recommends those names without repeating aliases. Neither namespace identifies the acting user: operations still run as the authenticated WordPress account. The plugin also adds one MCP tool, `execute-ability-with-confirmation`, for the eight abilities that ask the user before they run (see Security).

**Posts and pages**
- `get-posts` / `get-pages` — retrieve with filtering by status, post type, category, tag, or search
- `get-post-meta` — read post meta, all fields or specific keys
- `get-post-types` — list registered public post types
- `create-post` — create from markdown (converted to Gutenberg blocks server-side) or raw HTML, with optional meta (e.g. Yoast fields) and an optional author (defaults to the connected user)
- `preview-post-update` / `apply-post-update` — two-step staged update (title, content, excerpt, status, categories, tags, meta)
- `patch-post-content` — surgical find-and-replace on post content, no staging required. Its description tells the agent to copy the exact text from the post's raw content first, through WordPress 7.2's `core/content-query` or `rest-get`
- `trash-post` — move a post to trash

**Taxonomy**
- `get-categories` / `get-tags` — list terms
- `create-term` — create a category or tag

**Media**
- `get-media` — list media items
- `update-media-meta` — update alt text, title, caption, or description
- `request-media-upload` — issue one-time links (valid 10 minutes, up to 10 per call) for uploading local images to the media library with a plain HTTP POST, so the file never passes through the agent's context. JPEG, PNG, GIF, WebP and AVIF only, up to 10 MB each (or the site's own limit if lower); the type is checked from the file's bytes, not its name

**Users**
- `get-users` — list users with role filtering

**Site**
- `get-custom-css` / `update-custom-css`: read and replace the active theme's Additional CSS with `edit_css` permission. Read first and preserve existing rules; the update asks the user to confirm. Pass the returned `stylesheet` and complete `css`; an empty string clears CSS, and a changed active theme is rejected.
- `get-site-settings` — site configuration
- `get-menus` — navigation menus and their items

**Plugins**
- `get-plugins` — list installed plugins with active/update status
- `install-plugin` / `activate-plugin` / `update-plugin`

**Themes**
- `get-themes` / `update-theme`

**Updates**
- `get-available-updates` — pending plugin, theme, and core updates

**REST bridge**
- `rest-get` — call any registered REST route (core or a third-party plugin's own namespace) with GET only
- `rest-write` — call any registered REST route with POST/PUT/PATCH/DELETE. Asks the user to confirm. Hard-blocked in code regardless of confirmation: writes to `/wp/v2/users`, `DELETE` on `/wp/v2/plugins`, writes to `/wp/v2/settings`, and any `force=true` (permanent delete bypassing trash)

## Admin UI

**Tools > WP Abilities** lists every ability registered on the site — from this plugin or any other — with filters for category, namespace, and free-text search, a per-ability MCP-public flag, and an expandable input schema. It also flags what's new or no longer registered since your last visit to the page, so you can spot abilities a plugin update added without hunting through changelogs.

The same page has a **Default author** setting. Pick the account your AI tools connect as, and the person its content should be credited to. Posts, pages, custom post types and uploads that account creates are then authored by that person, unless the call names an author itself. Only new items are affected, and only if the chosen person is allowed to author that post type.

On WordPress 7.1 and later, the page also shows **recent write activity**: the last 100 calls to abilities that change something, with who ran them, when, the identifying fields (such as a post ID), and for the eight abilities that need confirmation, whether the user confirmed or declined.

## Security

This plugin grants real, broad control over the WordPress site to whatever MCP client connects to it — it can create and publish content, install and activate plugins, update themes, and issue arbitrary REST API writes. Before installing:

- **Only connect a trusted MCP client.** Whatever has access to the abilities this plugin registers can act on the site as the authenticated user.
- **Use an application password scoped to a real Administrator account**, not a shared or over-privileged one, and treat it like any other credential.
- **Every ability checks one WordPress capability**, and a second check re-applies it from a central table, so an ability whose own check is wrong still can't run. On WordPress 7.2+ that capability is also declared to WordPress as `required_capabilities`. Per-item checks, such as permission to edit a specific post, run inside each ability.
- **Review the `rest-write` hard-block list** in the source (`mswpa_rest_write_blocked_reason()`) before relying on it as a safety net — it blocks a short list of especially destructive routes (user writes, force-deleting plugins, site settings writes, permanent deletes), not everything that could go wrong.
- **Upload links are single-use and short-lived.** Only a hash of each token is stored, it expires after 10 minutes, it is deleted on first use, and the upload runs as the user who requested the link with the `upload_files` check applied again.
- **Eight hard-to-undo abilities ask the user first.** `apply-post-update`, `trash-post`, `update-custom-css`, `install-plugin`, `activate-plugin`, `update-plugin`, `update-theme` and `rest-write` run through `execute-ability-with-confirmation` (MCP Adapter 0.7+), which shows the user a form describing the exact change and runs only on their yes. `execute-ability` refuses them under either namespace. An approval is single-use, expires after 10 minutes, and is bound to the user, application password, ability and a hash of the parameters. A client without form support runs them as before, and the audit trail marks the run unconfirmed. On older adapters the agent is asked to confirm in conversation.
- Post content updates are staged by `preview-post-update` and committed by `apply-post-update`.

To report a vulnerability, see [SECURITY.md](SECURITY.md). Please do not open a public issue.

## Installation

1. Install and activate [MCP Adapter](https://github.com/WordPress/mcp-adapter).
2. Download or clone this repository.
3. Copy the `ms-wp-abilities` folder into `wp-content/plugins/`.
4. Activate the plugin in WordPress.
5. Visit **Tools > WP Abilities** to see everything registered on your site.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for release history.

## Requirements

- WordPress 6.9+ (Abilities API)
- PHP 7.4+
- [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin (0.7+ for the confirmation form)

## License

GPL-2.0-or-later
