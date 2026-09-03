<?php
/**
 * LocalForm Uninstall
 *
 * Removes all plugin data when the plugin is uninstalled, unless the site has
 * opted out via Settings -> Data -> "Keep my data when the plugin is deleted".
 *
 * @package LocalForm
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Cron events are not user data, so they go regardless of the retention choice:
// leaving them scheduled would keep firing hooks that no longer have a handler.
foreach ( [ 'localform_cleanup_webhook_logs', 'localform_cleanup_email_logs', 'localform_cleanup_submissions', 'localform_deliver_webhook', 'flowform_cleanup_webhook_logs', 'flowform_cleanup_submissions', 'flowform_deliver_webhook' ] as $localform_hook ) {
	wp_unschedule_hook( $localform_hook );
}

// Capabilities are not user data either: a role left carrying
// `localform_manage_forms` after the plugin is gone is a permission nothing
// answers for, and a role editor would show it forever.
foreach ( wp_roles()->get_names() as $localform_role_slug => $localform_role_name ) {
	$localform_role = get_role( $localform_role_slug );
	if ( ! $localform_role ) {
		continue;
	}

	foreach ( [ 'localform_manage_forms', 'localform_view_responses' ] as $localform_cap ) {
		if ( $localform_role->has_cap( $localform_cap ) ) {
			$localform_role->remove_cap( $localform_cap );
		}
	}
}

/*
 * "Keep my data when the plugin is deleted" (Settings -> Data -> Plugin Removal).
 * When enabled, everything below is skipped so a reinstall picks the site back up
 * where it left off. The settings row itself is preserved too, so the choice
 * survives the reinstall.
 */
$localform_settings = get_option( 'localform_settings' );

if ( ! is_array( $localform_settings ) ) {
	$localform_settings = get_option( 'flowform_settings' );
}

if ( is_array( $localform_settings ) && ! empty( $localform_settings['keep_data_on_uninstall'] ) ) {
	return;
}

// Drop custom tables. The `flowform_*` names are from releases before the
// plugin was renamed, and may still be present if it was uninstalled before
// the rename migration had a chance to run.
$localform_tables = [
	$wpdb->prefix . 'localform_forms',
	$wpdb->prefix . 'localform_submissions',
	$wpdb->prefix . 'localform_webhook_logs',
	$wpdb->prefix . 'localform_email_logs',
	$wpdb->prefix . 'localform_spam_log',
	$wpdb->prefix . 'flowform_forms',
	$wpdb->prefix . 'flowform_submissions',
	$wpdb->prefix . 'flowform_webhook_logs',
];

foreach ( $localform_tables as $localform_table ) {
	// Table identifiers cannot be parameterized; every name here is built from
	// the site's own prefix and a hard-coded plugin suffix. Dropping the plugin's
	// own tables is the whole point of an uninstall routine.
	$wpdb->query( "DROP TABLE IF EXISTS `{$localform_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
}

// Delete options.
delete_option( 'localform_settings' );
delete_option( 'localform_db_version' );
delete_option( 'localform_schema_version' );
delete_option( 'localform_role_version' );
delete_option( 'localform_export_count' );
delete_option( 'localform_encryption_failed' );
delete_option( 'localform_encryption_rows' );
delete_option( 'flowform_settings' );
delete_option( 'flowform_db_version' );

// Remove the post meta linking generated pages to their form.
delete_post_meta_by_key( '_localform_form_id' );
delete_post_meta_by_key( '_flowform_form_id' );

// Per-user flag recording that someone dismissed the Pro notice.
delete_metadata( 'user', 0, 'localform_pro_notice_dismissed', '', true );

// Per-user flags recording that someone answered the review request.
delete_metadata( 'user', 0, 'localform_review_notice_dismissed', '', true );
delete_metadata( 'user', 0, 'localform_review_notice_snoozed_until', '', true );

// Per-user record of which responses someone has already seen, and of the last
// email failure they dismissed.
delete_metadata( 'user', 0, 'localform_responses_seen', '', true );
delete_metadata( 'user', 0, 'localform_email_failure_dismissed', '', true );

// Per-user flag recording that someone has been shown where Design moved to.
delete_metadata( 'user', 0, 'localform_design_tab_hint_dismissed', '', true );
