<?php
/**
 * Uninstall routine for MS WordPress Abilities.
 *
 * Removes all plugin data from the database when the plugin is deleted
 * via Plugins > Delete in wp-admin. Does NOT run on deactivation.
 *
 * Data removed:
 *   _mswpa_pending_update_{post_id} — staged post update stored in user meta
 *                                     (key suffix is a post ID; LIKE query removes all)
 *   mswpa_abilities_snapshot        — last-seen ability list, for the "what's new since
 *                                     your last visit" notice on the WP Abilities page
 *   mswpa_write_log                 — audit trail of write-ability invocations
 *   mswpa_default_author            — the default-author setting
 *   _transient(_timeout)_mswpa_upload_* — unused one-time upload tokens
 *   mswpa_confirm_*                 — pending confirmation approvals (1.17.0+)
 *   mswpa_confirmation_cleanup      — the daily cron event that sweeps expired approvals
 *
 * @package MS_WP_Abilities
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Delete all staged pending-update user meta entries (key suffix varies by post ID).
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall context, no alternative.
	$wpdb->prepare(
		"DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
		$wpdb->esc_like( '_mswpa_pending_update_' ) . '%'
	)
);

delete_option( 'mswpa_abilities_snapshot' );
delete_option( 'mswpa_write_log' );
delete_option( 'mswpa_default_author' );

// Unused one-time upload tokens (transient names end in a token hash).
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall context, no alternative.
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_mswpa_upload_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_mswpa_upload_' ) . '%'
	)
);

// Pending confirmation approvals (option names end in a random ID), and their cleanup event.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall context, no alternative.
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( 'mswpa_confirm_' ) . '%'
	)
);
wp_clear_scheduled_hook( 'mswpa_confirmation_cleanup' );
