<?php
/**
 * Plugin Name:       MS WordPress Abilities
 * Plugin URI:        https://miriamschwab.me/plugins/ms-wp-abilities
 * Description:       Registers WordPress core and custom abilities for MCP Adapter access, enabling AI agents to interact with this WordPress site.
 * Version:           1.17.2
 * Author:            Miriam Schwab
 * Author URI:        https://miriamschwab.me
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ms-wp-abilities
 * Domain Path:       /languages
 * Requires at least: 6.9
 * Requires PHP:      7.4
 *
 * @package MS_WP_Abilities
 */

// 6.9 required for the Abilities API (wp_register_ability, etc.).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MSWPA_VERSION', '1.17.2' );
define( 'MSWPA_PREVIEW_EXPIRY_SECS', 600 );
define( 'MSWPA_ABILITIES_SNAPSHOT_OPTION', 'mswpa_abilities_snapshot' );
define( 'MSWPA_AUDIT_LOG_OPTION', 'mswpa_write_log' );

// Supporting logic lives in includes/ so each piece can be unit-tested without
// loading the plugin's hook registrations. See tests/.
require_once plugin_dir_path( __FILE__ ) . 'includes/rest-write-guard.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/ability-policy.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/ability-namespace.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/ability-fields.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/ability-audit-log.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/ability-catalog.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/confirmation-gate.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/post-author.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/default-author.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/media-upload.php';

add_action( 'init', 'mswpa_load_textdomain' );
/**
 * Load the plugin's translations.
 *
 * @return void
 */
function mswpa_load_textdomain() {
	load_plugin_textdomain( 'ms-wp-abilities', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}

// -------------------------------------------------------------------------
// Expose the WordPress core abilities via the MCP Adapter default server.
// -------------------------------------------------------------------------
add_filter( 'wp_register_ability_args', 'mswpa_enable_core_abilities_mcp_access', 10, 2 );
/**
 * Mark selected WordPress core abilities as publicly exposed to the MCP Adapter.
 *
 * Redundant on WordPress 7.1 with MCP Adapter 0.6.0+, but deliberately retained.
 * WordPress 7.1 sets a high-level `meta.public` flag on the core abilities itself,
 * and MCP Adapter 0.6.0 added the inheritance that makes that flag sufficient:
 * McpAbilityExposure::is_meta_public() honours an explicit `meta.mcp.public` when
 * present and otherwise falls back to `meta.public`. On that pairing this filter
 * only re-sets a value the two would already agree on -- verified against WP 7.1 +
 * MCP Adapter 0.6.1, where discover-abilities returns the same 85 abilities, the
 * three core ones included, with the filter on or off.
 *
 * It stays because neither half of that pairing is guaranteed by this plugin's
 * declared requirements. WordPress 6.9 and 7.0 -- still supported per the
 * `Requires at least: 6.9` header -- do not set `meta.public` on core abilities at
 * all, and MCP Adapter before 0.6.0 reads only `meta.mcp.public`, with no adapter
 * version floor declared in readme.txt. Without the filter, either case silently
 * drops the three core abilities from MCP discovery, contradicting the feature the
 * readme advertises. Remove this only alongside a floor of WP 7.1 and a declared
 * MCP Adapter 0.6.0 minimum.
 *
 * @param array  $args         Ability registration args.
 * @param string $ability_name Ability being registered.
 * @return array Filtered registration args.
 */
function mswpa_enable_core_abilities_mcp_access( array $args, string $ability_name ) {
	$core_abilities = array(
		'core/get-site-info',
		'core/get-user-info',
		'core/get-environment-info',
	);
	if ( in_array( $ability_name, $core_abilities, true ) ) {
		$args['meta']['mcp']['public'] = true;
	}
	return $args;
}

// -------------------------------------------------------------------------
// Ability guard rails.
// -------------------------------------------------------------------------
// Three layers that sit outside the individual ability registrations, so they
// stay correct for abilities added later without anyone remembering to wire
// them up. The registration filter works on every supported WordPress version;
// the two execute-time hooks are WordPress 7.1+ and simply never fire on 6.9 or
// 7.0. That is why each is a SECOND line of defense and never the only one:
// every ability keeps its own permission_callback, and the rest-write
// hard-block guard still runs inside the execute callback. These catch the case
// where one of those is wrong, not the case where it is absent.

add_filter( 'wp_register_ability_args', 'mswpa_force_no_rest_exposure', 10, 2 );

add_filter( 'wp_register_ability_args', 'mswpa_declare_required_capabilities', 10, 2 );
/**
 * Declare each ability's policy capability to core as `required_capabilities`.
 *
 * Only on WordPress 7.2+, detected by the getter that release added. Earlier
 * versions raise _doing_it_wrong() for the unknown key, so there the args pass
 * through untouched. See mswpa_add_required_capabilities().
 *
 * @param array  $args         Ability registration args.
 * @param string $ability_name Ability being registered.
 * @return array Filtered registration args.
 */
function mswpa_declare_required_capabilities( array $args, string $ability_name ): array {
	return mswpa_add_required_capabilities(
		$args,
		$ability_name,
		method_exists( 'WP_Ability', 'get_required_capabilities' )
	);
}

add_filter( 'wp_ability_validate_input', 'mswpa_validate_ability_input', 10, 3 );
/**
 * Run the rest-write hard-block guard at input-validation time.
 *
 * The guard already runs inside the rest-write execute callback, and that stays
 * the enforcing copy — it is what protects WordPress 6.9 and 7.0, where this
 * filter does not exist. Running it here as well, on 7.1+, buys two things:
 * the block happens before the permission check and before any execute callback
 * work, and it survives a future refactor of that callback.
 *
 * `wp_ability_validate_input` is the right hook for this rather than
 * `wp_ability_permission_result`, which is the other candidate: a WP_Error
 * returned from a permission filter is swallowed by WP_Ability::execute() and
 * replaced with a generic "does not have necessary permission" message, so the
 * agent would never learn WHICH rule it hit. A WP_Error returned here reaches
 * the caller intact, and the guard's specific reason is the useful part — it is
 * what tells the agent to stop retrying variants of a blocked route.
 *
 * @param true|WP_Error $is_valid     Validation result from schema validation.
 * @param mixed         $input        Input being validated.
 * @param string        $ability_name Ability being validated.
 * @return true|WP_Error Validation result.
 */
function mswpa_validate_ability_input( $is_valid, $input, $ability_name ) {
	if ( 'ms-wp-abilities/rest-write' !== mswpa_canonical_ability_name( $ability_name ) || is_wp_error( $is_valid ) ) {
		return $is_valid;
	}
	if ( ! is_array( $input ) || empty( $input['route'] ) || empty( $input['method'] ) ) {
		// Missing required fields — let the execute callback report that.
		return $is_valid;
	}

	$route  = '/' . ltrim( sanitize_text_field( $input['route'] ), '/' );
	$method = strtoupper( sanitize_text_field( $input['method'] ) );
	$body   = ! empty( $input['body'] ) && is_array( $input['body'] ) ? $input['body'] : array();

	$blocked = mswpa_rest_write_blocked_reason( $route, $method, $body );
	if ( $blocked ) {
		return new WP_Error( 'rest_write_blocked', $blocked, array( 'status' => 403 ) );
	}
	return $is_valid;
}

add_filter( 'wp_ability_permission_result', 'mswpa_enforce_capability_floor', 10, 4 );
/**
 * Re-check the capability an ability declares in the policy table.
 *
 * Every ability already checks its own capability in its permission_callback,
 * so on a correct registration this changes nothing — which is the intent. It
 * exists for the incorrect one: an ability added with a copy-pasted callback
 * checking the wrong capability, or a callback that regressed to something
 * permissive, cannot execute while its policy-table entry still names the right
 * capability. AbilityPolicyTest asserts the table matches the registrations, so
 * the two cannot drift apart silently.
 *
 * Denies with `false` rather than a WP_Error on purpose: WP_Ability::execute()
 * discards a permission WP_Error's message and substitutes a generic one, so a
 * specific message here would be written and never read. Explanatory refusals
 * belong in mswpa_validate_ability_input() instead.
 *
 * Abilities outside this plugin's namespace are passed through untouched.
 *
 * @param bool|WP_Error $permission   Result from the ability's permission_callback.
 * @param string        $ability_name Ability being checked.
 * @param mixed         $input        Input for the permission check.
 * @param WP_Ability    $ability      The ability instance.
 * @return bool|WP_Error Permission result.
 */
function mswpa_enforce_capability_floor( $permission, $ability_name, $input, $ability ) {
	unset( $input, $ability );

	if ( ! mswpa_is_own_ability( $ability_name ) ) {
		return $permission;
	}
	// Already denied — nothing to add.
	if ( true !== $permission ) {
		return $permission;
	}

	$required = mswpa_required_capability_for( $ability_name );
	if ( null === $required ) {
		// Registered under this plugin's namespace but absent from the policy
		// table. Fail closed: an unclassified ability is one nothing here has
		// reviewed, and AbilityPolicyTest fails the build for exactly this.
		return false;
	}

	return current_user_can( $required );
}

add_action( 'wp_ability_invoked', 'mswpa_record_ability_invocation', 10, 2 );
/**
 * Record a write-ability invocation to the audit log.
 *
 * Fires before validation and before the permission check, so blocked and
 * denied calls are recorded too — those are the ones with no other trace. See
 * includes/ability-audit-log.php for what is and is not stored.
 *
 * @param string $ability_name Ability that was invoked.
 * @param mixed  $input        Raw input, before normalization.
 * @return void
 */
function mswpa_record_ability_invocation( $ability_name, $input ) {
	if ( ! is_string( $ability_name ) ) {
		return;
	}
	// A call the confirmation gate is running is recorded whatever plugin owns
	// the ability, with how it was confirmed. See mswpa_confirmation_run().
	$outcome = mswpa_confirmation_current_outcome( $ability_name );
	if ( '' === $outcome && ! mswpa_is_write_ability( $ability_name ) ) {
		return;
	}
	if ( '' !== $outcome ) {
		mswpa_confirmation_mark_logged();
	}

	mswpa_audit_record( $ability_name, $input, $outcome );
}

/**
 * Append one entry to the audit log.
 *
 * @param string $ability_name Ability name.
 * @param mixed  $input        Raw input.
 * @param string $confirmation Confirmation outcome, or ''.
 * @return void
 */
function mswpa_audit_record( string $ability_name, $input, string $confirmation = '' ): void {
	$log   = get_option( MSWPA_AUDIT_LOG_OPTION, array() );
	$log   = is_array( $log ) ? $log : array();
	$entry = mswpa_audit_entry( $ability_name, $input, get_current_user_id(), time(), $confirmation );

	update_option( MSWPA_AUDIT_LOG_OPTION, mswpa_audit_append( $log, $entry ), false );
}

// -------------------------------------------------------------------------
// Register custom ability category.
// -------------------------------------------------------------------------
add_action( 'wp_abilities_api_categories_init', 'mswpa_register_categories' );
/**
 * Register the "miriamschwab" ability category.
 *
 * Keep the category's existing registry identifier independently of the ability
 * namespace. Its human-readable label already identifies the plugin.
 *
 * @return void
 */
function mswpa_register_categories() {
	wp_register_ability_category(
		'miriamschwab',
		array(
			'label'       => __( 'MS WordPress Abilities', 'ms-wp-abilities' ),
			'description' => __( 'Abilities registered by the MS WordPress Abilities plugin for AI agent site management.', 'ms-wp-abilities' ),
		)
	);
}

// -------------------------------------------------------------------------
// Register custom abilities.
// -------------------------------------------------------------------------
add_action( 'wp_abilities_api_init', 'mswpa_register_abilities' );
/**
 * Register canonical names and compatibility aliases with identical callbacks.
 *
 * @param string $name Canonical ability name.
 * @param array  $args Registration arguments.
 * @return void
 */
function mswpa_register_ability( string $name, array $args ): void {
	foreach ( mswpa_ability_registrations( $name, $args ) as $registered_name => $registered_args ) {
		wp_register_ability( $registered_name, $registered_args );
	}
}

/**
 * Register all custom abilities in the existing "miriamschwab" category.
 *
 * @return void
 */
function mswpa_register_abilities() {

	// =========================================================================
	// POSTS
	// =========================================================================

	mswpa_register_ability(
		'ms-wp-abilities/get-posts',
		array(
			'label'               => __( 'Get Posts', 'ms-wp-abilities' ),
			'description'         => __( 'Retrieve posts with optional filtering by status, post type, category, tag, and search term.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'per_page'      => array(
						'type'    => 'integer',
						'default' => 10,
						'minimum' => 1,
						'maximum' => 100,
					),
					'status'        => array(
						'type'    => 'string',
						'enum'    => array( 'publish', 'draft', 'pending', 'future', 'private', 'any' ),
						'default' => 'publish',
					),
					'post_type'     => array(
						'type'    => 'string',
						'default' => 'post',
					),
					'search'        => array(
						'type'    => 'string',
						'default' => '',
					),
					'category_name' => array(
						'type'        => 'string',
						'description' => 'Category slug.',
						'default'     => '',
					),
					'tag'           => array(
						'type'        => 'string',
						'description' => 'Tag slug.',
						'default'     => '',
					),
					'orderby'       => array(
						'type'    => 'string',
						'enum'    => array( 'date', 'title', 'modified', 'ID', 'menu_order' ),
						'default' => 'date',
					),
					'order'         => array(
						'type'    => 'string',
						'enum'    => array( 'DESC', 'ASC' ),
						'default' => 'DESC',
					),
					'fields'        => array(
						'type'        => 'array',
						'description' => 'Subset of properties to return, to keep the response small. Omit for all of them. ID is always included so results stay actionable.',
						'items'       => array(
							'type' => 'string',
							'enum' => array( 'ID', 'post_title', 'post_status', 'post_type', 'post_date', 'post_modified', 'post_excerpt', 'categories', 'tags', 'featured_image', 'permalink', 'edit_link' ),
						),
					),
				),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				$args  = array(
					'numberposts'   => isset( $input['per_page'] ) ? absint( $input['per_page'] ) : 10,
					'post_status'   => isset( $input['status'] ) ? sanitize_text_field( $input['status'] ) : 'publish',
					'post_type'     => isset( $input['post_type'] ) ? sanitize_key( $input['post_type'] ) : 'post',
					's'             => isset( $input['search'] ) ? sanitize_text_field( $input['search'] ) : '',
					'category_name' => isset( $input['category_name'] ) ? sanitize_text_field( $input['category_name'] ) : '',
					'tag'           => isset( $input['tag'] ) ? sanitize_text_field( $input['tag'] ) : '',
					'orderby'       => isset( $input['orderby'] ) ? sanitize_key( $input['orderby'] ) : 'date',
					'order'         => isset( $input['order'] ) && strtoupper( $input['order'] ) === 'ASC' ? 'ASC' : 'DESC',
				);
				$posts  = get_posts( $args );
				$fields = mswpa_requested_fields( $input['fields'] ?? null );
				// Each of these costs its own query per post, so skip the work
				// rather than computing a value that is about to be discarded.
				$wants  = static function ( string $field ) use ( $fields ): bool {
					return empty( $fields ) || in_array( $field, $fields, true );
				};
				$result = array();
				foreach ( $posts as $post ) {
					$row = array(
						'ID'             => $post->ID,
						'post_title'     => $post->post_title,
						'post_status'    => $post->post_status,
						'post_type'      => $post->post_type,
						'post_date'      => $post->post_date,
						'post_modified'  => $post->post_modified,
						'post_excerpt'   => $post->post_excerpt,
						'categories'     => $wants( 'categories' ) ? wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) ) : null,
						'tags'           => $wants( 'tags' ) ? wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ) : null,
						'featured_image' => $wants( 'featured_image' ) && has_post_thumbnail( $post->ID ) ? wp_get_attachment_url( get_post_thumbnail_id( $post->ID ) ) : null,
						'permalink'      => $wants( 'permalink' ) ? get_permalink( $post->ID ) : null,
						'edit_link'      => $wants( 'edit_link' ) ? get_edit_post_link( $post->ID, 'raw' ) : null,
					);
					$result[] = mswpa_apply_fields( $row, $fields, array( 'ID' ) );
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/get-pages',
		array(
			'label'               => __( 'Get Pages', 'ms-wp-abilities' ),
			'description'         => __( 'Retrieve pages with optional filtering by status and search term. Returns parent/child hierarchy and menu order.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'per_page' => array(
						'type'    => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 200,
					),
					'status'   => array(
						'type'    => 'string',
						'enum'    => array( 'publish', 'draft', 'pending', 'private', 'any' ),
						'default' => 'any',
					),
					'search'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'parent'   => array(
						'type'        => 'integer',
						'description' => 'Parent page ID. 0 for top-level pages only.',
						'default'     => -1,
					),
					'fields'   => array(
						'type'        => 'array',
						'description' => 'Subset of properties to return, to keep the response small. Omit for all of them. ID is always included so results stay actionable.',
						'items'       => array(
							'type' => 'string',
							'enum' => array( 'ID', 'post_title', 'post_status', 'post_date', 'post_parent', 'menu_order', 'permalink', 'edit_link' ),
						),
					),
				),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'edit_pages' ),
			'execute_callback'    => function ( $input ) {
				$args = array(
					'numberposts' => isset( $input['per_page'] ) ? absint( $input['per_page'] ) : 50,
					'post_status' => isset( $input['status'] ) ? sanitize_text_field( $input['status'] ) : 'any',
					'post_type'   => 'page',
					's'           => isset( $input['search'] ) ? sanitize_text_field( $input['search'] ) : '',
					'orderby'     => 'menu_order',
					'order'       => 'ASC',
				);
				if ( isset( $input['parent'] ) && $input['parent'] >= 0 ) {
					$args['post_parent'] = absint( $input['parent'] );
				}
				$pages  = get_posts( $args );
				$fields = mswpa_requested_fields( $input['fields'] ?? null );
				$wants  = static function ( string $field ) use ( $fields ): bool {
					return empty( $fields ) || in_array( $field, $fields, true );
				};
				$result = array();
				foreach ( $pages as $page ) {
					$row = array(
						'ID'          => $page->ID,
						'post_title'  => $page->post_title,
						'post_status' => $page->post_status,
						'post_date'   => $page->post_date,
						'post_parent' => $page->post_parent,
						'menu_order'  => $page->menu_order,
						'permalink'   => $wants( 'permalink' ) ? get_permalink( $page->ID ) : null,
						'edit_link'   => $wants( 'edit_link' ) ? get_edit_post_link( $page->ID, 'raw' ) : null,
					);
					$result[] = mswpa_apply_fields( $row, $fields, array( 'ID' ) );
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/create-post',
		array(
			'label'               => __( 'Create Post', 'ms-wp-abilities' ),
			'description'         => __( 'Create a new WordPress post. Defaults to draft status. Pass markdown to auto-convert to Gutenberg blocks. Supports meta for Yoast SEO fields and any other post meta. Pass author to credit someone other than the connected user.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'title' ),
				'properties' => array(
					'title'      => array( 'type' => 'string' ),
					'markdown'   => array(
						'type'        => 'string',
						'description' => 'Post body as Markdown. Converted to native Gutenberg blocks server-side. Use this instead of content when the source is a markdown file. YAML frontmatter and a leading H1 are stripped automatically.',
					),
					'content'    => array(
						'type'        => 'string',
						'default'     => '',
						'description' => 'Raw HTML post content. Ignored if markdown is provided.',
					),
					'excerpt'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'status'     => array(
						'type'    => 'string',
						'enum'    => array( 'draft', 'publish', 'pending', 'private' ),
						'default' => 'draft',
					),
					'post_type'  => array(
						'type'    => 'string',
						'default' => 'post',
					),
					'categories' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Category names.',
					),
					'tags'       => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Tag names.',
					),
					'meta'       => array(
						'type'        => 'object',
						'description' => 'Post meta key-value pairs set on creation. Yoast SEO fields: _yoast_wpseo_focuskw, _yoast_wpseo_title, _yoast_wpseo_metadesc.',
					),
					'author'     => array(
						'type'        => array( 'integer', 'string' ),
						'description' => 'User ID or username to credit as the post author. Defaults to the connected user. Naming someone else needs permission to edit others\' posts of this type, and that user must be able to write them.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['title'] ) ) {
					return new WP_Error( 'missing_title', __( 'A post title is required.', 'ms-wp-abilities' ) );
				}
				$post_type = isset( $input['post_type'] ) ? sanitize_key( $input['post_type'] ) : 'post';
				$type_obj  = get_post_type_object( $post_type );
				$author    = mswpa_resolve_post_author(
					$input['author'] ?? null,
					get_current_user_id(),
					function ( $lookup ) {
						$user = is_int( $lookup ) ? get_userdata( $lookup ) : get_user_by( 'login', $lookup );
						return $user ? (int) $user->ID : 0;
					},
					function ( $user_id ) use ( $type_obj ) {
						$edit_others = $type_obj ? $type_obj->cap->edit_others_posts : 'edit_others_posts';
						$edit_posts  = $type_obj ? $type_obj->cap->edit_posts : 'edit_posts';
						return current_user_can( $edit_others ) && user_can( $user_id, $edit_posts );
					}
				);
				if ( 'invalid_author' === $author ) {
					return new WP_Error( 'invalid_author', __( 'No user matches that author ID or username.', 'ms-wp-abilities' ) );
				}
				if ( 'cannot_assign_author' === $author ) {
					return new WP_Error( 'cannot_assign_author', __( 'This post cannot be credited to that user. It needs permission to edit others\' posts of this type, and the author must be able to write them.', 'ms-wp-abilities' ) );
				}
				$allowed  = array( 'draft', 'publish', 'pending', 'private' );
				$status   = isset( $input['status'] ) && in_array( $input['status'], $allowed, true ) ? $input['status'] : 'draft';
				if ( ! empty( $input['markdown'] ) ) {
					$post_content = mswpa_markdown_to_blocks( $input['markdown'] );
				} elseif ( isset( $input['content'] ) ) {
					$post_content = wp_kses_post( $input['content'] );
				} else {
					$post_content = '';
				}
				$postarr  = array(
					'post_title'   => sanitize_text_field( $input['title'] ),
					'post_content' => $post_content,
					'post_excerpt' => isset( $input['excerpt'] ) ? sanitize_textarea_field( $input['excerpt'] ) : '',
					'post_status'  => $status,
					'post_type'    => $post_type,
					'post_author'  => $author,
				);
				if ( ! empty( $input['meta'] ) && is_array( $input['meta'] ) ) {
					$meta_input = array();
					foreach ( $input['meta'] as $key => $value ) {
						$meta_input[ sanitize_key( $key ) ] = sanitize_textarea_field( (string) $value );
					}
					$postarr['meta_input'] = $meta_input;
				}
				$post_id = wp_insert_post( $postarr, true );
				if ( is_wp_error( $post_id ) ) {
					return $post_id;
				}
				if ( ! empty( $input['categories'] ) && is_array( $input['categories'] ) ) {
					$cat_ids = array();
					foreach ( $input['categories'] as $cat_name ) {
						$term = get_term_by( 'name', sanitize_text_field( $cat_name ), 'category' );
						if ( $term ) {
							$cat_ids[] = $term->term_id;
						}
					}
					if ( $cat_ids ) {
						wp_set_post_categories( $post_id, $cat_ids );
					}
				}
				if ( ! empty( $input['tags'] ) && is_array( $input['tags'] ) ) {
					wp_set_post_tags( $post_id, array_map( 'sanitize_text_field', $input['tags'] ) );
				}
				return array(
					'ID'        => $post_id,
					'permalink' => get_permalink( $post_id ),
					'edit_link' => get_edit_post_link( $post_id, 'raw' ),
					'status'    => get_post_status( $post_id ),
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/patch-post-content',
		array(
			'label'               => __( 'Patch Post Content', 'ms-wp-abilities' ),
			'description'         => __( 'Surgical find-and-replace within post content. No preview/apply required. Use for targeted changes: fixing a typo, adding a link, updating a URL, inserting a sentence. Errors if find string not found. Returns replacement count. Copy the find string from the post\'s raw block markup: read it with core/content-query (fields: ["content.raw"]) where the site has it, or rest-get on /wp/v2/posts/{id}?context=edit (/wp/v2/pages/{id} for a page).', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'post_id', 'find', 'replace' ),
				'properties' => array(
					'post_id'     => array( 'type' => 'integer' ),
					'find'        => array(
						'type'        => 'string',
						'description' => 'Exact string to find in post content.',
					),
					'replace'     => array(
						'type'        => 'string',
						'description' => 'String to replace it with.',
					),
					'replace_all' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Replace all occurrences. Default: false (replace first only).',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['post_id'] ) ) {
					return new WP_Error( 'missing_post_id', __( 'A post ID is required.', 'ms-wp-abilities' ) );
				}
				if ( ! isset( $input['find'] ) || '' === $input['find'] ) {
					return new WP_Error( 'missing_find', __( 'A find string is required.', 'ms-wp-abilities' ) );
				}
				if ( ! isset( $input['replace'] ) ) {
					return new WP_Error( 'missing_replace', __( 'A replace string is required.', 'ms-wp-abilities' ) );
				}
				$post_id = absint( $input['post_id'] );
				$post    = get_post( $post_id );
				if ( ! $post ) {
					return new WP_Error( 'post_not_found', __( 'Post not found.', 'ms-wp-abilities' ) );
				}
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					return new WP_Error( 'permission_denied', __( 'You do not have permission to edit this post.', 'ms-wp-abilities' ) );
				}
				$content     = $post->post_content;
				$find        = $input['find'];
				$replace     = $input['replace'];
				$replace_all = rest_sanitize_boolean( $input['replace_all'] ?? false );
				$count       = substr_count( $content, $find );
				if ( 0 === $count ) {
					return new WP_Error( 'string_not_found', __( 'The find string was not found in the post content.', 'ms-wp-abilities' ) );
				}
				if ( $replace_all ) {
					$new_content = str_replace( $find, $replace, $content );
				} else {
					$pos         = strpos( $content, $find );
					$new_content = substr_replace( $content, $replace, $pos, strlen( $find ) );
					$count       = 1;
				}
				$result = wp_update_post(
					array(
						'ID'           => $post_id,
						'post_content' => $new_content,
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return array(
					'ID'                => $post_id,
					'replacements_made' => $count,
					'edit_link'         => get_edit_post_link( $post_id, 'raw' ),
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	// preview-post-update — extended to support `meta` field (key-value pairs).
	mswpa_register_ability(
		'ms-wp-abilities/preview-post-update',
		array(
			'label'               => __( 'Preview Post Update', 'ms-wp-abilities' ),
			'description'         => __( 'Stage a proposed post update server-side and return before/after diff. No changes are made. CORRECT USAGE: (1) Present proposed changes to the user as plain text and ask "Here\'s what I propose... should I go ahead?" (2) Wait for explicit user confirmation. (3) Only then call preview-post-update. (4) Immediately call apply-post-update, as its description says. To base a rewrite on the current content, read its raw block markup first: core/content-query (fields: ["content.raw"]) where the site has it, or rest-get on /wp/v2/posts/{id}?context=edit (/wp/v2/pages/{id} for a page).', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'post_id' ),
				'properties' => array(
					'post_id'    => array( 'type' => 'integer' ),
					'title'      => array( 'type' => 'string' ),
					'content'    => array( 'type' => 'string' ),
					'excerpt'    => array( 'type' => 'string' ),
					'status'     => array(
						'type' => 'string',
						'enum' => array( 'publish', 'draft', 'pending', 'private' ),
					),
					'categories' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Category names. Replaces existing.',
					),
					'tags'       => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Tag names. Replaces existing.',
					),
					'meta'       => array(
						'type'        => 'object',
						'description' => 'Post meta key-value pairs to update.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['post_id'] ) ) {
					return new WP_Error( 'missing_post_id', __( 'A post ID is required.', 'ms-wp-abilities' ) );
				}
				$post_id = absint( $input['post_id'] );
				$post    = get_post( $post_id );
				if ( ! $post ) {
					return new WP_Error( 'post_not_found', __( 'Post not found.', 'ms-wp-abilities' ) );
				}
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					return new WP_Error( 'permission_denied', __( 'You do not have permission to edit this post.', 'ms-wp-abilities' ) );
				}

				$current_categories = wp_get_post_categories( $post_id, array( 'fields' => 'names' ) );
				$current_tags       = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );

				$before   = array(
					'title'      => $post->post_title,
					'excerpt'    => $post->post_excerpt,
					'status'     => $post->post_status,
					'categories' => $current_categories,
					'tags'       => $current_tags,
				);
				$proposed = array();
				$changes  = array();

				if ( isset( $input['title'] ) && $input['title'] !== $post->post_title ) {
					$proposed['title'] = sanitize_text_field( $input['title'] );
					$changes[]         = 'title';
				}
				if ( isset( $input['excerpt'] ) && $input['excerpt'] !== $post->post_excerpt ) {
					$proposed['excerpt'] = sanitize_textarea_field( $input['excerpt'] );
					$changes[]           = 'excerpt';
				}
				if ( isset( $input['content'] ) ) {
					$proposed['content'] = wp_kses_post( $input['content'] );
					$changes[]           = 'content';
				}
				if ( isset( $input['status'] ) && $input['status'] !== $post->post_status ) {
					$proposed['status'] = sanitize_text_field( $input['status'] );
					$changes[]          = 'status';
				}
				if ( isset( $input['categories'] ) ) {
					$proposed['categories'] = array_map( 'sanitize_text_field', $input['categories'] );
					$changes[]              = 'categories';
				}
				if ( isset( $input['tags'] ) ) {
					$proposed['tags'] = array_map( 'sanitize_text_field', $input['tags'] );
					$changes[]        = 'tags';
				}
				if ( isset( $input['meta'] ) && is_array( $input['meta'] ) ) {
					$current_meta = array();
					foreach ( $input['meta'] as $key => $value ) {
						$current_meta[ sanitize_key( $key ) ] = get_post_meta( $post_id, sanitize_key( $key ), true );
					}
					$before['meta']   = $current_meta;
					$proposed['meta'] = array();
					foreach ( $input['meta'] as $key => $value ) {
						$proposed['meta'][ sanitize_key( $key ) ] = sanitize_textarea_field( (string) $value );
					}
					$changes[] = 'meta';
				}

				if ( empty( $changes ) ) {
					return new WP_Error( 'no_changes', __( 'No changes detected.', 'ms-wp-abilities' ) );
				}

				update_user_meta(
					get_current_user_id(),
					'_mswpa_pending_update_' . $post_id,
					array(
						'post_id'      => $post_id,
						'preview_time' => time(),
						'expires'      => time() + MSWPA_PREVIEW_EXPIRY_SECS,
						'raw_input'    => $input,
					)
				);

				return array(
					'post_id'      => $post_id,
					'title'        => $post->post_title,
					'edit_link'    => get_edit_post_link( $post_id, 'raw' ),
					'changes'      => $changes,
					'before'       => $before,
					'proposed'     => $proposed,
					'instructions' => 'Show the user this before/after comparison. Only call ms-wp-abilities/apply-post-update (with this post_id) after they confirm.',
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/apply-post-update',
		array(
			'label'               => __( 'Apply Post Update', 'ms-wp-abilities' ),
			'description'         => __( 'Apply a pending post update staged by preview-post-update. Takes post_id; multiple staged updates can be applied independently.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'post_id' ),
				'properties' => array(
					'post_id' => array( 'type' => 'integer' ),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['post_id'] ) ) {
					return new WP_Error( 'missing_post_id', __( 'A post ID is required.', 'ms-wp-abilities' ) );
				}
				$post_id  = absint( $input['post_id'] );
				$user_id  = get_current_user_id();
				$meta_key = '_mswpa_pending_update_' . $post_id;
				$pending  = get_user_meta( $user_id, $meta_key, true );

				if ( empty( $pending ) || ! is_array( $pending ) ) {
					return new WP_Error(
						'no_pending_update',
						sprintf(
							/* translators: %d: post ID. */
							__( 'No pending update found for post %d. Call preview-post-update first.', 'ms-wp-abilities' ),
							$post_id
						)
					);
				}
				if ( time() > $pending['expires'] ) {
					delete_user_meta( $user_id, $meta_key );
					return new WP_Error( 'preview_expired', __( 'Pending update expired. Call preview-post-update again.', 'ms-wp-abilities' ) );
				}

				$post = get_post( $post_id );
				if ( ! $post ) {
					delete_user_meta( $user_id, $meta_key );
					return new WP_Error( 'post_not_found', __( 'Post not found.', 'ms-wp-abilities' ) );
				}
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					return new WP_Error( 'permission_denied', __( 'You do not have permission to edit this post.', 'ms-wp-abilities' ) );
				}

				$raw     = $pending['raw_input'];
				$updated = array();
				$args    = array( 'ID' => $post_id );

				if ( isset( $raw['title'] ) && '' !== $raw['title'] ) {
					$args['post_title'] = sanitize_text_field( $raw['title'] );
					$updated[] = 'title';
				}
				if ( isset( $raw['content'] ) ) {
					$args['post_content'] = wp_kses_post( $raw['content'] );
					$updated[] = 'content';
				}
				if ( isset( $raw['excerpt'] ) ) {
					$args['post_excerpt'] = sanitize_textarea_field( $raw['excerpt'] );
					$updated[] = 'excerpt';
				}
				if ( isset( $raw['status'] ) ) {
					$allowed = array( 'publish', 'draft', 'pending', 'private' );
					if ( in_array( $raw['status'], $allowed, true ) ) {
						$args['post_status'] = $raw['status'];
						$updated[] = 'status';
					}
				}
				if ( count( $args ) > 1 ) {
					$result = wp_update_post( $args, true );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
				if ( isset( $raw['categories'] ) && is_array( $raw['categories'] ) ) {
					$cat_ids = array();
					foreach ( $raw['categories'] as $cat_name ) {
						$cat_name = sanitize_text_field( $cat_name );
						$term = get_term_by( 'name', $cat_name, 'category' );
						if ( $term ) {
							$cat_ids[] = $term->term_id;
						} else {
							$new_term = wp_insert_term( $cat_name, 'category' );
							if ( ! is_wp_error( $new_term ) ) {
								$cat_ids[] = $new_term['term_id'];
							}
						}
					}
					wp_set_post_categories( $post_id, $cat_ids );
					$updated[] = 'categories';
				}
				if ( isset( $raw['tags'] ) && is_array( $raw['tags'] ) ) {
					wp_set_post_tags( $post_id, array_map( 'sanitize_text_field', $raw['tags'] ) );
					$updated[] = 'tags';
				}
				if ( isset( $raw['meta'] ) && is_array( $raw['meta'] ) ) {
					foreach ( $raw['meta'] as $key => $value ) {
						update_post_meta( $post_id, sanitize_key( $key ), sanitize_textarea_field( (string) $value ) );
					}
					$updated[] = 'meta';
				}

				delete_user_meta( $user_id, $meta_key );

				return array(
					'ID'        => $post_id,
					'updated'   => $updated,
					'permalink' => get_permalink( $post_id ),
					'edit_link' => get_edit_post_link( $post_id, 'raw' ),
				);
			},
			'meta'                => array(
				'mcp'          => array( 'public' => true ),
				// Needs the user's confirmation in a form (includes/confirmation-gate.php).
				'confirmation' => array(
					'message'      => 'mswpa_confirm_message_apply_post_update',
					'irreversible' => false,
				),
			),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/trash-post',
		array(
			'label'               => __( 'Trash Post', 'ms-wp-abilities' ),
			'description'         => __( 'Move a post or page to the trash. Reversible from wp-admin.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'post_id' ),
				'properties' => array(
					'post_id' => array( 'type' => 'integer' ),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'delete_posts' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['post_id'] ) ) {
					return new WP_Error( 'missing_post_id', __( 'A post ID is required.', 'ms-wp-abilities' ) );
				}
				$post_id = absint( $input['post_id'] );
				if ( ! current_user_can( 'delete_post', $post_id ) ) {
					return new WP_Error( 'permission_denied', __( 'You do not have permission to delete this post.', 'ms-wp-abilities' ) );
				}
				$result = wp_trash_post( $post_id );
				if ( ! $result ) {
					return new WP_Error( 'trash_failed', __( 'Failed to trash post.', 'ms-wp-abilities' ) );
				}
				return array(
					'ID'     => $post_id,
					'status' => 'trashed',
				);
			},
			'meta'                => array(
				'mcp'          => array( 'public' => true ),
				// Needs the user's confirmation in a form (includes/confirmation-gate.php).
				'confirmation' => array(
					'message'      => 'mswpa_confirm_message_trash_post',
					'irreversible' => false,
				),
			),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/get-post-meta',
		array(
			'label'               => __( 'Get Post Meta', 'ms-wp-abilities' ),
			'description'         => __( 'Read post meta for a given post. Returns all meta by default, or specific keys if provided.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'post_id' ),
				'properties' => array(
					'post_id' => array( 'type' => 'integer' ),
					'keys'    => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Specific meta keys to retrieve. Omit for all meta.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['post_id'] ) ) {
					return new WP_Error( 'missing_post_id', __( 'A post ID is required.', 'ms-wp-abilities' ) );
				}
				$post_id = absint( $input['post_id'] );
				if ( ! get_post( $post_id ) ) {
					return new WP_Error( 'post_not_found', __( 'Post not found.', 'ms-wp-abilities' ) );
				}
				if ( ! empty( $input['keys'] ) && is_array( $input['keys'] ) ) {
					$result = array();
					foreach ( $input['keys'] as $key ) {
						$result[ sanitize_key( $key ) ] = get_post_meta( $post_id, sanitize_key( $key ), true );
					}
					return $result;
				}
				$all_meta = get_post_meta( $post_id );
				$result   = array();
				foreach ( $all_meta as $key => $values ) {
					$result[ $key ] = count( $values ) === 1 ? $values[0] : $values;
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/get-post-types',
		array(
			'label'               => __( 'Get Post Types', 'ms-wp-abilities' ),
			'description'         => __( 'List all registered public post types.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function () {
				$post_types = get_post_types( array( 'public' => true ), 'objects' );
				$result = array();
				foreach ( $post_types as $pt ) {
					$result[] = array(
						'name'         => $pt->name,
						'label'        => $pt->label,
						'description'  => $pt->description,
						'hierarchical' => $pt->hierarchical,
						'has_archive'  => $pt->has_archive,
					);
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	// =========================================================================
	// TAXONOMY
	// =========================================================================

	mswpa_register_ability(
		'ms-wp-abilities/get-categories',
		array(
			'label'               => __( 'Get Categories', 'ms-wp-abilities' ),
			'description'         => __( 'Retrieve all categories with slugs, post counts, and parent relationships.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'hide_empty' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				$categories = get_categories(
					array(
						'hide_empty' => rest_sanitize_boolean( $input['hide_empty'] ?? false ),
						'orderby'    => 'name',
						'order'      => 'ASC',
					)
				);
				$result = array();
				foreach ( $categories as $cat ) {
					$result[] = array(
						'term_id'     => $cat->term_id,
						'name'        => $cat->name,
						'slug'        => $cat->slug,
						'count'       => $cat->count,
						'parent'      => $cat->parent,
						'description' => $cat->description,
					);
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/get-tags',
		array(
			'label'               => __( 'Get Tags', 'ms-wp-abilities' ),
			'description'         => __( 'Retrieve all post tags with slugs and post counts.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'hide_empty' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				$tags   = get_tags(
					array(
						'hide_empty' => rest_sanitize_boolean( $input['hide_empty'] ?? false ),
						'orderby'    => 'name',
						'order'      => 'ASC',
					)
				);
				$result = array();
				foreach ( $tags as $tag ) {
					$result[] = array(
						'term_id'     => $tag->term_id,
						'name'        => $tag->name,
						'slug'        => $tag->slug,
						'count'       => $tag->count,
						'description' => $tag->description,
					);
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/create-term',
		array(
			'label'               => __( 'Create Term', 'ms-wp-abilities' ),
			'description'         => __( 'Create a new category or tag.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'name', 'taxonomy' ),
				'properties' => array(
					'name'        => array( 'type' => 'string' ),
					'taxonomy'    => array(
						'type' => 'string',
						'enum' => array( 'category', 'post_tag' ),
					),
					'slug'        => array( 'type' => 'string' ),
					'description' => array( 'type' => 'string' ),
					'parent'      => array(
						'type'        => 'integer',
						'description' => 'Parent term ID. Categories only.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'manage_categories' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['name'] ) || empty( $input['taxonomy'] ) ) {
					return new WP_Error( 'missing_fields', __( 'Name and taxonomy are required.', 'ms-wp-abilities' ) );
				}
				$taxonomy = in_array( $input['taxonomy'], array( 'category', 'post_tag' ), true ) ? $input['taxonomy'] : 'category';
				$args     = array();
				if ( ! empty( $input['slug'] ) ) {
					$args['slug'] = sanitize_title( $input['slug'] );
				}
				if ( ! empty( $input['description'] ) ) {
					$args['description'] = sanitize_textarea_field( $input['description'] );
				}
				if ( ! empty( $input['parent'] ) && 'category' === $taxonomy ) {
					$args['parent'] = absint( $input['parent'] );
				}
				$result = wp_insert_term( sanitize_text_field( $input['name'] ), $taxonomy, $args );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$term = get_term( $result['term_id'], $taxonomy );
				return array(
					'term_id'  => $term->term_id,
					'name'     => $term->name,
					'slug'     => $term->slug,
					'taxonomy' => $taxonomy,
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	// =========================================================================
	// MEDIA
	// =========================================================================

	mswpa_register_ability(
		'ms-wp-abilities/get-media',
		array(
			'label'               => __( 'Get Media', 'ms-wp-abilities' ),
			'description'         => __( 'List media library items with optional filtering by mime type and search.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'per_page'  => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 100,
					),
					'mime_type' => array(
						'type'        => 'string',
						'description' => 'e.g. image, image/jpeg, video, application/pdf',
					),
					'search'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'fields'    => array(
						'type'        => 'array',
						'description' => 'Subset of properties to return, to keep the response small. Omit for all of them. ID is always included so results stay actionable.',
						'items'       => array(
							'type' => 'string',
							'enum' => array( 'ID', 'title', 'caption', 'alt', 'url', 'mime_type', 'date', 'width', 'height', 'edit_link' ),
						),
					),
				),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'execute_callback'    => function ( $input ) {
				$args = array(
					'numberposts' => isset( $input['per_page'] ) ? absint( $input['per_page'] ) : 20,
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
					's'           => isset( $input['search'] ) ? sanitize_text_field( $input['search'] ) : '',
				);
				if ( ! empty( $input['mime_type'] ) ) {
					$args['post_mime_type'] = sanitize_text_field( $input['mime_type'] );
				}
				$attachments = get_posts( $args );
				$fields      = mswpa_requested_fields( $input['fields'] ?? null );
				$wants       = static function ( string $field ) use ( $fields ): bool {
					return empty( $fields ) || in_array( $field, $fields, true );
				};
				$needs_meta  = $wants( 'width' ) || $wants( 'height' );
				$result      = array();
				foreach ( $attachments as $att ) {
					$meta = $needs_meta ? wp_get_attachment_metadata( $att->ID ) : array();
					$row  = array(
						'ID'        => $att->ID,
						'title'     => $att->post_title,
						'caption'   => $att->post_excerpt,
						'alt'       => $wants( 'alt' ) ? get_post_meta( $att->ID, '_wp_attachment_image_alt', true ) : null,
						'url'       => $wants( 'url' ) ? wp_get_attachment_url( $att->ID ) : null,
						'mime_type' => $att->post_mime_type,
						'date'      => $att->post_date,
						'width'     => is_array( $meta ) ? ( $meta['width'] ?? null ) : null,
						'height'    => is_array( $meta ) ? ( $meta['height'] ?? null ) : null,
						'edit_link' => $wants( 'edit_link' ) ? get_edit_post_link( $att->ID, 'raw' ) : null,
					);
					$result[] = mswpa_apply_fields( $row, $fields, array( 'ID' ) );
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/update-media-meta',
		array(
			'label'               => __( 'Update Media Meta', 'ms-wp-abilities' ),
			'description'         => __( 'Update alt text, title, caption, or description for a media item. Direct update — no preview step needed for metadata changes.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'ID' ),
				'properties' => array(
					'ID'          => array( 'type' => 'integer' ),
					'alt'         => array( 'type' => 'string' ),
					'title'       => array( 'type' => 'string' ),
					'caption'     => array( 'type' => 'string' ),
					'description' => array( 'type' => 'string' ),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['ID'] ) ) {
					return new WP_Error( 'missing_id', __( 'An attachment ID is required.', 'ms-wp-abilities' ) );
				}
				$att_id  = absint( $input['ID'] );
				$updated = array();
				$args    = array( 'ID' => $att_id );

				if ( isset( $input['title'] ) ) {
					$args['post_title'] = sanitize_text_field( $input['title'] );
					$updated[] = 'title';
				}
				if ( isset( $input['caption'] ) ) {
					$args['post_excerpt'] = sanitize_textarea_field( $input['caption'] );
					$updated[] = 'caption';
				}
				if ( isset( $input['description'] ) ) {
					$args['post_content'] = sanitize_textarea_field( $input['description'] );
					$updated[] = 'description';
				}
				if ( count( $args ) > 1 ) {
					$result = wp_update_post( $args, true );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
				if ( isset( $input['alt'] ) ) {
					update_post_meta( $att_id, '_wp_attachment_image_alt', sanitize_text_field( $input['alt'] ) );
					$updated[] = 'alt';
				}
				return array(
					'ID'      => $att_id,
					'updated' => $updated,
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/request-media-upload',
		array(
			'label'               => __( 'Request Media Upload', 'ms-wp-abilities' ),
			'description'         => __( 'Get one-time links for uploading image files from your own machine to the media library (JPEG, PNG, GIF, WebP, AVIF; up to 10 MB each). Use it when the user wants to upload a local file. Confirm the files with the user first. Each link works once and expires after 10 minutes. Send each file with the returned command from a shell: the raw file as the request body, the token in its header, the file name and alt text percent-encoded in theirs. Never base64-encode the file or put it in an ability call. The response to each upload has the new attachment ID; use update-media-meta to change its title, caption or alt text afterwards.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'count' => array(
						'type'        => 'integer',
						'default'     => 1,
						'minimum'     => 1,
						'maximum'     => MSWPA_UPLOAD_MAX_PER_REQUEST,
						'description' => 'Number of files to upload. One single-use link is issued per file.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'execute_callback'    => function ( $input = null ) {
				$count = isset( $input['count'] ) ? (int) $input['count'] : 1;
				if ( $count < 1 || $count > MSWPA_UPLOAD_MAX_PER_REQUEST ) {
					return new WP_Error(
						'invalid_count',
						/* translators: %d: maximum number of uploads per request. */
						sprintf( __( 'count must be between 1 and %d.', 'ms-wp-abilities' ), MSWPA_UPLOAD_MAX_PER_REQUEST )
					);
				}

				$upload_url = rest_url( MSWPA_UPLOAD_REST_NAMESPACE . MSWPA_UPLOAD_REST_ROUTE );
				$user_id    = get_current_user_id();
				$expires    = time() + MSWPA_UPLOAD_TOKEN_TTL;
				$uploads    = array();

				for ( $i = 0; $i < $count; $i++ ) {
					try {
						$token = bin2hex( random_bytes( 32 ) );
					} catch ( Exception $e ) {
						return new WP_Error( 'token_failed', __( 'Could not generate a secure upload token on this server.', 'ms-wp-abilities' ) );
					}

					set_transient(
						mswpa_upload_token_key( $token ),
						array(
							'user_id' => $user_id,
							'expires' => $expires,
						),
						MSWPA_UPLOAD_TOKEN_TTL
					);

					$uploads[] = array(
						'token'   => $token,
						'command' => mswpa_upload_example_command( $upload_url, $token ),
					);
				}

				return array(
					'upload_url'    => $upload_url,
					'method'        => 'POST',
					'headers'       => array(
						'token'    => MSWPA_UPLOAD_TOKEN_HEADER,
						'filename' => MSWPA_UPLOAD_FILENAME_HEADER,
						'title'    => MSWPA_UPLOAD_TITLE_HEADER,
						'alt'      => MSWPA_UPLOAD_ALT_HEADER,
					),
					'expires_at'    => gmdate( 'c', $expires ),
					'max_bytes'     => mswpa_upload_size_limit( (int) wp_max_upload_size() ),
					'allowed_types' => array_values( mswpa_upload_allowed_mimes() ),
					'uploads'       => $uploads,
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	// =========================================================================
	// USERS
	// =========================================================================

	mswpa_register_ability(
		'ms-wp-abilities/get-users',
		array(
			'label'               => __( 'Get Users', 'ms-wp-abilities' ),
			'description'         => __( 'List users with optional role filtering.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'per_page' => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 100,
					),
					'role'     => array(
						'type'        => 'string',
						'description' => 'e.g. administrator, editor, author, subscriber',
					),
				),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'list_users' ),
			'execute_callback'    => function ( $input ) {
				$args = array(
					'number'  => isset( $input['per_page'] ) ? absint( $input['per_page'] ) : 20,
					'orderby' => 'display_name',
					'order'   => 'ASC',
				);
				if ( ! empty( $input['role'] ) ) {
					$args['role'] = sanitize_key( $input['role'] );
				}
				$users  = get_users( $args );
				$result = array();
				foreach ( $users as $user ) {
					$result[] = array(
						'ID'           => $user->ID,
						'display_name' => $user->display_name,
						'user_email'   => $user->user_email,
						'user_login'   => $user->user_login,
						'roles'        => $user->roles,
						'registered'   => $user->user_registered,
					);
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	// =========================================================================
	// SITE
	// =========================================================================

	mswpa_register_ability(
		'ms-wp-abilities/get-custom-css',
		array(
			'label'               => __( 'Get Custom CSS', 'ms-wp-abilities' ),
			'description'         => __( 'Read the active theme stylesheet identifier and its Additional CSS. Use this before update-custom-css to preserve existing rules and identify the theme to update.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => new stdClass(),
				'additionalProperties' => false,
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'edit_css' ),
			'execute_callback'    => function () {
				$stylesheet = get_stylesheet();
				return array(
					'stylesheet' => $stylesheet,
					'css'        => wp_get_custom_css( $stylesheet ),
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/update-custom-css',
		array(
			'label'               => __( 'Update Custom CSS', 'ms-wp-abilities' ),
			'description'         => __( 'Replace the active theme Additional CSS. Read get-custom-css first and preserve existing rules. Pass its stylesheet identifier; a changed active theme is an error. An empty css string clears Additional CSS.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'stylesheet', 'css' ),
				'properties'           => array(
					'stylesheet' => array(
						'type'        => 'string',
						'description' => __( 'Active theme stylesheet identifier returned by get-custom-css.', 'ms-wp-abilities' ),
					),
					'css'        => array(
						'type'        => 'string',
						'description' => __( 'Complete replacement CSS, without HTML or style tags. Empty string clears existing CSS.', 'ms-wp-abilities' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'edit_css' ),
			'execute_callback'    => function ( $input ) {
				if ( ! isset( $input['stylesheet'], $input['css'] ) || ! is_string( $input['stylesheet'] ) || ! is_string( $input['css'] ) ) {
					return new WP_Error( 'invalid_custom_css_input', __( 'A stylesheet identifier and a CSS string are required.', 'ms-wp-abilities' ) );
				}
				$stylesheet = get_stylesheet();
				if ( $stylesheet !== $input['stylesheet'] ) {
					return new WP_Error( 'stylesheet_mismatch', __( 'The active theme does not match the requested stylesheet. Read get-custom-css again before updating.', 'ms-wp-abilities' ) );
				}
				// Reject anything that starts like markup: a "<" followed by a letter (a tag),
				// "/" (a closing tag, including a truncated "</sty") or "!" (an HTML comment),
				// and a trailing "<". A "<" before a digit or a space is allowed, so CSS range
				// media queries such as (width<600px) work. Stricter than WordPress 7.1's
				// Customizer, which only refuses "</style" (decisions-log Decision 30).
				if ( preg_match( '#<[a-z/!]|<$#i', $input['css'] ) ) {
					return new WP_Error( 'illegal_markup', __( 'HTML is not allowed in Additional CSS.', 'ms-wp-abilities' ) );
				}
				$post = wp_update_custom_css_post( $input['css'], array( 'stylesheet' => $stylesheet ) );
				if ( is_wp_error( $post ) ) {
					return $post;
				}
				return array(
					'ID'         => $post->ID,
					'stylesheet' => $stylesheet,
					'css'        => wp_get_custom_css( $stylesheet ),
				);
			},
			'meta'                => array(
				'mcp'          => array( 'public' => true ),
				// Needs the user's confirmation in a form (includes/confirmation-gate.php).
				'confirmation' => array(
					'message'      => 'mswpa_confirm_message_update_custom_css',
					'irreversible' => false,
				),
			),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/get-site-settings',
		array(
			'label'               => __( 'Get Site Settings', 'ms-wp-abilities' ),
			'description'         => __( 'Read key WordPress site settings: name, description, URL, timezone, date format, posts per page, language, active theme.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'manage_options' ),
			'execute_callback'    => function () {
				return array(
					'blogname'            => get_option( 'blogname' ),
					'blogdescription'     => get_option( 'blogdescription' ),
					'siteurl'             => get_option( 'siteurl' ),
					'home'                => get_option( 'home' ),
					'admin_email'         => get_option( 'admin_email' ),
					'timezone_string'     => get_option( 'timezone_string' ),
					'date_format'         => get_option( 'date_format' ),
					'time_format'         => get_option( 'time_format' ),
					'posts_per_page'      => (int) get_option( 'posts_per_page' ),
					'language'            => get_option( 'WPLANG' ) ? get_option( 'WPLANG' ) : 'en_US',
					'active_theme'        => get_option( 'stylesheet' ),
					'active_theme_name'   => wp_get_theme()->get( 'Name' ),
					'wp_version'          => get_bloginfo( 'version' ),
					'permalink_structure' => get_option( 'permalink_structure' ),
					'comments_open'       => 'open' === get_option( 'default_comment_status' ),
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/get-menus',
		array(
			'label'               => __( 'Get Menus', 'ms-wp-abilities' ),
			'description'         => __( 'List all navigation menus with their items. Pass include_items: false to skip item details.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'include_items' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'edit_theme_options' ),
			'execute_callback'    => function ( $input ) {
				$menus  = wp_get_nav_menus();
				$result = array();
				foreach ( $menus as $menu ) {
					$entry = array(
						'term_id' => $menu->term_id,
						'name'    => $menu->name,
						'slug'    => $menu->slug,
						'count'   => $menu->count,
					);
					if ( rest_sanitize_boolean( $input['include_items'] ?? true ) ) {
						$items = wp_get_nav_menu_items( $menu->term_id );
						$entry['items'] = array();
						if ( $items ) {
							foreach ( $items as $item ) {
								$entry['items'][] = array(
									'ID'         => $item->ID,
									'title'      => $item->title,
									'url'        => $item->url,
									'type'       => $item->type,
									'object'     => $item->object,
									'object_id'  => $item->object_id,
									'parent'     => $item->menu_item_parent,
									'menu_order' => $item->menu_order,
								);
							}
						}
					}
					$result[] = $entry;
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	// =========================================================================
	// PLUGINS
	// =========================================================================

	mswpa_register_ability(
		'ms-wp-abilities/get-plugins',
		array(
			'label'               => __( 'Get Plugins', 'ms-wp-abilities' ),
			'description'         => __( 'List all installed plugins with name, version, active status, and whether an update is available.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'status' => array(
						'type'    => 'string',
						'enum'    => array( 'all', 'active', 'inactive' ),
						'default' => 'all',
					),
				),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'activate_plugins' ),
			'execute_callback'    => function ( $input ) {
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$plugins        = get_plugins();
				$active_plugins = get_option( 'active_plugins', array() );
				$update_plugins = get_site_transient( 'update_plugins' );
				$status_filter  = isset( $input['status'] ) ? $input['status'] : 'all';
				$result         = array();

				foreach ( $plugins as $plugin_file => $plugin_data ) {
					$is_active = in_array( $plugin_file, $active_plugins, true );
					if ( 'active' === $status_filter && ! $is_active ) {
						continue;
					}
					if ( 'inactive' === $status_filter && $is_active ) {
						continue;
					}
					$update_available = isset( $update_plugins->response[ $plugin_file ] );
					$new_version      = $update_available ? $update_plugins->response[ $plugin_file ]->new_version : null;
					$result[] = array(
						'plugin_file'      => $plugin_file,
						'name'             => $plugin_data['Name'],
						'version'          => $plugin_data['Version'],
						'description'      => $plugin_data['Description'],
						'author'           => $plugin_data['Author'],
						'active'           => $is_active,
						'update_available' => $update_available,
						'new_version'      => $new_version,
						'plugin_url'       => $plugin_data['PluginURI'],
					);
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/install-plugin',
		array(
			'label'               => __( 'Install Plugin', 'ms-wp-abilities' ),
			'description'         => __( 'Install a plugin from the WordPress.org plugin directory by its slug. Does not activate after install unless activate: true is passed.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'slug' ),
				'properties' => array(
					'slug'     => array(
						'type'        => 'string',
						'description' => 'WordPress.org plugin slug, e.g. woocommerce.',
					),
					'activate' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['slug'] ) ) {
					return new WP_Error( 'missing_slug', __( 'A plugin slug is required.', 'ms-wp-abilities' ) );
				}
				$slug = sanitize_key( $input['slug'] );

				require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';

				$api = plugins_api(
					'plugin_information',
					array(
						'slug'   => $slug,
						'fields' => array(
							'sections' => false,
							'reviews'  => false,
						),
					)
				);
				if ( is_wp_error( $api ) || ! is_object( $api ) ) {
					return new WP_Error(
						'plugin_not_found',
						sprintf(
							/* translators: %s: plugin slug. */
							__( 'Plugin "%s" not found on WordPress.org.', 'ms-wp-abilities' ),
							$slug
						)
					);
				}

				$upgrader = new Plugin_Upgrader( new WP_Ajax_Upgrader_Skin() );
				$result   = $upgrader->install( $api->download_link );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( ! $result ) {
					return new WP_Error( 'install_failed', __( 'Plugin installation failed.', 'ms-wp-abilities' ) );
				}

				$plugin_file = $upgrader->plugin_info();
				$activated   = false;
				if ( rest_sanitize_boolean( $input['activate'] ?? false ) && $plugin_file ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
					$activate_result = activate_plugin( $plugin_file );
					$activated       = ! is_wp_error( $activate_result );
				}

				return array(
					'slug'        => $slug,
					'name'        => $api->name,
					'version'     => $api->version,
					'plugin_file' => $plugin_file,
					'installed'   => true,
					'activated'   => $activated,
				);
			},
			'meta'                => array(
				'mcp'          => array( 'public' => true ),
				// Needs the user's confirmation in a form (includes/confirmation-gate.php).
				'confirmation' => array(
					'message'      => 'mswpa_confirm_message_install_plugin',
					'irreversible' => false,
				),
			),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/activate-plugin',
		array(
			'label'               => __( 'Activate Plugin', 'ms-wp-abilities' ),
			'description'         => __( 'Activate an installed plugin by its plugin file path (e.g. woocommerce/woocommerce.php). Get plugin file paths from get-plugins.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'plugin_file' ),
				'properties' => array(
					'plugin_file' => array(
						'type'        => 'string',
						'description' => 'Plugin file path, e.g. woocommerce/woocommerce.php.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'activate_plugins' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['plugin_file'] ) ) {
					return new WP_Error( 'missing_plugin_file', __( 'A plugin file path is required.', 'ms-wp-abilities' ) );
				}
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				$plugin_file = sanitize_text_field( $input['plugin_file'] );
				if ( ! file_exists( WP_PLUGIN_DIR . '/' . $plugin_file ) ) {
					return new WP_Error( 'plugin_not_installed', __( 'Plugin is not installed.', 'ms-wp-abilities' ) );
				}
				$result = activate_plugin( $plugin_file );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return array(
					'plugin_file' => $plugin_file,
					'activated'   => true,
				);
			},
			'meta'                => array(
				'mcp'          => array( 'public' => true ),
				// Needs the user's confirmation in a form (includes/confirmation-gate.php).
				'confirmation' => array(
					'message'      => 'mswpa_confirm_message_activate_plugin',
					'irreversible' => false,
				),
			),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/update-plugin',
		array(
			'label'               => __( 'Update Plugin', 'ms-wp-abilities' ),
			'description'         => __( 'Update a plugin to its latest version. Use get-available-updates to find plugins with updates, then get-plugins for the plugin_file path.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'plugin_file' ),
				'properties' => array(
					'plugin_file' => array(
						'type'        => 'string',
						'description' => 'Plugin file path, e.g. woocommerce/woocommerce.php.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'update_plugins' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['plugin_file'] ) ) {
					return new WP_Error( 'missing_plugin_file', __( 'A plugin file path is required.', 'ms-wp-abilities' ) );
				}
				require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';
				require_once ABSPATH . 'wp-admin/includes/plugin.php';

				$plugin_file    = sanitize_text_field( $input['plugin_file'] );
				$update_plugins = get_site_transient( 'update_plugins' );

				if ( ! isset( $update_plugins->response[ $plugin_file ] ) ) {
					return new WP_Error( 'no_update', __( 'No update available for this plugin.', 'ms-wp-abilities' ) );
				}

				$upgrader = new Plugin_Upgrader( new WP_Ajax_Upgrader_Skin() );
				$result   = $upgrader->upgrade( $plugin_file );
				if ( is_wp_error( $result ) ) {
					return $result;
				}

				$plugins = get_plugins();
				return array(
					'plugin_file' => $plugin_file,
					'updated'     => true,
					'new_version' => $plugins[ $plugin_file ]['Version'] ?? null,
				);
			},
			'meta'                => array(
				'mcp'          => array( 'public' => true ),
				// Needs the user's confirmation in a form (includes/confirmation-gate.php).
				'confirmation' => array(
					'message'      => 'mswpa_confirm_message_update_plugin',
					'irreversible' => false,
				),
			),
		)
	);

	// =========================================================================
	// THEMES
	// =========================================================================

	mswpa_register_ability(
		'ms-wp-abilities/get-themes',
		array(
			'label'               => __( 'Get Themes', 'ms-wp-abilities' ),
			'description'         => __( 'List all installed themes with version, author, active status, and whether an update is available.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'permission_callback' => fn() => current_user_can( 'switch_themes' ),
			'execute_callback'    => function () {
				$themes        = wp_get_themes();
				$active_theme  = get_option( 'stylesheet' );
				$update_themes = get_site_transient( 'update_themes' );
				$result        = array();
				foreach ( $themes as $slug => $theme ) {
					$update_available = isset( $update_themes->response[ $slug ] );
					$result[] = array(
						'slug'             => $slug,
						'name'             => $theme->get( 'Name' ),
						'version'          => $theme->get( 'Version' ),
						'author'           => $theme->get( 'Author' ),
						'description'      => $theme->get( 'Description' ),
						'active'           => $slug === $active_theme,
						'update_available' => $update_available,
						'new_version'      => $update_available ? $update_themes->response[ $slug ]['new_version'] : null,
					);
				}
				return $result;
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/update-theme',
		array(
			'label'               => __( 'Update Theme', 'ms-wp-abilities' ),
			'description'         => __( 'Update a theme to its latest version. Use get-available-updates to find themes with updates, then get-themes for the slug.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'slug' ),
				'properties' => array(
					'slug' => array(
						'type'        => 'string',
						'description' => 'Theme directory slug.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'update_themes' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['slug'] ) ) {
					return new WP_Error( 'missing_slug', __( 'A theme slug is required.', 'ms-wp-abilities' ) );
				}
				require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';

				$slug          = sanitize_key( $input['slug'] );
				$update_themes = get_site_transient( 'update_themes' );

				if ( ! isset( $update_themes->response[ $slug ] ) ) {
					return new WP_Error( 'no_update', __( 'No update available for this theme.', 'ms-wp-abilities' ) );
				}

				$upgrader = new Theme_Upgrader( new WP_Ajax_Upgrader_Skin() );
				$result   = $upgrader->upgrade( $slug );
				if ( is_wp_error( $result ) ) {
					return $result;
				}

				$theme = wp_get_theme( $slug );
				return array(
					'slug'        => $slug,
					'updated'     => true,
					'new_version' => $theme->get( 'Version' ),
				);
			},
			'meta'                => array(
				'mcp'          => array( 'public' => true ),
				// Needs the user's confirmation in a form (includes/confirmation-gate.php).
				'confirmation' => array(
					'message'      => 'mswpa_confirm_message_update_theme',
					'irreversible' => false,
				),
			),
		)
	);

	// =========================================================================
	// UPDATES
	// =========================================================================

	mswpa_register_ability(
		'ms-wp-abilities/get-available-updates',
		array(
			'label'               => __( 'Get Available Updates', 'ms-wp-abilities' ),
			'description'         => __( 'Check what plugin, theme, and WordPress core updates are available. Uses cached update data.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'update_plugins' ),
			'execute_callback'    => function () {
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}

				$plugins        = get_plugins();
				$update_plugins = get_site_transient( 'update_plugins' );
				$plugin_updates = array();
				if ( ! empty( $update_plugins->response ) ) {
					foreach ( $update_plugins->response as $plugin_file => $update_data ) {
						$plugin_updates[] = array(
							'plugin_file'     => $plugin_file,
							'name'            => $plugins[ $plugin_file ]['Name'] ?? $plugin_file,
							'current_version' => $plugins[ $plugin_file ]['Version'] ?? null,
							'new_version'     => $update_data->new_version,
						);
					}
				}

				$themes        = wp_get_themes();
				$update_themes = get_site_transient( 'update_themes' );
				$theme_updates = array();
				if ( ! empty( $update_themes->response ) ) {
					foreach ( $update_themes->response as $slug => $update_data ) {
						$theme = $themes[ $slug ] ?? null;
						$theme_updates[] = array(
							'slug'            => $slug,
							'name'            => $theme ? $theme->get( 'Name' ) : $slug,
							'current_version' => $theme ? $theme->get( 'Version' ) : null,
							'new_version'     => $update_data['new_version'],
						);
					}
				}

				$update_core = get_site_transient( 'update_core' );
				$core_update = null;
				if ( ! empty( $update_core->updates ) ) {
					foreach ( $update_core->updates as $update ) {
						if ( 'upgrade' === $update->response ) {
							$core_update = array(
								'current_version' => get_bloginfo( 'version' ),
								'new_version'     => $update->current,
							);
							break;
						}
					}
				}

				return array(
					'plugins'       => $plugin_updates,
					'themes'        => $theme_updates,
					'core'          => $core_update,
					'total_updates' => count( $plugin_updates ) + count( $theme_updates ) + ( $core_update ? 1 : 0 ),
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	// =========================================================================
	// REST BRIDGE
	// =========================================================================
	// Generic access to any registered REST route (core or third-party) for
	// cases not covered by a dedicated ability above. Read is unrestricted;
	// write is confirmed conversationally by the agent before every call and
	// hard-blocked here for a short list of especially destructive routes
	// regardless of what was agreed in conversation.

	mswpa_register_ability(
		'ms-wp-abilities/rest-get',
		array(
			'label'               => __( 'REST Get', 'ms-wp-abilities' ),
			'description'         => __( 'Call any registered WordPress REST API route with GET only — core or a third-party plugin\'s namespace (e.g. comments, WooCommerce, Gravity Forms). Use this before concluding that a feature or piece of data isn\'t available, or asking the user to clarify — most plugins register their own REST namespace matching their slug (e.g. angie/angie.php → /angie/v1, wordpress-seo/wp-seo.php → /yoast/v1). Query that namespace root directly (e.g. /angie/v1) rather than the global index (/) — the full site index can be hundreds of KB and exceed output limits; only fall back to / and filter its routes by keyword if the namespace can\'t be guessed. This ability cannot issue any write method.', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'route' ),
				'properties' => array(
					'route'  => array(
						'type'        => 'string',
						'description' => 'REST route, e.g. /wp/v2/comments or /wc/v3/orders.',
					),
					'params' => array(
						'type'        => 'object',
						'description' => 'Query parameters for the request.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['route'] ) ) {
					return new WP_Error( 'missing_route', __( 'A REST route is required.', 'ms-wp-abilities' ) );
				}
				$route   = '/' . ltrim( sanitize_text_field( $input['route'] ), '/' );
				$request = new WP_REST_Request( 'GET', $route );
				if ( ! empty( $input['params'] ) && is_array( $input['params'] ) ) {
					foreach ( $input['params'] as $key => $value ) {
						$request->set_param( sanitize_key( $key ), $value );
					}
				}
				$response = rest_do_request( $request );
				$status   = $response->get_status();
				$data     = $response->get_data();
				if ( $status >= 400 ) {
					$message = is_array( $data ) && isset( $data['message'] ) ? $data['message'] : __( 'REST request failed.', 'ms-wp-abilities' );
					return new WP_Error( 'rest_get_failed', $message, array( 'status' => $status ) );
				}
				return array(
					'status' => $status,
					'data'   => $data,
				);
			},
			'meta'                => array( 'mcp' => array( 'public' => true ) ),
		)
	);

	mswpa_register_ability(
		'ms-wp-abilities/rest-write',
		array(
			'label'               => __( 'REST Write', 'ms-wp-abilities' ),
			'description'         => __( 'Call any registered WordPress REST API route with a write method (POST, PUT, PATCH, DELETE) — core or a third-party plugin\'s namespace. Use this before concluding that a write action isn\'t possible — most plugins register their own REST namespace matching their slug (e.g. angie/angie.php → /angie/v1); check that namespace\'s routes with rest-get rather than assuming no endpoint exists. Before calling, state the exact route, method and payload to the user in plain language. Hard-blocked regardless of confirmation: any write to /wp/v2/users, DELETE on /wp/v2/plugins, any write to /wp/v2/settings, and any force=true (permanent delete bypassing trash).', 'ms-wp-abilities' ),
			'category'            => 'miriamschwab',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'route', 'method' ),
				'properties' => array(
					'route'  => array(
						'type'        => 'string',
						'description' => 'REST route, e.g. /wp/v2/comments/45.',
					),
					'method' => array(
						'type' => 'string',
						'enum' => array( 'POST', 'PUT', 'PATCH', 'DELETE' ),
					),
					'body'   => array(
						'type'        => 'object',
						'description' => 'Request body / params for the write.',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => fn() => current_user_can( 'edit_posts' ),
			'execute_callback'    => function ( $input ) {
				if ( empty( $input['route'] ) || empty( $input['method'] ) ) {
					return new WP_Error( 'missing_fields', __( 'A route and method are required.', 'ms-wp-abilities' ) );
				}
				$method = strtoupper( sanitize_text_field( $input['method'] ) );
				if ( ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
					return new WP_Error( 'invalid_method', __( 'Method must be POST, PUT, PATCH, or DELETE.', 'ms-wp-abilities' ) );
				}
				$route = '/' . ltrim( sanitize_text_field( $input['route'] ), '/' );
				// Normalize body keys BEFORE the block check, so the guard inspects the
				// exact keys that will be dispatched below. Checking raw keys here and
				// normalizing at dispatch would let {"Force": true} pass the guard and
				// still arrive at the endpoint as "force".
				$body = ! empty( $input['body'] ) && is_array( $input['body'] ) ? mswpa_normalize_rest_body( $input['body'] ) : array();

				$blocked = mswpa_rest_write_blocked_reason( $route, $method, $body );
				if ( $blocked ) {
					return new WP_Error( 'rest_write_blocked', $blocked, array( 'status' => 403 ) );
				}

				$request = new WP_REST_Request( $method, $route );
				foreach ( $body as $key => $value ) {
					$request->set_param( $key, $value );
				}
				$response = rest_do_request( $request );
				$status   = $response->get_status();
				$data     = $response->get_data();
				if ( $status >= 400 ) {
					$message = is_array( $data ) && isset( $data['message'] ) ? $data['message'] : __( 'REST request failed.', 'ms-wp-abilities' );
					return new WP_Error( 'rest_write_failed', $message, array( 'status' => $status ) );
				}
				return array(
					'status' => $status,
					'data'   => $data,
				);
			},
			'meta'                => array(
				'mcp'          => array( 'public' => true ),
				// Needs the user's confirmation in a form (includes/confirmation-gate.php).
				'confirmation' => array(
					'message'      => 'mswpa_confirm_message_rest_write',
					'irreversible' => false,
				),
			),
		)
	);
}

// -------------------------------------------------------------------------
// Confirmation gate: risky abilities confirmed by the user through MCP
// elicitation. The pure logic is in includes/confirmation-gate.php; this part
// touches WordPress and the MCP Adapter. Decision 28,
// spec-elicitation-confirmation.md.
// -------------------------------------------------------------------------

/**
 * Whether the MCP Adapter can host the confirmation tool (0.7.0+).
 *
 * Only direct tools can ask the user anything, and only adapter 0.7.0 added the
 * call context and the input-required result. On an older adapter there is no
 * gate, so nothing is blocked and tagged abilities keep today's behavior.
 *
 * @return bool True when the gate is active.
 */
function mswpa_confirmation_gate_available(): bool {
	return class_exists( '\\WP\\MCP\\Domain\\Tools\\McpTool' )
		&& class_exists( '\\WP\\MCP\\Domain\\Tools\\McpInputRequired' )
		&& class_exists( '\\WP\\MCP\\Domain\\Tools\\McpToolCallContext' )
		&& is_callable( array( '\\WP\\MCP\\Domain\\Tools\\McpTool', 'fromArray' ) );
}

/**
 * Whether an ability needs confirmation, looked up by its canonical name.
 *
 * Canonicalizing first means a `miriamschwab/` alias answers exactly as its
 * canonical ability does (2026-12-05).
 *
 * @param string $ability_name Ability name, canonical or alias.
 * @return bool True when the ability carries a confirmation tag.
 */
function mswpa_ability_needs_confirmation( string $ability_name ): bool {
	$canonical = mswpa_canonical_ability_name( $ability_name );
	if ( '' === $canonical || ! wp_has_ability( $canonical ) ) {
		return false;
	}
	$ability = wp_get_ability( $canonical );
	return $ability instanceof WP_Ability && mswpa_confirmation_config( $ability->get_meta() )['tagged'];
}

/**
 * Whether the MCP Adapter would let a client call this ability.
 *
 * @param WP_Ability $ability The ability.
 * @return bool True when it is MCP-public and a tool.
 */
function mswpa_confirmation_ability_is_exposed( WP_Ability $ability ): bool {
	$meta = $ability->get_meta();
	if ( ! mswpa_ability_is_mcp_tool( $meta ) ) {
		return false;
	}
	if ( is_callable( array( '\\WP\\MCP\\Abilities\\McpAbilityExposure', 'is_public' ) ) ) {
		return (bool) call_user_func( array( '\\WP\\MCP\\Abilities\\McpAbilityExposure', 'is_public' ), $ability );
	}
	return mswpa_ability_is_mcp_public( $meta );
}

/**
 * Canonical names of every MCP-exposed ability that needs confirmation.
 *
 * @return string[] Ability names, sorted.
 */
function mswpa_confirmation_tagged_abilities(): array {
	$names = array();
	foreach ( mswpa_query_abilities( '', '', '' ) as $ability ) {
		if ( ! $ability instanceof WP_Ability || ! mswpa_confirmation_config( $ability->get_meta() )['tagged'] ) {
			continue;
		}
		if ( mswpa_confirmation_ability_is_exposed( $ability ) ) {
			$names[ mswpa_canonical_ability_name( $ability->get_name() ) ] = true;
		}
	}
	$names = array_keys( $names );
	sort( $names, SORT_STRING );
	return $names;
}

add_filter( 'wp_register_ability_args', 'mswpa_confirmation_describe_ability', 20, 2 );
/**
 * Tell agents how to call a tagged ability, in its own description.
 *
 * Added at registration rather than written into each description, because only
 * this plugin knows whether the gate exists on this site: another plugin's
 * ability is tagged whether or not this one is active. Where the adapter can't
 * host the gate, the sentence asks for confirmation in conversation instead.
 *
 * @param array  $args         Ability registration args.
 * @param string $ability_name Ability being registered.
 * @return array Filtered args.
 */
function mswpa_confirmation_describe_ability( array $args, string $ability_name ): array {
	unset( $ability_name );
	$meta = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : array();
	if ( ! mswpa_confirmation_config( $meta )['tagged'] ) {
		return $args;
	}
	$suffix      = mswpa_confirmation_gate_available()
		? mswpa_confirmation_description_suffix()
		: __( 'State the exact change to the user and wait for their explicit yes before calling.', 'ms-wp-abilities' );
	$description = isset( $args['description'] ) && is_string( $args['description'] ) ? rtrim( $args['description'] ) : '';
	if ( false === strpos( $description, $suffix ) ) {
		$args['description'] = '' === $description ? $suffix : $description . ' ' . $suffix;
	}
	return $args;
}

add_filter( 'mcp_adapter_default_server_config', 'mswpa_confirmation_server_config', 20 );
/**
 * Add the confirmation tool to the adapter's default server.
 *
 * `tools` takes McpTool objects as well as ability names. The tool is a direct
 * tool, which is the only kind the adapter lets ask the user a question.
 *
 * @param mixed $config Default server config.
 * @return mixed Config with the tool added, or unchanged.
 */
function mswpa_confirmation_server_config( $config ) {
	if ( ! is_array( $config ) || ! mswpa_confirmation_gate_available() ) {
		return $config;
	}
	$tool = call_user_func(
		array( '\\WP\\MCP\\Domain\\Tools\\McpTool', 'fromArray' ),
		array(
			'name'        => MSWPA_CONFIRM_TOOL_NAME,
			'title'       => __( 'Execute Ability With Confirmation', 'ms-wp-abilities' ),
			'description' => mswpa_confirmation_tool_description( mswpa_confirmation_tagged_abilities() ),
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'ability_name' => array(
						'type'        => 'string',
						'description' => __( 'The full name of the ability to run, e.g. ms-wp-abilities/trash-post.', 'ms-wp-abilities' ),
					),
					'parameters'   => array(
						'type'        => 'object',
						'description' => __( 'Parameters to pass to the ability.', 'ms-wp-abilities' ),
					),
				),
				'required'   => array( 'ability_name', 'parameters' ),
			),
			'annotations' => array(
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => false,
				'openWorldHint'   => false,
			),
			'handler'     => 'mswpa_confirmation_tool_handler',
			// Each round checks the target ability's own permission; this only
			// keeps anonymous requests out.
			'permission'  => 'is_user_logged_in',
		)
	);
	if ( ! is_object( $tool ) || is_wp_error( $tool ) ) {
		return $config;
	}
	$tools           = isset( $config['tools'] ) && is_array( $config['tools'] ) ? $config['tools'] : array();
	$tools[]         = $tool;
	$config['tools'] = $tools;
	return $config;
}

add_filter( 'mcp_adapter_pre_tool_call', 'mswpa_confirmation_block_bypass', 10, 4 );
/**
 * Refuse a tagged ability called any way but through the confirmation tool.
 *
 * Covers `mcp-adapter-execute-ability` (looking through to the ability it would
 * run) and any ability-backed tool on any server whose ability is tagged. Every
 * name is canonicalized, so an alias doesn't get around it. Without this block an
 * agent could skip the form, so don't remove it to "simplify" the gate.
 *
 * Only the MCP path: the core abilities REST API for other plugins' tagged
 * abilities stays as it is (Decision 28, choice 5).
 *
 * @param mixed  $args      Tool arguments, or a WP_Error from an earlier filter.
 * @param string $tool_name Tool being called.
 * @param mixed  $mcp_tool  The McpTool instance.
 * @param mixed  $server    The server.
 * @return mixed The arguments, or a WP_Error that stops the call.
 */
function mswpa_confirmation_block_bypass( $args, $tool_name, $mcp_tool = null, $server = null ) {
	unset( $server );
	if ( is_wp_error( $args ) || ! mswpa_confirmation_gate_available() ) {
		return $args;
	}

	$backing = null;
	if ( is_object( $mcp_tool ) && method_exists( $mcp_tool, 'is_ability_backed' ) ) {
		if ( $mcp_tool->is_ability_backed() ) {
			$context = method_exists( $mcp_tool, 'get_observability_context' ) ? $mcp_tool->get_observability_context() : array();
			$backing = is_array( $context ) && isset( $context['ability_name'] ) && is_string( $context['ability_name'] ) ? $context['ability_name'] : null;
			if ( null === $backing && 'mcp-adapter-execute-ability' === $tool_name ) {
				$backing = 'mcp-adapter/execute-ability';
			}
		}
	} elseif ( 'mcp-adapter-execute-ability' === $tool_name ) {
		$backing = 'mcp-adapter/execute-ability';
	}

	$blocked = mswpa_confirmation_blocked_ability( $backing, $args, 'mswpa_ability_needs_confirmation' );
	if ( null === $blocked ) {
		return $args;
	}

	$logged_input = $args;
	if ( is_array( $args ) && 'mcp-adapter/execute-ability' === $backing ) {
		$logged_input = $args['parameters'] ?? array();
	}
	mswpa_audit_record( $blocked, $logged_input, MSWPA_CONFIRMATION_REDIRECTED );

	return new WP_Error( 'confirmation_required', mswpa_confirmation_redirect_message( $blocked ) );
}

/**
 * State of the gate call in progress, read by the audit log hook.
 *
 * @param string $op      `get`, `begin`, `logged` or `end`.
 * @param string $outcome Outcome to record (with `begin`).
 * @param string $ability Ability being run (with `begin`).
 * @return array{outcome: string, ability: string, logged: bool} The state after the operation.
 */
function mswpa_confirmation_state( string $op = 'get', string $outcome = '', string $ability = '' ): array {
	static $state = array(
		'outcome' => '',
		'ability' => '',
		'logged'  => false,
	);
	if ( 'begin' === $op ) {
		$state = array(
			'outcome' => $outcome,
			'ability' => mswpa_canonical_ability_name( $ability ),
			'logged'  => false,
		);
	} elseif ( 'logged' === $op ) {
		$state['logged'] = true;
	} elseif ( 'end' === $op ) {
		$state = array(
			'outcome' => '',
			'ability' => '',
			'logged'  => false,
		);
	}
	return $state;
}

/**
 * The confirmation outcome to record for an ability being invoked, or ''.
 *
 * @param string $ability_name Ability being invoked.
 * @return string Outcome, or '' when the gate isn't running this ability.
 */
function mswpa_confirmation_current_outcome( string $ability_name ): string {
	$state = mswpa_confirmation_state();
	if ( '' === $state['outcome'] || $state['logged'] || mswpa_canonical_ability_name( $ability_name ) !== $state['ability'] ) {
		return '';
	}
	return $state['outcome'];
}

/**
 * Note that the audit log hook recorded the gate call in progress.
 *
 * @return void
 */
function mswpa_confirmation_mark_logged(): void {
	mswpa_confirmation_state( 'logged' );
}

/**
 * Normalize an ability's input the way WP_Ability::execute() will.
 *
 * The approval binds a hash of this, so it must be what actually runs.
 *
 * @param WP_Ability $ability    The ability.
 * @param mixed      $parameters Parameters from the tool call.
 * @return mixed Normalized input.
 */
function mswpa_confirmation_prepare_input( WP_Ability $ability, $parameters ) {
	if ( is_callable( array( '\\WP\\MCP\\Domain\\Utils\\AbilityArgumentNormalizer', 'normalize' ) ) ) {
		$parameters = call_user_func( array( '\\WP\\MCP\\Domain\\Utils\\AbilityArgumentNormalizer', 'normalize' ), $ability, $parameters );
	}
	return $ability->normalize_input( $parameters );
}

/**
 * Validate input and check permission, as every round must before asking or running.
 *
 * @param WP_Ability $ability The ability.
 * @param mixed      $input   Normalized input.
 * @return true|WP_Error True, or the reason the call can't go ahead.
 */
function mswpa_confirmation_check_call( WP_Ability $ability, $input ) {
	$valid = $ability->validate_input( $input );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	$permission = $ability->check_permissions( $input );
	if ( true !== $permission ) {
		return new WP_Error(
			'ability_invalid_permissions',
			sprintf(
				/* translators: %s: ability name. */
				__( 'You don\'t have permission to run %s.', 'ms-wp-abilities' ),
				$ability->get_name()
			)
		);
	}
	return true;
}

/**
 * Run the ability, recording how it was confirmed.
 *
 * WP_Ability::execute() validates and checks permission again, then fires
 * `wp_ability_invoked`, where mswpa_record_ability_invocation() writes the entry
 * with this outcome. Before WordPress 7.1 that action doesn't exist, so the entry
 * is written here instead.
 *
 * @param WP_Ability $ability The ability.
 * @param mixed      $input   Normalized input.
 * @param string     $outcome `confirmed` or `unconfirmed`.
 * @return mixed The ability's result.
 */
function mswpa_confirmation_run( WP_Ability $ability, $input, string $outcome ) {
	mswpa_confirmation_state( 'begin', $outcome, $ability->get_name() );
	try {
		$result = $ability->execute( $input );
		$state  = mswpa_confirmation_state();
		if ( ! $state['logged'] ) {
			mswpa_audit_record( mswpa_canonical_ability_name( $ability->get_name() ), $input, $outcome );
		}
	} finally {
		mswpa_confirmation_state( 'end' );
	}
	return $result;
}

/**
 * Record a refused round and build the error the agent gets.
 *
 * @param string $ability Canonical ability name.
 * @param mixed  $input   Input.
 * @param string $reason  Short reason code for the log.
 * @param string $message Message for the agent.
 * @return WP_Error The error.
 */
function mswpa_confirmation_refuse( string $ability, $input, string $reason, string $message ): WP_Error {
	mswpa_audit_record( $ability, $input, MSWPA_CONFIRMATION_REFUSED . ':' . $reason );
	return new WP_Error( 'confirmation_refused', $message );
}

/**
 * Ask the user: an input-required result with the form and the approval ID.
 *
 * @param string $message Confirmation message.
 * @param string $id      Approval ID, sent back by the client as requestState.
 * @return object The McpInputRequired result.
 */
function mswpa_confirmation_ask( string $message, string $id ) {
	$class = '\\WP\\MCP\\Domain\\Tools\\McpInputRequired';
	return new $class( mswpa_confirmation_input_requests( $message ), $id );
}

/**
 * Handler of the execute-ability-with-confirmation tool.
 *
 * Runs again from the start on every round: the adapter keeps no PHP request
 * waiting for the user. The first round stores a pending approval and asks; the
 * retry carries the approval ID (requestState) and the user's answer, and is
 * checked against everything the approval was bound to. The adapter checks the
 * protocol shape only, so everything about meaning is checked here.
 *
 * @param mixed $args    Tool arguments: ability_name and parameters.
 * @param mixed $context McpToolCallContext, or null.
 * @return mixed The ability's result, an input-required result, a plain
 *               "declined" result, or a WP_Error.
 */
function mswpa_confirmation_tool_handler( $args, $context = null ) {
	$args      = is_array( $args ) ? $args : array();
	$requested = isset( $args['ability_name'] ) && is_string( $args['ability_name'] ) ? $args['ability_name'] : '';
	$canonical = mswpa_canonical_ability_name( $requested );
	$ability   = ( '' !== $canonical && wp_has_ability( $canonical ) ) ? wp_get_ability( $canonical ) : null;

	// 1. Only registered, MCP-exposed, tagged abilities.
	if ( ! $ability instanceof WP_Ability || ! mswpa_confirmation_ability_is_exposed( $ability ) ) {
		return new WP_Error(
			'ability_not_found',
			sprintf(
				/* translators: %s: ability name. */
				__( 'Ability "%s" is not available through MCP on this site.', 'ms-wp-abilities' ),
				$requested
			)
		);
	}
	$config = mswpa_confirmation_config( $ability->get_meta() );
	if ( ! $config['tagged'] ) {
		return new WP_Error(
			'confirmation_not_needed',
			sprintf(
				/* translators: %s: ability name. */
				__( '%s doesn\'t need confirmation. Call it with execute-ability.', 'ms-wp-abilities' ),
				$canonical
			)
		);
	}

	// 2. Validate and check permission on every round, before asking or using an approval.
	$input = mswpa_confirmation_prepare_input( $ability, $args['parameters'] ?? null );
	$check = mswpa_confirmation_check_call( $ability, $input );
	if ( is_wp_error( $check ) ) {
		return $check;
	}

	$has_context   = is_object( $context ) && method_exists( $context, 'client_supports_elicitation' );
	$supports_form = $has_context && $context->client_supports_elicitation( 'form' );
	$continuation  = $has_context && method_exists( $context, 'is_continuation' ) && $context->is_continuation();

	$binding = mswpa_confirmation_binding(
		get_current_user_id(),
		get_current_blog_id(),
		mswpa_confirmation_app_password_uuid(),
		MSWPA_CONFIRM_TOOL_NAME,
		$canonical,
		$input
	);

	// 3. First round.
	if ( ! $continuation ) {
		if ( ! $supports_form ) {
			// Decision 28, choice 1: a client without forms gets today's behavior.
			return mswpa_confirmation_run( $ability, $input, MSWPA_CONFIRMATION_UNCONFIRMED );
		}
		$message = mswpa_confirmation_message( $config, is_array( $input ) ? $input : array() );
		if ( null === $message ) {
			return mswpa_confirmation_refuse( $canonical, $input, 'no-message', __( 'This ability\'s confirmation message could not be built, so it can\'t run.', 'ms-wp-abilities' ) );
		}
		$id = bin2hex( random_bytes( 16 ) );
		if ( ! add_option( MSWPA_CONFIRM_OPTION_PREFIX . $id, mswpa_confirmation_record( $binding, time() ), '', false ) ) {
			return new WP_Error( 'confirmation_store_failed', __( 'Could not store the pending confirmation. Try again.', 'ms-wp-abilities' ) );
		}
		return mswpa_confirmation_ask( $message, $id );
	}

	// 4. Later rounds: check everything.
	$id = method_exists( $context, 'request_state' ) ? $context->request_state() : null;
	if ( ! mswpa_confirmation_is_valid_id( $id ) ) {
		return mswpa_confirmation_refuse( $canonical, $input, 'bad-state', __( 'The confirmation state is missing or malformed. Call the tool again without it to start over.', 'ms-wp-abilities' ) );
	}
	$option = MSWPA_CONFIRM_OPTION_PREFIX . $id;
	$reason = mswpa_confirmation_check_record( get_option( $option, false ), $binding, time() );
	if ( '' !== $reason ) {
		if ( 'expired' === $reason || 'malformed' === $reason ) {
			delete_option( $option );
		}
		$messages = array(
			'missing'   => __( 'This confirmation is unknown or was already used. Nothing ran. Start over if the user still wants this.', 'ms-wp-abilities' ),
			'malformed' => __( 'This confirmation is unreadable. Nothing ran. Start over if the user still wants this.', 'ms-wp-abilities' ),
			'expired'   => __( 'This confirmation expired after 10 minutes. Nothing ran. Start over if the user still wants this.', 'ms-wp-abilities' ),
			'mismatch'  => __( 'This confirmation was given for a different request (another user, client, ability or parameters). Nothing ran.', 'ms-wp-abilities' ),
		);
		return mswpa_confirmation_refuse( $canonical, $input, $reason, $messages[ $reason ] ?? $messages['missing'] );
	}

	// 5. Read the answer strictly.
	$answer = mswpa_confirmation_read_answer( method_exists( $context, 'input_responses' ) ? $context->input_responses() : null );
	if ( 'missing' === $answer ) {
		$message = mswpa_confirmation_message( $config, is_array( $input ) ? $input : array() );
		if ( null === $message ) {
			delete_option( $option );
			return mswpa_confirmation_refuse( $canonical, $input, 'no-message', __( 'This ability\'s confirmation message could not be built, so it can\'t run.', 'ms-wp-abilities' ) );
		}
		return mswpa_confirmation_ask( $message, $id );
	}
	if ( 'decline' === $answer ) {
		delete_option( $option );
		mswpa_audit_record( $canonical, $input, MSWPA_CONFIRMATION_DECLINED );
		return array(
			'declined' => true,
			'message'  => __( 'The user declined. Don\'t retry this unless they ask again.', 'ms-wp-abilities' ),
		);
	}
	if ( 'allow' !== $answer ) {
		delete_option( $option );
		return mswpa_confirmation_refuse( $canonical, $input, 'invalid-answer', __( 'The confirmation answer was not a clear yes. Nothing ran.', 'ms-wp-abilities' ) );
	}

	// 6. Use the approval once: only the request whose delete succeeds runs it.
	if ( ! delete_option( $option ) ) {
		return mswpa_confirmation_refuse( $canonical, $input, 'already-used', __( 'This confirmation was already used. Nothing ran again.', 'ms-wp-abilities' ) );
	}
	return mswpa_confirmation_run( $ability, $input, MSWPA_CONFIRMATION_CONFIRMED );
}

/**
 * UUID of the Application Password that authenticated this request, or ''.
 *
 * Binds an approval to one client: two MCP clients of the same user use
 * different Application Passwords. '' for cookie or other authentication, which
 * still binds to the user and blog.
 *
 * @return string The UUID, or ''.
 */
function mswpa_confirmation_app_password_uuid(): string {
	if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
		return '';
	}
	$uuid = rest_get_authenticated_app_password();
	return is_string( $uuid ) ? $uuid : '';
}

add_action( 'init', 'mswpa_confirmation_schedule_cleanup' );
/**
 * Schedule the daily sweep of expired approvals.
 *
 * @return void
 */
function mswpa_confirmation_schedule_cleanup(): void {
	if ( ! wp_next_scheduled( 'mswpa_confirmation_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mswpa_confirmation_cleanup' );
	}
}

add_action( 'mswpa_confirmation_cleanup', 'mswpa_confirmation_cleanup_expired' );
/**
 * Delete pending approvals that expired without being answered.
 *
 * @return void
 */
function mswpa_confirmation_cleanup_expired(): void {
	global $wpdb;
	$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Option names by prefix; there is no API for that, and a cron sweep must not be cached.
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( MSWPA_CONFIRM_OPTION_PREFIX ) . '%'
		)
	);
	$now   = time();
	foreach ( (array) $names as $name ) {
		if ( mswpa_confirmation_record_is_stale( get_option( $name, false ), $now ) ) {
			delete_option( $name );
		}
	}
}

register_deactivation_hook( __FILE__, 'mswpa_confirmation_unschedule_cleanup' );
/**
 * Remove the cleanup event when the plugin is deactivated.
 *
 * @return void
 */
function mswpa_confirmation_unschedule_cleanup(): void {
	wp_clear_scheduled_hook( 'mswpa_confirmation_cleanup' );
}

// -------------------------------------------------------------------------
// Confirmation messages, one per tagged ability. Each says exactly what the
// user is agreeing to, from the validated input, and never includes secrets.
// -------------------------------------------------------------------------

/**
 * Plain text from a title or name that may hold entities or tags.
 *
 * @param mixed $text Raw text.
 * @param int   $max  Maximum characters.
 * @return string Plain, shortened text.
 */
function mswpa_confirm_plain( $text, int $max = 120 ): string {
	return mswpa_confirmation_short( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ), $max );
}

/**
 * Confirmation message for trash-post.
 *
 * @param array $input Validated input.
 * @return string The message.
 */
function mswpa_confirm_message_trash_post( array $input ): string {
	$post_id = absint( $input['post_id'] ?? 0 );
	$post    = $post_id ? get_post( $post_id ) : null;
	if ( ! $post instanceof WP_Post ) {
		/* translators: %d: post ID. */
		return sprintf( __( 'Move post %d to the trash? No post with this ID was found, so it will fail.', 'ms-wp-abilities' ), $post_id );
	}
	$type   = get_post_type_object( $post->post_type );
	$status = get_post_status_object( $post->post_status );
	$title  = '' === trim( $post->post_title ) ? __( '(no title)', 'ms-wp-abilities' ) : mswpa_confirm_plain( $post->post_title );
	return sprintf(
		/* translators: 1: post title, 2: post type, 3: post ID, 4: post status, 5: post date. */
		__( 'Move "%1$s" (%2$s %3$d, %4$s, dated %5$s) to the trash? It can be restored from the trash in wp-admin.', 'ms-wp-abilities' ),
		$title,
		$type ? mswpa_confirm_plain( $type->labels->singular_name, 40 ) : $post->post_type,
		$post_id,
		$status ? mswpa_confirm_plain( $status->label, 40 ) : $post->post_status,
		get_the_date( 'Y-m-d', $post )
	);
}

/**
 * Confirmation message for apply-post-update: which fields change, and to what.
 *
 * @param array $input Validated input.
 * @return string The message.
 */
function mswpa_confirm_message_apply_post_update( array $input ): string {
	$post_id = absint( $input['post_id'] ?? 0 );
	$pending = get_user_meta( get_current_user_id(), '_mswpa_pending_update_' . $post_id, true );
	$post    = $post_id ? get_post( $post_id ) : null;
	$title   = $post instanceof WP_Post && '' !== trim( $post->post_title ) ? mswpa_confirm_plain( $post->post_title ) : __( '(no title)', 'ms-wp-abilities' );
	if ( ! is_array( $pending ) || empty( $pending['raw_input'] ) || ! is_array( $pending['raw_input'] ) ) {
		/* translators: %d: post ID. */
		return sprintf( __( 'Apply a staged update to post %d? No update is staged for it, so it will fail.', 'ms-wp-abilities' ), $post_id );
	}
	$raw     = $pending['raw_input'];
	$changes = array();
	if ( isset( $raw['title'] ) && '' !== $raw['title'] ) {
		/* translators: %s: new title. */
		$changes[] = sprintf( __( 'title to "%s"', 'ms-wp-abilities' ), mswpa_confirm_plain( $raw['title'] ) );
	}
	if ( isset( $raw['status'] ) ) {
		/* translators: %s: new status. */
		$changes[] = sprintf( __( 'status to %s', 'ms-wp-abilities' ), mswpa_confirmation_short( $raw['status'], 20 ) );
	}
	if ( isset( $raw['content'] ) ) {
		$changes[] = sprintf(
			/* translators: 1: new length, 2: current length, both in characters. */
			__( 'content (%1$d characters, now %2$d)', 'ms-wp-abilities' ),
			mb_strlen( (string) $raw['content'] ),
			$post instanceof WP_Post ? mb_strlen( $post->post_content ) : 0
		);
	}
	if ( isset( $raw['excerpt'] ) ) {
		/* translators: %s: new excerpt, shortened. */
		$changes[] = sprintf( __( 'excerpt to "%s"', 'ms-wp-abilities' ), mswpa_confirm_plain( $raw['excerpt'], 80 ) );
	}
	if ( isset( $raw['categories'] ) && is_array( $raw['categories'] ) ) {
		/* translators: %s: category names. */
		$changes[] = sprintf( __( 'categories to %s', 'ms-wp-abilities' ), mswpa_confirm_plain( implode( ', ', array_map( 'strval', $raw['categories'] ) ), 100 ) );
	}
	if ( isset( $raw['tags'] ) && is_array( $raw['tags'] ) ) {
		/* translators: %s: tag names. */
		$changes[] = sprintf( __( 'tags to %s', 'ms-wp-abilities' ), mswpa_confirm_plain( implode( ', ', array_map( 'strval', $raw['tags'] ) ), 100 ) );
	}
	if ( isset( $raw['meta'] ) && is_array( $raw['meta'] ) ) {
		/* translators: %s: meta keys. */
		$changes[] = sprintf( __( 'meta %s', 'ms-wp-abilities' ), mswpa_confirm_plain( implode( ', ', array_map( 'strval', array_keys( $raw['meta'] ) ) ), 100 ) );
	}
	return sprintf(
		/* translators: 1: post title, 2: post ID, 3: list of changes. */
		__( 'Apply the staged update to "%1$s" (post %2$d)? It changes: %3$s. Earlier versions stay in the post\'s revisions.', 'ms-wp-abilities' ),
		$title,
		$post_id,
		$changes ? implode( '; ', $changes ) : __( 'nothing', 'ms-wp-abilities' )
	);
}

/**
 * Confirmation message for update-custom-css.
 *
 * @param array $input Validated input.
 * @return string The message.
 */
function mswpa_confirm_message_update_custom_css( array $input ): string {
	$stylesheet = isset( $input['stylesheet'] ) && is_string( $input['stylesheet'] ) ? $input['stylesheet'] : '';
	$css        = isset( $input['css'] ) && is_string( $input['css'] ) ? $input['css'] : '';
	$theme      = wp_get_theme( $stylesheet );
	$name       = $theme->exists() ? mswpa_confirm_plain( $theme->get( 'Name' ), 60 ) : $stylesheet;
	$current    = mb_strlen( wp_get_custom_css( $stylesheet ) );
	if ( '' === trim( $css ) ) {
		/* translators: 1: theme name, 2: current length in characters. */
		return sprintf( __( 'Clear all Additional CSS for the %1$s theme (%2$d characters now)? This replaces the whole site\'s custom CSS.', 'ms-wp-abilities' ), $name, $current );
	}
	return sprintf(
		/* translators: 1: theme name, 2: current length, 3: new length, both in characters. */
		__( 'Replace the Additional CSS for the %1$s theme (%2$d characters now, %3$d after)? This replaces the whole site\'s custom CSS. Earlier versions stay in its revisions.', 'ms-wp-abilities' ),
		$name,
		$current,
		mb_strlen( $css )
	);
}

/**
 * Confirmation message for install-plugin.
 *
 * @param array $input Validated input.
 * @return string The message.
 */
function mswpa_confirm_message_install_plugin( array $input ): string {
	$slug     = sanitize_key( (string) ( $input['slug'] ?? '' ) );
	$activate = rest_sanitize_boolean( $input['activate'] ?? false );
	require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
	$api = plugins_api(
		'plugin_information',
		array(
			'slug'   => $slug,
			'fields' => array(
				'sections' => false,
				'reviews'  => false,
				'banners'  => false,
				'icons'    => false,
				'versions' => false,
			),
		)
	);
	if ( is_wp_error( $api ) || ! is_object( $api ) || empty( $api->name ) ) {
		/* translators: %s: plugin slug. */
		return sprintf( __( 'Install the plugin "%s" from WordPress.org? It wasn\'t found there, so it will fail.', 'ms-wp-abilities' ), $slug );
	}
	if ( $activate ) {
		/* translators: 1: plugin name, 2: version, 3: slug. */
		$format = __( 'Install %1$s %2$s (slug %3$s) from WordPress.org and activate it?', 'ms-wp-abilities' );
	} else {
		/* translators: 1: plugin name, 2: version, 3: slug. */
		$format = __( 'Install %1$s %2$s (slug %3$s) from WordPress.org? It won\'t be activated.', 'ms-wp-abilities' );
	}
	return sprintf(
		$format,
		mswpa_confirm_plain( $api->name, 80 ),
		mswpa_confirmation_short( $api->version ?? '', 20 ),
		$slug
	);
}

/**
 * Confirmation message for activate-plugin.
 *
 * @param array $input Validated input.
 * @return string The message.
 */
function mswpa_confirm_message_activate_plugin( array $input ): string {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$file    = sanitize_text_field( (string) ( $input['plugin_file'] ?? '' ) );
	$plugins = get_plugins();
	if ( ! isset( $plugins[ $file ] ) ) {
		/* translators: %s: plugin file. */
		return sprintf( __( 'Activate the plugin %s? It isn\'t installed, so it will fail.', 'ms-wp-abilities' ), mswpa_confirmation_short( $file, 100 ) );
	}
	return sprintf(
		/* translators: 1: plugin name, 2: version, 3: plugin file. */
		__( 'Activate %1$s %2$s (%3$s)?', 'ms-wp-abilities' ),
		mswpa_confirm_plain( $plugins[ $file ]['Name'], 80 ),
		mswpa_confirmation_short( $plugins[ $file ]['Version'], 20 ),
		$file
	);
}

/**
 * Confirmation message for update-plugin.
 *
 * @param array $input Validated input.
 * @return string The message.
 */
function mswpa_confirm_message_update_plugin( array $input ): string {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$file    = sanitize_text_field( (string) ( $input['plugin_file'] ?? '' ) );
	$plugins = get_plugins();
	$updates = get_site_transient( 'update_plugins' );
	$name    = isset( $plugins[ $file ] ) ? mswpa_confirm_plain( $plugins[ $file ]['Name'], 80 ) : mswpa_confirmation_short( $file, 100 );
	if ( ! is_object( $updates ) || ! isset( $updates->response[ $file ] ) ) {
		/* translators: %s: plugin name. */
		return sprintf( __( 'Update %s? No update is available for it, so it will fail.', 'ms-wp-abilities' ), $name );
	}
	$new = is_object( $updates->response[ $file ] ) ? ( $updates->response[ $file ]->new_version ?? '' ) : '';
	return sprintf(
		/* translators: 1: plugin name, 2: current version, 3: new version. */
		__( 'Update %1$s from %2$s to %3$s?', 'ms-wp-abilities' ),
		$name,
		mswpa_confirmation_short( $plugins[ $file ]['Version'] ?? '', 20 ),
		mswpa_confirmation_short( $new, 20 )
	);
}

/**
 * Confirmation message for update-theme.
 *
 * @param array $input Validated input.
 * @return string The message.
 */
function mswpa_confirm_message_update_theme( array $input ): string {
	$slug    = sanitize_key( (string) ( $input['slug'] ?? '' ) );
	$theme   = wp_get_theme( $slug );
	$updates = get_site_transient( 'update_themes' );
	$name    = $theme->exists() ? mswpa_confirm_plain( $theme->get( 'Name' ), 80 ) : $slug;
	if ( ! is_object( $updates ) || ! isset( $updates->response[ $slug ] ) ) {
		/* translators: %s: theme name. */
		return sprintf( __( 'Update the %s theme? No update is available for it, so it will fail.', 'ms-wp-abilities' ), $name );
	}
	$response = (array) $updates->response[ $slug ];
	return sprintf(
		/* translators: 1: theme name, 2: current version, 3: new version. */
		__( 'Update the %1$s theme from %2$s to %3$s?', 'ms-wp-abilities' ),
		$name,
		mswpa_confirmation_short( $theme->get( 'Version' ), 20 ),
		mswpa_confirmation_short( $response['new_version'] ?? '', 20 )
	);
}

/**
 * Confirmation message for rest-write: method, route, and the body's keys with short values.
 *
 * Body keys are shown as the dispatcher will send them (sanitize_key()), and any
 * key that looks like it holds a secret is hidden.
 *
 * @param array $input Validated input.
 * @return string The message.
 */
function mswpa_confirm_message_rest_write( array $input ): string {
	$method  = strtoupper( sanitize_text_field( (string) ( $input['method'] ?? '' ) ) );
	$route   = '/' . ltrim( sanitize_text_field( (string) ( $input['route'] ?? '' ) ), '/' );
	$body    = ! empty( $input['body'] ) && is_array( $input['body'] ) ? mswpa_normalize_rest_body( $input['body'] ) : array();
	$summary = mswpa_confirmation_fields_summary( $body );
	if ( '' === $summary ) {
		/* translators: 1: HTTP method, 2: REST route. */
		$message = sprintf( __( 'Send %1$s %2$s with no body?', 'ms-wp-abilities' ), $method, mswpa_confirmation_short( $route, 200 ) );
	} else {
		/* translators: 1: HTTP method, 2: REST route, 3: body fields. */
		$message = sprintf( __( 'Send %1$s %2$s with %3$s?', 'ms-wp-abilities' ), $method, mswpa_confirmation_short( $route, 200 ), $summary );
	}
	if ( 'DELETE' === $method ) {
		$message .= ' ' . __( 'On some routes a DELETE can\'t be undone.', 'ms-wp-abilities' );
	}
	return $message;
}

// -------------------------------------------------------------------------
// Markdown to Gutenberg blocks converter.
// -------------------------------------------------------------------------

/**
 * Convert a Markdown string to serialized Gutenberg block markup.
 * Strips YAML frontmatter and a leading H1 (post title is set separately).
 *
 * @param string $markdown Markdown source.
 * @return string Serialized Gutenberg block markup.
 */
function mswpa_markdown_to_blocks( string $markdown ): string {
	// Strip YAML frontmatter.
	$markdown = preg_replace( '/^---\s*\n.*?\n---\s*\n/s', '', $markdown );

	// Strip leading H1.
	$markdown = preg_replace( '/^#\s+[^\n]+\n?/', '', ltrim( $markdown ) );

	$lines  = explode( "\n", str_replace( "\r\n", "\n", $markdown ) );
	$blocks = array();
	$i      = 0;
	$total  = count( $lines );

	while ( $i < $total ) {
		$line = $lines[ $i ];

		// Fenced code block.
		if ( preg_match( '/^```/', $line ) ) {
			$code_lines = array();
			++$i;
			while ( $i < $total && ! preg_match( '/^```\s*$/', $lines[ $i ] ) ) {
				$code_lines[] = $lines[ $i ];
				++$i;
			}
			$code     = htmlspecialchars( implode( "\n", $code_lines ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$blocks[] = "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>" . $code . "</code></pre>\n<!-- /wp:code -->";
			++$i;
			continue;
		}

		// Horizontal rule.
		if ( preg_match( '/^(-{3,}|\*{3,}|_{3,})\s*$/', $line ) ) {
			$blocks[] = "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->";
			++$i;
			continue;
		}

		// Heading.
		if ( preg_match( '/^(#{1,6})\s+(.+)$/', $line, $m ) ) {
			$level    = min( 6, strlen( $m[1] ) );
			$text     = mswpa_inline_md( trim( $m[2] ) );
			$blocks[] = "<!-- wp:heading {\"level\":{$level}} -->\n<h{$level} class=\"wp-block-heading\">{$text}</h{$level}>\n<!-- /wp:heading -->";
			++$i;
			continue;
		}

		// Unordered list group.
		if ( preg_match( '/^[-*+]\s+/', $line ) ) {
			$items = array();
			while ( $i < $total && preg_match( '/^[-*+]\s+(.+)$/', $lines[ $i ], $m ) ) {
				$items[] = '<li>' . mswpa_inline_md( $m[1] ) . '</li>';
				++$i;
			}
			$blocks[] = "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode( '', $items ) . "</ul>\n<!-- /wp:list -->";
			continue;
		}

		// Ordered list group.
		if ( preg_match( '/^\d+\.\s+/', $line ) ) {
			$items = array();
			while ( $i < $total && preg_match( '/^\d+\.\s+(.+)$/', $lines[ $i ], $m ) ) {
				$items[] = '<li>' . mswpa_inline_md( $m[1] ) . '</li>';
				++$i;
			}
			$blocks[] = "<!-- wp:list {\"ordered\":true} -->\n<ol class=\"wp-block-list\">" . implode( '', $items ) . "</ol>\n<!-- /wp:list -->";
			continue;
		}

		// Empty line.
		if ( trim( $line ) === '' ) {
			++$i;
			continue;
		}

		// Paragraph: collect consecutive lines until a blank line or block-level element.
		$para_lines = array();
		while ( $i < $total ) {
			$l = $lines[ $i ];
			if ( trim( $l ) === '' ) {
				break;
			}
			if ( preg_match( '/^#{1,6}\s/', $l ) ) {
				break;
			}
			if ( preg_match( '/^[-*+]\s/', $l ) ) {
				break;
			}
			if ( preg_match( '/^\d+\.\s/', $l ) ) {
				break;
			}
			if ( preg_match( '/^(-{3,}|\*{3,}|_{3,})\s*$/', $l ) ) {
				break;
			}
			if ( preg_match( '/^```/', $l ) ) {
				break;
			}
			$para_lines[] = $l;
			++$i;
		}
		if ( $para_lines ) {
			$text     = mswpa_inline_md( implode( ' ', $para_lines ) );
			$blocks[] = "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->";
		}
	}

	return implode( "\n\n", $blocks );
}

/**
 * Apply inline Markdown formatting (bold, italic, links, inline code).
 *
 * @param string $text Inline Markdown text.
 * @return string HTML with inline formatting applied.
 */
function mswpa_inline_md( string $text ): string {
	// Protect inline code from other substitutions.
	$placeholders = array();
	$text         = preg_replace_callback(
		'/`([^`]+)`/',
		function ( $m ) use ( &$placeholders ) {
			$key                  = "\x00" . count( $placeholders ) . "\x00";
			$placeholders[ $key ] = '<code>' . htmlspecialchars( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '</code>';
			return $key;
		},
		$text
	);

	// Links — label may contain **bold** or *italic*.
	$text = preg_replace_callback(
		'/\[([^\]]*)\]\(([^)]+)\)/',
		function ( $m ) {
			$label = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $m[1] );
			$label = preg_replace( '/\*([^*]+)\*/', '<em>$1</em>', $label );
			return '<a href="' . esc_url( $m[2] ) . '">' . $label . '</a>';
		},
		$text
	);

	// Bold: **text**.
	$text = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text );

	// Italic: *text* (not adjacent to another *).
	$text = preg_replace( '/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/', '<em>$1</em>', $text );

	// Restore inline code.
	foreach ( $placeholders as $key => $val ) {
		$text = str_replace( $key, $val, $text );
	}

	return $text;
}

// -------------------------------------------------------------------------
// MCP server instructions: publish the ability catalog at connection time.
// -------------------------------------------------------------------------
// The adapter's default server carries three meta-tools, so an agent has to
// spend a discover-abilities call before it can act. Writing the catalog into
// the server's own instructions removes that round trip for every client, not
// just ones with the right local config -- the portability argument from
// decisions-log Decision 15, applied to the server rather than one ability.
//
// The filter is MCP Adapter 0.5.0+. On older adapters it never fires and the
// server keeps its stock description, which is the correct degradation: this
// plugin declares no adapter version floor.

add_filter( 'mcp_adapter_default_server_config', 'mswpa_catalog_server_description' );
/**
 * Append the site's ability catalog to the default MCP server's description.
 *
 * DefaultServerFactory passes `server_description` to McpAdapter::create_server()
 * as the server's `instructions`, which the MCP `initialize` response returns to
 * the client. Everything the catalog needs is registered by this point: the
 * factory builds servers on `mcp_adapter_init`, which fires after
 * `wp_abilities_api_init`.
 *
 * Enumeration lives here rather than in includes/ability-catalog.php because it
 * needs wp_get_abilities() and WP_Ability; the builder there takes plain arrays
 * so it can be unit-tested against the two stubs in tests/bootstrap.php.
 *
 * The catalog lists every MCP-exposed ability on the site, not only this
 * plugin's -- it describes what that server offers, and a list covering a third
 * of it would be worse than none. Consistent with
 * mswpa_enable_core_abilities_mcp_access(), which already reaches outside this
 * plugin's namespace.
 *
 * @param mixed $config Default server config from the MCP Adapter.
 * @return mixed Config with `server_description` extended, or unchanged.
 */
function mswpa_catalog_server_description( $config ) {
	if ( ! is_array( $config ) ) {
		return $config;
	}

	// MCP Adapter 0.6.0+ owns the exposure rule; mirror it locally on older ones.
	$delegate = null;
	if ( is_callable( array( '\\WP\\MCP\\Abilities\\McpAbilityExposure', 'is_meta_public' ) ) ) {
		$delegate = array( '\\WP\\MCP\\Abilities\\McpAbilityExposure', 'is_meta_public' );
	}

	$rows = array();
	foreach ( mswpa_query_abilities( '', '', '' ) as $ability ) {
		if ( ! $ability instanceof WP_Ability ) {
			continue;
		}
		$meta = $ability->get_meta();
		if ( ! mswpa_ability_is_mcp_public( $meta, $delegate ) ) {
			continue;
		}
		// Resources and prompts are not callable with execute-ability.
		if ( ! mswpa_ability_is_mcp_tool( $meta ) ) {
			continue;
		}
		$rows[] = array(
			'name'        => $ability->get_name(),
			'label'       => $ability->get_label(),
			'description' => $ability->get_description(),
		);
	}

	$extra   = mswpa_confirmation_gate_available() ? mswpa_confirmation_catalog_sentence( mswpa_confirmation_tagged_abilities() ) : '';
	$catalog = mswpa_build_ability_catalog( $rows, $extra );
	if ( '' === $catalog ) {
		return $config;
	}

	$base = isset( $config['server_description'] ) && is_string( $config['server_description'] )
		? rtrim( $config['server_description'] )
		: '';

	$config['server_description'] = '' === $base ? $catalog : $base . "\n\n" . $catalog;

	return $config;
}

// -------------------------------------------------------------------------
// Admin UI: browse and filter registered abilities.
// -------------------------------------------------------------------------

// -------------------------------------------------------------------------
// Default author for content the agent account creates.
// See includes/default-author.php.
// -------------------------------------------------------------------------
add_filter( 'wp_insert_post_data', 'mswpa_apply_default_author', 10, 4 );
add_filter( 'wp_insert_attachment_data', 'mswpa_apply_default_author', 10, 4 );
/**
 * Credit new content created by the agent account to the chosen person.
 *
 * @param array $data                Slashed, sanitized post data about to be inserted.
 * @param array $postarr             Raw post data passed to wp_insert_post().
 * @param array $unsanitized_postarr Unsanitized post data.
 * @param bool  $update              Whether this is an update of an existing row.
 * @return array Post data, with post_author changed when the setting applies.
 */
function mswpa_apply_default_author( $data, $postarr = array(), $unsanitized_postarr = array(), $update = false ) {
	unset( $postarr, $unsanitized_postarr );

	if ( ! is_array( $data ) ) {
		return $data;
	}

	$author = mswpa_default_author_for(
		$data,
		(bool) $update,
		get_current_user_id(),
		get_option( MSWPA_DEFAULT_AUTHOR_OPTION, array() ),
		'mswpa_user_can_author'
	);

	if ( null !== $author ) {
		$data['post_author'] = $author;
	}

	return $data;
}

/**
 * Whether a user may be the author of a row of the given post type.
 *
 * @param int    $user_id   User to check.
 * @param string $post_type Post type of the row.
 * @return bool
 */
function mswpa_user_can_author( int $user_id, string $post_type ): bool {
	if ( 'attachment' === $post_type ) {
		return user_can( $user_id, 'upload_files' );
	}

	$type = get_post_type_object( $post_type );

	return $type instanceof WP_Post_Type && user_can( $user_id, $type->cap->edit_posts );
}

add_action( 'admin_init', 'mswpa_register_settings' );
/**
 * Register the plugin's settings.
 *
 * @return void
 */
function mswpa_register_settings() {
	register_setting(
		'mswpa_settings',
		MSWPA_DEFAULT_AUTHOR_OPTION,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'mswpa_sanitize_default_author_setting',
			'default'           => array(
				'from' => 0,
				'to'   => 0,
			),
			'show_in_rest'      => false,
		)
	);
}

/**
 * Sanitize the default-author setting on save.
 *
 * Both users must exist and be different, or the setting is stored as off.
 *
 * @param mixed $value Submitted value.
 * @return array{from: int, to: int} Value to store.
 */
function mswpa_sanitize_default_author_setting( $value ): array {
	$setting = mswpa_normalize_default_author_setting( $value );

	if ( 0 !== $setting['from'] && ( ! get_userdata( $setting['from'] ) || ! get_userdata( $setting['to'] ) ) ) {
		$setting = mswpa_normalize_default_author_setting( null );
	}

	$submitted_on = is_array( $value ) && ! empty( $value['from'] ) && ! empty( $value['to'] );
	if ( $submitted_on && 0 === $setting['from'] ) {
		$codes = wp_list_pluck( get_settings_errors( MSWPA_DEFAULT_AUTHOR_OPTION ), 'code' );
		if ( ! in_array( 'mswpa_default_author_invalid', $codes, true ) ) {
			add_settings_error(
				MSWPA_DEFAULT_AUTHOR_OPTION,
				'mswpa_default_author_invalid',
				__( 'Choose two different users for the default author. The setting is off.', 'ms-wp-abilities' )
			);
		}
	}

	return $setting;
}

/**
 * Render the default-author settings form on the WP Abilities page.
 *
 * @return void
 */
function mswpa_render_default_author_settings() {
	$setting = mswpa_normalize_default_author_setting( get_option( MSWPA_DEFAULT_AUTHOR_OPTION, array() ) );
	?>
	<h2><?php esc_html_e( 'Default author', 'ms-wp-abilities' ); ?></h2>
	<p>
		<?php esc_html_e( 'Content is credited to whichever account creates it. If an AI agent connects with its own account, everything it drafts or uploads is credited to that account. Choose the agent account and the person to credit instead. This applies to new posts, pages and media the agent account creates, through any tool. Existing content and revisions are not changed.', 'ms-wp-abilities' ); ?>
	</p>
	<?php settings_errors( MSWPA_DEFAULT_AUTHOR_OPTION ); ?>
	<form method="post" action="options.php">
		<?php settings_fields( 'mswpa_settings' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="mswpa-default-author-from"><?php esc_html_e( 'Agent account', 'ms-wp-abilities' ); ?></label></th>
				<td>
					<?php
					wp_dropdown_users(
						array(
							'name'              => MSWPA_DEFAULT_AUTHOR_OPTION . '[from]',
							'id'                => 'mswpa-default-author-from',
							'selected'          => $setting['from'],
							'show_option_none'  => __( '— Off —', 'ms-wp-abilities' ),
							'option_none_value' => 0,
							'capability'        => array( 'edit_posts' ),
						)
					);
					?>
					<p class="description" id="mswpa-default-author-from-description"><?php esc_html_e( 'The account your AI tools connect as.', 'ms-wp-abilities' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="mswpa-default-author-to"><?php esc_html_e( 'Credit its content to', 'ms-wp-abilities' ); ?></label></th>
				<td>
					<?php
					wp_dropdown_users(
						array(
							'name'              => MSWPA_DEFAULT_AUTHOR_OPTION . '[to]',
							'id'                => 'mswpa-default-author-to',
							'selected'          => $setting['to'],
							'show_option_none'  => __( '— Off —', 'ms-wp-abilities' ),
							'option_none_value' => 0,
							'capability'        => array( 'edit_posts' ),
						)
					);
					?>
					<p class="description" id="mswpa-default-author-to-description"><?php esc_html_e( 'Shown as the author of anything the agent account creates.', 'ms-wp-abilities' ); ?></p>
				</td>
			</tr>
		</table>
		<?php submit_button( __( 'Save default author', 'ms-wp-abilities' ) ); ?>
	</form>
	<hr>
	<?php
}

// -------------------------------------------------------------------------
// Upload route for request-media-upload. See includes/media-upload.php.
// -------------------------------------------------------------------------
add_action( 'rest_api_init', 'mswpa_register_upload_route' );
/**
 * Register the route files are sent to with a one-time token.
 *
 * @return void
 */
function mswpa_register_upload_route() {
	register_rest_route(
		MSWPA_UPLOAD_REST_NAMESPACE,
		MSWPA_UPLOAD_REST_ROUTE,
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'mswpa_handle_media_upload',
			'permission_callback' => 'mswpa_media_upload_permission',
		)
	);
}

/**
 * Let a request through only with a live, well-formed upload token.
 *
 * The token stands in for a login: it was issued to a user with upload_files,
 * is bound to that user, works once and expires after ten minutes. It is only
 * checked here; the callback consumes it.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function mswpa_media_upload_permission( $request ) {
	$token = (string) $request->get_header( MSWPA_UPLOAD_TOKEN_HEADER );
	if ( ! mswpa_upload_token_is_wellformed( $token ) ) {
		return new WP_Error( 'mswpa_upload_invalid_token', __( 'Missing or malformed upload token.', 'ms-wp-abilities' ), array( 'status' => 401 ) );
	}

	$checked = mswpa_upload_check_record( get_transient( mswpa_upload_token_key( $token ) ), time() );
	if ( is_string( $checked ) ) {
		return new WP_Error(
			'mswpa_upload_' . $checked,
			'expired_token' === $checked
				? __( 'This upload link has expired. Request a new one.', 'ms-wp-abilities' )
				: __( 'This upload link is not valid, or has already been used. Request a new one.', 'ms-wp-abilities' ),
			array( 'status' => 401 )
		);
	}

	return true;
}

/**
 * Store an uploaded file in the media library.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function mswpa_handle_media_upload( $request ) {
	$token   = (string) $request->get_header( MSWPA_UPLOAD_TOKEN_HEADER );
	$key     = mswpa_upload_token_key( $token );
	$user_id = mswpa_upload_check_record( get_transient( $key ), time() );

	// Consume before doing anything else. If two requests race with one token,
	// only the one whose delete removed the row gets through.
	if ( ! is_int( $user_id ) || ! delete_transient( $key ) ) {
		return new WP_Error( 'mswpa_upload_invalid_token', __( 'This upload link is not valid, or has already been used. Request a new one.', 'ms-wp-abilities' ), array( 'status' => 401 ) );
	}

	if ( ! user_can( $user_id, 'upload_files' ) ) {
		return new WP_Error( 'mswpa_upload_forbidden', __( 'The user this link was issued to can no longer upload files.', 'ms-wp-abilities' ), array( 'status' => 403 ) );
	}

	$previous_user = get_current_user_id();
	wp_set_current_user( $user_id );

	try {
		$result = mswpa_store_uploaded_file( $request );
	} finally {
		wp_set_current_user( $previous_user );
	}

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$response = new WP_REST_Response( $result, 201 );
	// Keep the edge from caching a per-request answer (Elementor Hosting rewrites Cache-Control).
	$response->header( 'Cache-Control', 'no-store' );
	$response->header( 'CDN-Cache-Control', 'no-store' );
	$response->header( 'Cloudflare-CDN-Cache-Control', 'no-store' );

	return $response;
}

/**
 * Validate the request body as an image and add it to the media library.
 *
 * Runs as the user the token was issued to, so the attachment's author and the
 * upload capability checks are theirs (and the default-author setting applies).
 *
 * @param WP_REST_Request $request Request.
 * @return array|WP_Error Attachment details.
 */
function mswpa_store_uploaded_file( $request ) {
	$body  = (string) $request->get_body();
	$bytes = strlen( $body );
	$limit = mswpa_upload_size_limit( (int) wp_max_upload_size() );

	if ( 0 === $bytes ) {
		return new WP_Error( 'mswpa_upload_empty', __( 'The request body is empty. Send the file itself as the body.', 'ms-wp-abilities' ), array( 'status' => 400 ) );
	}
	if ( $bytes > $limit ) {
		return new WP_Error(
			'mswpa_upload_too_large',
			/* translators: %s: maximum file size, e.g. "10 MB". */
			sprintf( __( 'The file is larger than this site accepts (%s).', 'ms-wp-abilities' ), size_format( $limit ) ),
			array( 'status' => 413 )
		);
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$filename = sanitize_file_name( mswpa_upload_header_text( $request->get_header( MSWPA_UPLOAD_FILENAME_HEADER ) ) );
	$title    = sanitize_text_field( mswpa_upload_header_text( $request->get_header( MSWPA_UPLOAD_TITLE_HEADER ) ) );
	$alt      = sanitize_text_field( mswpa_upload_header_text( $request->get_header( MSWPA_UPLOAD_ALT_HEADER ) ) );

	$tmp = wp_tempnam( '' !== $filename ? $filename : 'upload' );
	if ( ! $tmp || false === file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing a temp file from wp_tempnam() for media_handle_sideload(); WP_Filesystem may need FTP credentials here.
		return new WP_Error( 'mswpa_upload_tmp_failed', __( 'Could not write the upload to a temporary file.', 'ms-wp-abilities' ), array( 'status' => 500 ) );
	}

	// Decide the type from the file's own bytes, never from the name or headers.
	$allowed = mswpa_upload_allowed_mimes();
	$mime    = wp_get_image_mime( $tmp );
	$ext_for = array_flip( $allowed );
	if ( ! $mime || ! isset( $ext_for[ $mime ] ) ) {
		wp_delete_file( $tmp );
		return new WP_Error(
			'mswpa_upload_type',
			/* translators: %s: list of accepted image types. */
			sprintf( __( 'The file is not an accepted image type (%s).', 'ms-wp-abilities' ), implode( ', ', array_values( $allowed ) ) ),
			array( 'status' => 415 )
		);
	}

	// Give the file a name with an extension that matches what it really is.
	$extensions = explode( '|', $ext_for[ $mime ] );
	$current    = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );
	if ( '' === $filename ) {
		$filename = 'upload.' . $extensions[0];
	} elseif ( ! in_array( $current, $extensions, true ) ) {
		$filename = ( '' !== $current ? (string) pathinfo( $filename, PATHINFO_FILENAME ) : $filename ) . '.' . $extensions[0];
	}

	$post_data = array();
	if ( '' !== $title ) {
		$post_data['post_title'] = $title;
	}

	$attachment_id = media_handle_sideload(
		array(
			'name'     => $filename,
			'tmp_name' => $tmp,
		),
		0,
		null,
		$post_data
	);

	if ( $attachment_id instanceof WP_Error ) {
		wp_delete_file( $tmp );
		return new WP_Error( $attachment_id->get_error_code(), $attachment_id->get_error_message(), array( 'status' => 400 ) );
	}

	if ( '' !== $alt ) {
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
	}

	$log = get_option( MSWPA_AUDIT_LOG_OPTION, array() );
	$log = is_array( $log ) ? $log : array();
	update_option(
		MSWPA_AUDIT_LOG_OPTION,
		mswpa_audit_append( $log, mswpa_audit_entry( 'rest:' . MSWPA_UPLOAD_REST_NAMESPACE . MSWPA_UPLOAD_REST_ROUTE, array( 'ID' => $attachment_id ), get_current_user_id(), time() ) ),
		false
	);

	$meta = wp_get_attachment_metadata( $attachment_id );

	return array(
		'attachment_id' => (int) $attachment_id,
		'url'           => (string) wp_get_attachment_url( $attachment_id ),
		'mime'          => (string) get_post_mime_type( $attachment_id ),
		'width'         => isset( $meta['width'] ) ? (int) $meta['width'] : null,
		'height'        => isset( $meta['height'] ) ? (int) $meta['height'] : null,
		'title'         => get_the_title( $attachment_id ),
		'alt'           => $alt,
		'author'        => (int) get_post_field( 'post_author', $attachment_id ),
	);
}

add_action( 'admin_menu', 'mswpa_add_admin_menu' );
/**
 * Register the "WP Abilities" admin page under Tools.
 *
 * @return void
 */
function mswpa_add_admin_menu() {
	add_management_page(
		__( 'WP Abilities', 'ms-wp-abilities' ),
		__( 'WP Abilities', 'ms-wp-abilities' ),
		'manage_options',
		'ms-wp-abilities',
		'mswpa_render_admin_page'
	);
}

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'mswpa_plugin_action_links' );
/**
 * Add a "View Abilities" link to the plugin's row on the Plugins list page.
 *
 * @param array $links Existing action links.
 * @return array Filtered action links.
 */
function mswpa_plugin_action_links( $links ) {
	$view_link = '<a href="' . esc_url( admin_url( 'tools.php?page=ms-wp-abilities' ) ) . '">' . esc_html__( 'View Abilities', 'ms-wp-abilities' ) . '</a>';
	array_unshift( $links, $view_link );
	return $links;
}

/**
 * Get the namespace portion of an ability name (the part before the slash).
 *
 * @param string $name Full ability name, e.g. "ms-wp-abilities/get-posts".
 * @return string Namespace, e.g. "miriamschwab".
 */
function mswpa_ability_namespace( string $name ): string {
	$slash = strpos( $name, '/' );
	return false !== $slash ? substr( $name, 0, $slash ) : $name;
}

/**
 * Query registered abilities, optionally filtered by category, namespace, and search term.
 *
 * Uses the wp_get_abilities() $args filtering added in WordPress 7.1 when the site is
 * running 7.1+; falls back to manual array_filter() on older versions (this plugin's
 * floor is 6.9). The bundled PHPStan WordPress stubs still describe the pre-7.1
 * zero-argument signature, hence the ignore below.
 *
 * @param string $category         Category slug to filter by, or '' for all.
 * @param string $namespace_filter Ability namespace to filter by, or '' for all.
 * @param string $search           Free-text search across name, label, and description, or '' for none.
 * @return WP_Ability[] Matching abilities, keyed by name.
 */
function mswpa_query_abilities( string $category, string $namespace_filter, string $search ): array {
	if ( version_compare( get_bloginfo( 'version' ), '7.1', '>=' ) ) {
		$args = array();
		if ( $category ) {
			$args['category'] = $category;
		}
		if ( $namespace_filter ) {
			$args['namespace'] = $namespace_filter;
		}
		$abilities = wp_get_abilities( $args ); // @phpstan-ignore-line -- WP 7.1 args, stubs predate it.
	} else {
		$abilities = wp_get_abilities();
		if ( $category ) {
			$abilities = array_filter( $abilities, static fn( $ability ) => $ability->get_category() === $category );
		}
		if ( $namespace_filter ) {
			$abilities = array_filter( $abilities, static fn( $ability ) => mswpa_ability_namespace( $ability->get_name() ) === $namespace_filter );
		}
	}

	if ( $search ) {
		$abilities = array_filter(
			$abilities,
			static function ( $ability ) use ( $search ) {
				$haystack = $ability->get_name() . ' ' . $ability->get_label() . ' ' . $ability->get_description();
				return false !== stripos( $haystack, $search );
			}
		);
	}

	ksort( $abilities );

	return $abilities;
}

/**
 * Compare the current ability set against the snapshot saved on the last page view,
 * report what's new/removed since then, and save the current set as the new snapshot.
 *
 * First-ever visit (no stored snapshot) reports no diff — it just establishes the
 * baseline, so a fresh install doesn't report every existing ability as "new."
 *
 * @param WP_Ability[] $all_abilities Every currently registered ability, keyed by name.
 * @return array{is_first_visit: bool, new: array<string, string>, removed: array<string, string>}
 *     `new`/`removed` are ability name => label, keyed by name.
 */
function mswpa_diff_abilities_snapshot( array $all_abilities ): array {
	$current = array();
	foreach ( $all_abilities as $ability ) {
		$current[ $ability->get_name() ] = $ability->get_label();
	}

	$stored         = get_option( MSWPA_ABILITIES_SNAPSHOT_OPTION, false );
	$is_first_visit = ( false === $stored );

	$new     = array();
	$removed = array();
	if ( ! $is_first_visit ) {
		foreach ( array_diff_key( $current, $stored ) as $name => $label ) {
			$new[ $name ] = $label;
		}
		foreach ( array_diff_key( $stored, $current ) as $name => $label ) {
			$removed[ $name ] = $label;
		}
		ksort( $new );
		ksort( $removed );
	}

	update_option( MSWPA_ABILITIES_SNAPSHOT_OPTION, $current, false );

	return array(
		'is_first_visit' => $is_first_visit,
		'new'            => $new,
		'removed'        => $removed,
	);
}

/**
 * Render the "WP Abilities" admin page.
 *
 * @return void
 */
function mswpa_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'ms-wp-abilities' ) );
	}

	// Read-only filter form (GET, no state change) — no nonce required.
	$category  = isset( $_GET['mswpa_category'] ) ? sanitize_key( wp_unslash( $_GET['mswpa_category'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter form, no state change.
	$namespace = isset( $_GET['mswpa_namespace'] ) ? sanitize_key( wp_unslash( $_GET['mswpa_namespace'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter form, no state change.
	$search    = isset( $_GET['mswpa_search'] ) ? sanitize_text_field( wp_unslash( $_GET['mswpa_search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter form, no state change.

	$all_abilities = mswpa_query_abilities( '', '', '' );
	$snapshot_diff = mswpa_diff_abilities_snapshot( $all_abilities );

	$categories = array();
	$namespaces = array();
	foreach ( $all_abilities as $ability ) {
		$categories[ $ability->get_category() ]                        = true;
		$namespaces[ mswpa_ability_namespace( $ability->get_name() ) ] = true;
	}
	ksort( $categories );
	ksort( $namespaces );

	$registered_categories = function_exists( 'wp_get_ability_categories' ) ? wp_get_ability_categories() : array();
	$filtered              = mswpa_query_abilities( $category, $namespace, $search );
	$reset_url             = admin_url( 'tools.php?page=ms-wp-abilities' );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'WP Abilities', 'ms-wp-abilities' ); ?></h1>

		<?php mswpa_render_default_author_settings(); ?>

		<?php if ( $snapshot_diff['is_first_visit'] ) : ?>
			<div class="notice notice-info">
				<p>
					<?php
					printf(
						/* translators: %d: number of abilities recorded as the baseline. */
						esc_html__( 'Baseline recorded: %d abilities. New or removed abilities will be flagged here on your next visit.', 'ms-wp-abilities' ),
						count( $all_abilities )
					);
					?>
				</p>
			</div>
		<?php elseif ( $snapshot_diff['new'] || $snapshot_diff['removed'] ) : ?>
			<div class="notice notice-info">
				<?php if ( $snapshot_diff['new'] ) : ?>
					<p>
						<strong>
							<?php
							printf(
								/* translators: %d: number of new abilities. */
								esc_html( _n( 'New since your last visit (%d):', 'New since your last visit (%d):', count( $snapshot_diff['new'] ), 'ms-wp-abilities' ) ),
								count( $snapshot_diff['new'] )
							);
							?>
						</strong>
					</p>
					<ul class="mswpa-diff-list">
						<?php foreach ( $snapshot_diff['new'] as $name => $label ) : ?>
							<li><code><?php echo esc_html( $name ); ?></code> — <?php echo esc_html( $label ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( $snapshot_diff['removed'] ) : ?>
					<p>
						<strong>
							<?php
							printf(
								/* translators: %d: number of removed abilities. */
								esc_html( _n( 'No longer registered since your last visit (%d):', 'No longer registered since your last visit (%d):', count( $snapshot_diff['removed'] ), 'ms-wp-abilities' ) ),
								count( $snapshot_diff['removed'] )
							);
							?>
						</strong>
					</p>
					<ul class="mswpa-diff-list">
						<?php foreach ( $snapshot_diff['removed'] as $name => $label ) : ?>
							<li><code><?php echo esc_html( $name ); ?></code> — <?php echo esc_html( $label ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<p>
			<?php
			printf(
				/* translators: %d: number of registered abilities. */
				esc_html( _n( '%d ability currently registered on this site.', '%d abilities currently registered on this site.', count( $all_abilities ), 'ms-wp-abilities' ) ),
				count( $all_abilities )
			);
			?>
		</p>

		<form method="get">
			<input type="hidden" name="page" value="ms-wp-abilities">
			<p class="mswpa-filters">
				<label for="mswpa-category-filter"><?php esc_html_e( 'Category', 'ms-wp-abilities' ); ?></label>
				<select name="mswpa_category" id="mswpa-category-filter">
					<option value=""><?php esc_html_e( 'All categories', 'ms-wp-abilities' ); ?></option>
					<?php foreach ( array_keys( $categories ) as $cat_slug ) : ?>
						<?php $cat_label = isset( $registered_categories[ $cat_slug ] ) ? $registered_categories[ $cat_slug ]->get_label() : $cat_slug; ?>
						<option value="<?php echo esc_attr( $cat_slug ); ?>" <?php selected( $category, $cat_slug ); ?>>
							<?php echo esc_html( $cat_label ); ?>
						</option>
					<?php endforeach; ?>
				</select>

				<label for="mswpa-namespace-filter"><?php esc_html_e( 'Namespace', 'ms-wp-abilities' ); ?></label>
				<select name="mswpa_namespace" id="mswpa-namespace-filter">
					<option value=""><?php esc_html_e( 'All namespaces', 'ms-wp-abilities' ); ?></option>
					<?php foreach ( array_keys( $namespaces ) as $ns ) : ?>
						<option value="<?php echo esc_attr( $ns ); ?>" <?php selected( $namespace, $ns ); ?>>
							<?php echo esc_html( $ns ); ?>
						</option>
					<?php endforeach; ?>
				</select>

				<label for="mswpa-search-filter"><?php esc_html_e( 'Search', 'ms-wp-abilities' ); ?></label>
				<input type="search" name="mswpa_search" id="mswpa-search-filter" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php echo esc_attr__( 'Name, label, or description', 'ms-wp-abilities' ); ?>">

				<?php submit_button( __( 'Filter', 'ms-wp-abilities' ), 'secondary', '', false ); ?>
				<?php if ( $category || $namespace || $search ) : ?>
					<a class="button" href="<?php echo esc_url( $reset_url ); ?>"><?php esc_html_e( 'Reset', 'ms-wp-abilities' ); ?></a>
				<?php endif; ?>
			</p>
		</form>

		<p>
			<?php
			printf(
				/* translators: 1: number of abilities shown after filtering, 2: total number of registered abilities. */
				esc_html__( 'Showing %1$d of %2$d abilities.', 'ms-wp-abilities' ),
				count( $filtered ),
				count( $all_abilities )
			);
			?>
		</p>

		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'ms-wp-abilities' ); ?></th>
					<th><?php esc_html_e( 'Label', 'ms-wp-abilities' ); ?></th>
					<th><?php esc_html_e( 'Category', 'ms-wp-abilities' ); ?></th>
					<th style="white-space: nowrap;"><?php esc_html_e( 'MCP Public', 'ms-wp-abilities' ); ?></th>
					<th><?php esc_html_e( 'Description', 'ms-wp-abilities' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $filtered ) ) : ?>
					<tr>
						<td colspan="5"><?php esc_html_e( 'No abilities match the current filters.', 'ms-wp-abilities' ); ?></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $filtered as $ability ) : ?>
						<?php
						$meta      = $ability->get_meta();
						$is_public = ! empty( $meta['mcp']['public'] );
						$schema    = $ability->get_input_schema();
						$cat_slug  = $ability->get_category();
						$cat_label = isset( $registered_categories[ $cat_slug ] ) ? $registered_categories[ $cat_slug ]->get_label() : $cat_slug;
						?>
						<tr>
							<td><code><?php echo esc_html( $ability->get_name() ); ?></code></td>
							<td><?php echo esc_html( $ability->get_label() ); ?></td>
							<td><?php echo esc_html( $cat_label ); ?></td>
							<td><?php echo $is_public ? esc_html__( 'Yes', 'ms-wp-abilities' ) : esc_html__( 'No', 'ms-wp-abilities' ); ?></td>
							<td>
								<?php echo esc_html( $ability->get_description() ); ?>
								<?php if ( ! empty( $schema ) ) : ?>
									<details>
										<summary><?php esc_html_e( 'Input schema', 'ms-wp-abilities' ); ?></summary>
										<pre class="mswpa-schema"><?php echo esc_html( (string) wp_json_encode( $schema, JSON_PRETTY_PRINT ) ); ?></pre>
									</details>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Recent write activity', 'ms-wp-abilities' ); ?></h2>
		<?php
		$audit_log   = get_option( MSWPA_AUDIT_LOG_OPTION, array() );
		$audit_log   = is_array( $audit_log ) ? $audit_log : array();
		$time_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<p class="description">
			<?php
			printf(
				/* translators: %d: maximum number of log entries retained. */
				esc_html__( 'The last %d invocations of an ability that changes content or configuration, newest first. Recorded before the permission check, so calls that were blocked or refused appear here too. Input values are recorded only for identifying fields — post content, REST bodies and meta values are never stored. For abilities that need confirmation, the last column says how the call was confirmed: confirmed (the user said yes in a form), declined, unconfirmed (the client could not show a form, so it ran without one), redirected (it was called through execute-ability and turned away) or refused (an expired, reused or mismatched confirmation, or another check failed; nothing ran).', 'ms-wp-abilities' ),
				(int) MSWPA_AUDIT_LOG_MAX
			);
			?>
		</p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'When', 'ms-wp-abilities' ); ?></th>
					<th><?php esc_html_e( 'User', 'ms-wp-abilities' ); ?></th>
					<th><?php esc_html_e( 'Ability', 'ms-wp-abilities' ); ?></th>
					<th><?php esc_html_e( 'Input', 'ms-wp-abilities' ); ?></th>
					<th><?php esc_html_e( 'Confirmation', 'ms-wp-abilities' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $audit_log ) ) : ?>
					<tr>
						<td colspan="5"><?php esc_html_e( 'No write abilities have been invoked yet.', 'ms-wp-abilities' ); ?></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $audit_log as $entry ) : ?>
						<?php
						$entry_user = isset( $entry['user'] ) ? (int) $entry['user'] : 0;
						$user_data  = $entry_user ? get_userdata( $entry_user ) : false;
						$user_label = $user_data ? $user_data->user_login : __( 'none', 'ms-wp-abilities' );
						$entry_keys = isset( $entry['keys'] ) && is_array( $entry['keys'] ) ? $entry['keys'] : array();
						$entry_vals = isset( $entry['values'] ) && is_array( $entry['values'] ) ? $entry['values'] : array();
						$pairs      = array();
						foreach ( $entry_vals as $vk => $vv ) {
							$pairs[] = $vk . '=' . $vv;
						}
						$other_keys = array_diff( $entry_keys, array_keys( $entry_vals ) );
						?>
						<tr>
							<td style="white-space: nowrap;"><?php echo esc_html( wp_date( $time_format, isset( $entry['time'] ) ? (int) $entry['time'] : 0 ) ); ?></td>
							<td><?php echo esc_html( $user_label ); ?></td>
							<td><code><?php echo esc_html( isset( $entry['ability'] ) ? (string) $entry['ability'] : '' ); ?></code></td>
							<td>
								<?php if ( $pairs ) : ?>
									<code><?php echo esc_html( implode( ', ', $pairs ) ); ?></code>
								<?php endif; ?>
								<?php if ( $other_keys ) : ?>
									<span class="description">
										<?php
										printf(
											/* translators: %s: comma-separated list of input field names. */
											esc_html__( 'also sent: %s', 'ms-wp-abilities' ),
											esc_html( implode( ', ', $other_keys ) )
										);
										?>
									</span>
								<?php endif; ?>
								<?php if ( ! $pairs && ! $other_keys ) : ?>
									<span class="description"><?php esc_html_e( 'no input', 'ms-wp-abilities' ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( isset( $entry['confirmation'] ) ? (string) $entry['confirmation'] : '' ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
	</div>
	<style>
		.mswpa-filters label { margin-left: 12px; font-weight: 600; }
		.mswpa-filters label:first-child { margin-left: 0; }
		.mswpa-schema { max-width: 480px; max-height: 200px; overflow: auto; background: #f6f7f7; padding: 8px; font-size: 11px; }
		.mswpa-diff-list { margin: 0 0 1em 1.5em; list-style: disc; }
	</style>
	<?php
}
