# Changelog

## 1.17.2 — 2026-12-15

- Changed: the descriptions of patch-post-content and preview-post-update say how to read a post's raw block markup before editing it: `core/content-query` with `fields: ["content.raw"]` on WordPress 7.2 and later, or `rest-get` on the post's REST route with `context=edit` on any version.

## 1.17.1 — 2026-12-13

- Fixed: the catalog in the MCP server's instructions lists this plugin's abilities first, then the rest in their usual order. Claude Code keeps only about the first 3,700 characters of server instructions, and with 1.17.0's one-sentence rows the namespace-ordered list put every `ms-wp-abilities/` line after the cut on miriamschwab.me.

## 1.17.0 — 2026-12-13

- Added: a confirmation step for the eight abilities that are hard to undo: apply-post-update, trash-post, update-custom-css, install-plugin, activate-plugin, update-plugin, update-theme and rest-write. With MCP Adapter 0.7 or later they run through a new direct tool, `execute-ability-with-confirmation`, which uses MCP elicitation (a form, over the 2026-07-28 multi-round tool call) to show the user the exact change and runs only after they allow it. Each message is built server-side from the real target: the post's title and status, the plugin's name and version, the REST route and body keys, with secret-looking values hidden. An approval is single-use (consumed atomically with `delete_option`), expires after 10 minutes, and is bound to the user, site, application password, ability and a SHA-256 of the canonical parameters. Permissions and input validation are checked again on every round. Abilities from other plugins can opt in with `meta.confirmation`.
- Changed: `execute-ability` refuses those eight abilities, under either namespace and through nested calls, with a `confirmation_required` error naming the confirmation tool. Clients that don't declare form elicitation still run them, and the audit trail records `unconfirmed`. Their descriptions and the catalog in the server instructions say which tool to use.
- Changed: the catalog in the MCP server's instructions gains a tier between full descriptions and labels: each ability's first sentence. On miriamschwab.me the full catalog had grown to 18,854 bytes against the 16,000 budget, so agents were getting labels only; the first-sentence tier is 8,753 bytes. The full description stays one `get-ability-info` call away.
- Added: the audit trail records each confirmation outcome (confirmed, declined, unconfirmed, redirected, or refused with the reason) and shows it in a new column on Tools > WP Abilities.

## 1.16.0 — 2026-12-11

- Added: a default author setting, on Tools > WP Abilities. Choose the account your AI agent connects as and the person to credit. Every new post, page, custom post type item and upload that account creates is credited to that person, whichever tool or route created it: an ability, the REST API, another plugin. Existing content is never changed, so no modified dates move, and revisions keep the agent account so the record of who changed what stays accurate. If the agent names another author explicitly (create-post's `author`), that choice stands. Off until you set it.
- Added: `request-media-upload`, for uploading image files from the agent's own machine. It issues one-time links: each works once, is tied to the user who asked for it, and expires after 10 minutes. The agent sends the file to the link from a shell, so the image never passes through the conversation. JPEG, PNG, GIF, WebP and AVIF, up to 10 MB or the site's own limit if lower. The type is checked from the file's bytes, not its name. Title and alt text can be sent with the file. Each upload is recorded in the audit trail. Needs a client that can run commands, such as Claude Code.

## 1.15.0 — 2026-12-06

- Changed: abilities now use the plugin's own namespace, `ms-wp-abilities/` (for example `ms-wp-abilities/create-post`), so approval prompts show the plugin's name instead of a person's. The old `miriamschwab/` names still work as aliases, with the same schemas, permission checks, `rest-write` block list and audit logging, so existing clients and instructions keep working. The aliases stay for the rest of 1.x and will be removed in 2.0. The catalog in the MCP server's instructions lists only the new names. Thanks to @marcop135 for the report (#1) and the change (#4).
- Added: `get-custom-css` and `update-custom-css`, to read and replace the active theme's Additional CSS. Until now no ability could change it: it isn't in the REST API on classic themes, so even `rest-write` couldn't reach it. The update saves through WordPress's own function, checks the `edit_css` capability, refuses HTML tags and comments (a `<` before a number or a space is fine, so media queries like `(width<600px)` work), and refuses to run if the active theme changed since the read. The audit trail records which theme was changed, never the CSS. Thanks to @marcop135 (#3).
- Added: a security policy, `SECURITY.md`, with private vulnerability reporting through GitHub. Thanks to @marcop135 (#2).
- Tested with WordPress 7.2.

## 1.14.0 — 2026-11-21

- Added: on WordPress 7.2+, every ability declares its policy-table capability as `required_capabilities`, through a `wp_register_ability_args` filter, so new abilities get it automatically. Core checks it before the `permission_callback`, returns it from `WP_Ability::get_required_capabilities()`, and honours it in `has_required_capabilities` discovery. It is the same capability the capability floor already requires on every call, so no ability is hidden from a user who could run it. Detected with `method_exists( 'WP_Ability', 'get_required_capabilities' )`; before 7.2 the key is not added, because WordPress raises `_doing_it_wrong()` for unknown registration keys. Every `permission_callback` and the floor stay, since they are the only checks before 7.2.

## 1.13.0 — 2026-10-18

- Added: `create-post` takes an optional `author`, a user ID or username, so a post can be credited to the right person when it is created. Until now every post went to the account the MCP client connects as, and correcting it afterwards meant an update that also changed each post's modified date. Leave it out and nothing changes. Naming someone else follows the same rule as the WordPress REST API, permission to edit others' posts of that type, and the named user must be able to write that type, so a post cannot be credited to a subscriber. An unknown user is an error, never a silent fallback to the connected account. The audit trail records which author was requested.
- Fixed: readme.txt said post updates were gated by a minimum confirmation delay. That delay was removed in 1.7.0; confirmation is a conversational step the agent follows, as the readme's Safety section already said.
- Fixed: readme.txt's FAQ said the abilities were specific to one site and designed for single-site use. They work on any site; the `miriamschwab/` prefix is only the namespace the plugin has always used.
- Changed: the test suite runs on PHPUnit 11.5 (was 9.6), with data providers declared as attributes. Development only; nothing in the installed plugin changes.

## 1.12.0 — 2026-09-01

- Added: the MCP server now tells connecting agents what the site can do. The adapter's default server exposes three meta-tools, so an agent had to spend a `discover-abilities` call — often a `get-ability-info` call as well — before it could act. The site's MCP-exposed abilities, with their descriptions, are now written into the server's own `instructions` and delivered when the connection opens. Nothing to configure and no new endpoint: the list is generated from the ability registry on each connection, so abilities registered by any plugin appear automatically. This extends Decision 15's reasoning — guidance belongs where it travels with the plugin — from a single ability's description to the server as a whole, which matters because several descriptions here carry usage protocol rather than only identification.
- Added: the catalog degrades rather than growing without limit. Above a 16,000-byte budget it drops from names-with-descriptions to names-with-labels, then to bare names, and produces nothing at all if even that will not fit — in which case the server keeps its stock description. Degrading by whole tiers rather than truncating means no ability is ever silently missing from the list.
- Note: requires MCP Adapter 0.5.0 or newer, where `mcp_adapter_default_server_config` was added. On older adapters the filter never fires, the server keeps its stock description, and nothing else changes. This plugin declares no adapter version floor, so that is the intended degradation.

## 1.11.1 — 2026-08-30

- Fixed: the write audit trail added in 1.11.0 recorded *that* a plugin was activated or updated, and that a media item's metadata changed, without recording *which* one. The list of input fields whose values are safe to record was written from assumption rather than from the abilities' actual input schemas, and the write abilities do not share a naming convention for their identifier — `update-media-meta` takes `ID` and `activate-plugin`/`update-plugin` take `plugin_file`, neither of which was on the list, while an `attachment_id` field no ability accepts was on it. Those three are corrected. Entries written by 1.11.0 are unaffected and still readable; they simply lack the identifier for those abilities.
- Changed: added the test that should have caught the above. Every required parameter of every write ability must now be classified as either an identifier worth recording or content that must never be stored, every write ability must record at least one identifier, and the list may not name fields no ability accepts. Suite grows to 94 tests. Registration parsing moved into the test bootstrap so the audit-log and policy-table drift guards read the registrations through one parser.
- Changed: CI workflows use `actions/checkout@v5`; v4 runs on Node.js 20, which GitHub Actions has deprecated. No effect on the plugin.

## 1.11.0 — 2026-08-30

- Added: an audit trail of write-ability invocations, shown under Tools > WP Abilities. Built on the `wp_ability_invoked` action added in WordPress 7.1, which fires before validation and before the permission check — so calls that the rest-write hard-block guard refused, or that failed their permission check, are recorded too. Those previously left no trace anywhere. Read abilities are not recorded. Stored in the `mswpa_write_log` site option, capped at 100 entries; values are kept only for identifying fields, never for post content, REST bodies or meta values. Requires WordPress 7.1; on 6.9 and 7.0 the section reports no activity.
- Added: an optional `fields` parameter on get-posts, get-pages and get-media, following the convention WordPress 7.1 introduced on `core/get-user-info` and `core/get-environment-info`. Requesting a subset keeps large result sets from consuming an agent's context window, and skips the per-row lookups (categories, tags, featured image, permalinks, attachment metadata) whose results would only be discarded. The ID is always returned so results stay actionable.
- Changed (hardening): every ability this plugin registers is now explicitly marked `show_in_rest => false`. WordPress 7.1 resolves REST exposure as `meta.show_in_rest ?? meta.public ?? false`, so the high-level `meta.public` flag turns on the core abilities REST API unless an explicit value overrides it. These abilities already resolved to false, but only because `meta.public` happened to be absent. They are designed for the MCP conversational channel, where the agent confirms writes with the user before calling; the REST run endpoint has no such step. Forcing the flag in a registration filter also covers abilities added later. MCP discovery is unaffected — the adapter reads `meta.mcp.public` and `meta.public`, never `show_in_rest`.
- Changed (hardening): the capability each ability declares is now re-checked centrally after its own `permission_callback` runs, via the `wp_ability_permission_result` filter added in WordPress 7.1. On a correct registration this changes nothing; it exists so an ability whose permission callback is wrong, weakened, or missing cannot execute anyway. A unit test asserts the central table matches the registrations, so the two cannot drift apart.
- Changed (hardening): the rest-write hard-block guard now also runs at input-validation time via the `wp_ability_validate_input` filter added in WordPress 7.1, so a blocked route is refused before the permission check and before any execute-callback work. The copy inside the execute callback remains the enforcing one on WordPress 6.9 and 7.0, where that filter does not exist.
- Fixed: five boolean inputs (`replace_all`, `hide_empty` on get-categories and get-tags, `include_items`, `activate`) were read with truthiness checks, so the string `"false"` — which PHP treats as true — would have been read as true. Real JSON booleans arrive correctly from the MCP adapter, so this was not reachable in normal use, but `activate: "false"` would have activated a plugin. All five now go through `rest_sanitize_boolean()`, the same coercion WordPress 7.1 applies to REST input.

## 1.10.2 — 2026-08-28

- Changed: documented why the `wp_register_ability_args` filter that exposes the three WordPress core abilities to MCP is kept. On WordPress 7.1 with MCP Adapter 0.6.0+ it is redundant — core sets a high-level `meta.public` flag on those abilities and the adapter inherits it when `meta.mcp.public` is absent — but WordPress 6.9/7.0 do not set that flag and MCP Adapter before 0.6.0 reads only `meta.mcp.public`, so the filter is still required across this plugin's declared requirements. No functional change.
- Changed: Tested up to WordPress 7.1.

## 1.10.1 — 2026-08-12

- Fixed (security): the rest-write hard-block guard could be bypassed by varying the case of the `force` parameter. Body keys are normalized with `sanitize_key()` before dispatch, which lowercases them — but the guard checked the raw keys, so `{"Force": true}` passed the check and still reached the endpoint as `force`, performing a permanent delete that bypasses trash. Body keys are now normalized once, before the check, and that same normalized array is what gets dispatched.
- Fixed (security): the `/wp/v2/users`, `/wp/v2/plugins` and `/wp/v2/settings` route blocks were matched case-sensitively, while WordPress matches registered REST routes case-insensitively. A route such as `/wp/v2/Users/5` therefore skipped the block list and still reached the users endpoint. The block patterns are now case-insensitive, matching core's own route-matching behavior.
- Changed: the hard-block guard moved to `includes/rest-write-guard.php` so it can be unit-tested on its own. No behavior change beyond the two fixes above.
- Added: a PHPUnit suite covering the rest-write hard-block guard, including the casing-bypass regressions above, wired into the CI audit workflow so it gates releases. Dev-only — not shipped in the plugin zip.

## 1.10.0 — 2026-08-10

- Added: the WP Abilities admin page now flags what's new or no longer registered since your last visit. A snapshot of the ability list is saved to a site option (`mswpa_abilities_snapshot`) on each visit and diffed against the previous one; new/removed abilities are listed in a notice at the top of the page. First-ever visit just records the baseline silently, no false "everything is new" notice.

## 1.9.2 — 2026-08-10

- Changed: the WP Abilities admin page's Category column now shows each ability's registered category *label* (e.g. "MS WordPress Abilities") instead of its raw slug (e.g. "miriamschwab"), falling back to the slug for any category without a registered label. The Category filter dropdown already did this; the table column now matches.
- Fixed: the "MCP Public" table header no longer wraps onto two lines.

## 1.9.1 — 2026-08-10

- Changed: the `miriamschwab` ability category's label and description were tied to this author's own site ("Miriam Schwab Site" / "Abilities for miriamschwab.me content management"), which would be inaccurate if this plugin is installed elsewhere. Renamed to "MS WordPress Abilities" / "Abilities registered by the MS WordPress Abilities plugin for AI agent site management" — matching the naming convention this author's other plugins use (category named after the plugin, not the site). The category *slug* (`miriamschwab`) is unchanged. No functional or behavior change.

## 1.9.0 — 2026-08-10

- Added: "WP Abilities" admin page under Tools — browse all registered abilities with filters for category, namespace, and free-text search, plus a per-ability MCP-public flag and expandable input schema. Uses the `wp_get_abilities()` filtering added in WordPress 7.1 when available, with a manual-filter fallback on 6.9/7.0.

## 1.8.2

- Fixed: the get-site-settings ability now reports "comments_open" correctly (it previously always returned false). Hardened the install-plugin flow against an unexpected API response. WordPress coding-standards cleanup.

## 1.8.1

- Changed: clarified the `rest-get` and `rest-write` ability descriptions to tell agents to try a plugin's own REST namespace (guessed from its slug, e.g. `angie/angie.php` → `/angie/v1`) before concluding a feature isn't supported or asking the user to clarify, and to query that namespace directly rather than the global REST index (which can be hundreds of KB and exceed output limits). No behavior change — description text only.

## 1.8.0

- Added: `miriamschwab/rest-get` — call any registered REST route (core or third-party plugin namespace) with GET only. Read-only bridge for anything not covered by a dedicated ability: comments, custom post types, other plugins' data (WooCommerce, Gravity Forms, etc.).
- Added: `miriamschwab/rest-write` — call any registered REST route with POST/PUT/PATCH/DELETE. Agent states the exact request and waits for explicit user confirmation before every call. Hard-blocked in code regardless of confirmation: writes to `/wp/v2/users`, `DELETE` on `/wp/v2/plugins`, writes to `/wp/v2/settings`, and any `force=true` (permanent delete bypassing trash).

## 1.7.0

- Removed the hard-coded 30-second minimum delay and confirmation-gate error between `preview-post-update` and `apply-post-update`. Superseded by a conversational confirmation policy: the agent always states the exact proposed change and waits for explicit user approval before calling apply, regardless of ability. The preview step still stages a before/after diff and expires after 10 minutes if unused.

## 1.6.1

- Removed: `miriamschwab/get-post-content`, added in 1.6.0 — found to duplicate the pre-existing `ai/get-post-details` ability (also exposed on this MCP server), which already returns raw post content by ID for any post status.

## 1.6.0

- Added: `miriamschwab/get-post-content` — read the raw, unmodified post_content for a given post, for any post status.

## 1.5.2

- Fixed: plugin header now includes all required fields.

## 1.5.1

- Added: `miriamschwab/get-available-updates` — check pending plugin, theme, and core updates.
- Added: `miriamschwab/update-plugin` and `miriamschwab/update-theme` — apply updates from the agent.

## 1.5.0

- Added: `miriamschwab/install-plugin` — install from WordPress.org plugin directory.
- Added: `miriamschwab/activate-plugin` — activate an installed plugin by file path.
- Added: `miriamschwab/get-plugins` — list installed plugins with active status and update info.
- Added: `miriamschwab/get-themes` — list installed themes with active status and update info.

## 1.4.2

- Fixed: `miriamschwab/preview-post-update` now supports `meta` key-value pairs alongside standard post fields.
- Fixed: `miriamschwab/apply-post-update` correctly applies staged meta changes.

## 1.0.0

- Initial release.
