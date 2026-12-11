<?php
/**
 * Default author for content an agent account creates.
 *
 * Whichever account creates a post becomes its author, so on a site where the
 * agent connects with its own login (the sensible setup, because revisions and
 * the audit log then show what the agent did) everything it drafts or uploads is
 * publicly credited to that login. create-post's `author` input fixes this only
 * when the client remembers to pass it, and does nothing for content created
 * another way: a rest-write POST, another plugin's ability, or an upload.
 *
 * This setting fixes it at the point of insertion instead. The site owner names
 * the agent account and the person to credit, and any post or attachment that
 * account creates is credited to that person, whichever route created it.
 *
 * Only new rows change. Updates keep their author, so this never rewrites the
 * author of existing content (and never stamps a modified date). Revisions keep
 * the account that made them, because that record of who changed what is the
 * point of giving the agent its own login.
 *
 * The WordPress lookups are passed in as callables so the decision has no
 * WordPress dependencies and can be unit-tested. See tests/DefaultAuthorTest.php.
 *
 * @package MS_WP_Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option holding the setting: array{from: int, to: int}. Either 0 means off.
 */
const MSWPA_DEFAULT_AUTHOR_OPTION = 'mswpa_default_author';

/**
 * Normalize a stored or submitted value of the default-author setting.
 *
 * Anything that is not a pair of distinct positive user IDs comes back as off,
 * so a half-filled form or a corrupted option can never reassign content.
 *
 * @param mixed $value Raw option value.
 * @return array{from: int, to: int} Normalized setting; both 0 when off.
 */
function mswpa_normalize_default_author_setting( $value ): array {
	$off = array(
		'from' => 0,
		'to'   => 0,
	);

	if ( ! is_array( $value ) ) {
		return $off;
	}

	$from = isset( $value['from'] ) && is_numeric( $value['from'] ) ? (int) $value['from'] : 0;
	$to   = isset( $value['to'] ) && is_numeric( $value['to'] ) ? (int) $value['to'] : 0;

	if ( $from <= 0 || $to <= 0 || $from === $to ) {
		return $off;
	}

	return array(
		'from' => $from,
		'to'   => $to,
	);
}

/**
 * Decide which author a row being inserted should get.
 *
 * @param array    $data            Post data about to be written (wp_insert_post_data or
 *                                  wp_insert_attachment_data); reads post_author and post_type.
 * @param bool     $update          Whether this is an update of an existing row.
 * @param int      $current_user_id The user making the request.
 * @param mixed    $setting         The stored setting (normalized here).
 * @param callable $can_author      Receives (int $user_id, string $post_type); returns whether
 *                                  that user may be the author of a row of that type.
 * @return int|null The author to set, or null to leave the row as it is.
 */
function mswpa_default_author_for( array $data, bool $update, int $current_user_id, $setting, callable $can_author ) {
	$setting = mswpa_normalize_default_author_setting( $setting );
	if ( 0 === $setting['from'] || $update ) {
		return null;
	}

	$post_type = isset( $data['post_type'] ) ? (string) $data['post_type'] : '';
	if ( '' === $post_type || in_array( $post_type, mswpa_default_author_skipped_types(), true ) ) {
		return null;
	}

	// Only content the agent account is creating as itself. If it named another
	// author explicitly (create-post's `author`), that choice stands.
	$author = isset( $data['post_author'] ) ? (int) $data['post_author'] : 0;
	if ( $current_user_id !== $setting['from'] || $author !== $setting['from'] ) {
		return null;
	}

	return $can_author( $setting['to'], $post_type ) ? $setting['to'] : null;
}

/**
 * Post types whose author is never changed.
 *
 * Revisions record who made a change, so they keep the agent account. The rest
 * are internal rows with no public author.
 *
 * @return string[] Post type names.
 */
function mswpa_default_author_skipped_types(): array {
	return array(
		'revision',
		'nav_menu_item',
		'customize_changeset',
		'custom_css',
		'oembed_cache',
		'user_request',
		'wp_global_styles',
		'wp_font_family',
		'wp_font_face',
	);
}
