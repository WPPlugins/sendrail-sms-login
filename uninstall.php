<?php
/**
 * Removes everything the plugin stored when the plugin is deleted.
 *
 * @package Sendrail_Login
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'sendrail_login_api_key', 'sendrail_login_allowed_roles', 'sendrail_login_roles', 'sendrail_login_remember_days', 'sendrail_login_problem' ) as $sendrail_login_option ) {
	delete_option( $sendrail_login_option );
}

foreach ( array( 'sendrail_login_phone', 'sendrail_login_backup', 'sendrail_login_devices', 'sendrail_login_pending', 'sendrail_login_exempt', 'sendrail_login_last', 'sendrail_login_backup_lock' ) as $sendrail_login_meta ) {
	delete_metadata( 'user', 0, $sendrail_login_meta, '', true );
}

// Transients: setup counters (sendrail_login_n_all, sendrail_login_n_<user ID>) and unfinished logins
// (sendrail_login_s_<hash>). The counters can be named, so they are deleted wherever transients are kept,
// an external object cache included.
delete_transient( 'sendrail_login_n_all' );
foreach ( get_users( array( 'fields' => 'ID' ) ) as $sendrail_login_user_id ) {
	delete_transient( 'sendrail_login_n_' . $sendrail_login_user_id );
}
// Unfinished logins are named after a hash of a secret that only the browser has, so they cannot be named in
// an object cache, where they expire within 15 minutes on their own (their test code is stored encrypted).
// In the database they are found by their prefix.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup; there is no API to delete transients by prefix.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_sendrail_login_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_sendrail_login_' ) . '%'
	)
);
