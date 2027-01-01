<?php
/**
 * Remove Connector settings, grants and workflow records while preserving native plugin data.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/used-css.php';
$revoked = \ChurchWebsiteConnector\UsedCss\revoke_grants();
if ( is_wp_error( $revoked ) ) {
	wp_die( esc_html( $revoked->get_error_message() ), '', array( 'response' => 500 ) );
}
foreach ( array( 'church_website_connector_settings', 'church_connector_search_checkpoint', 'church_connector_used_css_log', 'church_connector_used_css_lock', 'church_connector_used_css_last_clear', 'church_connector_optimised_files_last_clear' ) as $option ) {
	delete_option( $option );
}

delete_option( 'church_connector_privacy' );
delete_option( 'cwc_privacy_generation' );

// Discover names from storage, then let WordPress delete each option and invalidate its caches.
global $wpdb;
if ( is_object( $wpdb ) && is_callable( array( $wpdb, 'get_col' ) ) ) {
	$connector_prefixes = array(
		'cwc_expiry_review_',
		'cwc_privacy_draft_',
		'cwc_privacy_work_',
		'cwc_privacy_scan_',
		'cwc_hook_backup_',
		'church_connector_rest_preview_',
		'church_connector_rest_lock_',
		'church_connector_card_difference_',
		'church_connector_redirect_preview_',
		'church_connector_integration_preview_',
		'church_connector_integration_lock_',
		'church_connector_yoast_',
	);
	foreach ( array( 'release', 'defaults_result', 'settings_result', 'update_notice', 'welcome' ) as $suffix ) {
		$connector_prefixes[] = '_transient_church_connector_' . $suffix . '_';
		$connector_prefixes[] = '_transient_timeout_church_connector_' . $suffix . '_';
	}
	$patterns          = array_map( static fn( string $prefix ): string => $wpdb->esc_like( $prefix ) . '%', $connector_prefixes );
	$connector_records = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE " . implode( ' OR ', array_fill( 0, count( $patterns ), 'option_name LIKE %s' ) ),
			$patterns
		)
	);
	if ( $wpdb->last_error ) {
		wp_die( esc_html__( 'WordPress could not check the remaining Connector records. Retry removal after checking the database.', 'church-website-connector' ), '', array( 'response' => 500 ) );
	}
	foreach ( $connector_records as $name ) {
		// A database collation may also match an unrelated, differently cased prefix.
		if ( array_any( $connector_prefixes, static fn( string $prefix ): bool => str_starts_with( $name, $prefix ) ) ) {
			delete_option( $name );
		}
	}
}
delete_option( 'cwc_expiry_history' );
delete_metadata( 'post', 0, '_cwc_listing_transcript', '', true );
delete_metadata( 'post', 0, '_cwc_post_expiry', '', true );
delete_option( 'church_connector_revision_run' );
delete_option( 'church_connector_rest_audit' );
delete_option( 'church_connector_pm_state' );
delete_option( 'church_connector_pm_audit' );
delete_option( 'church_connector_footer_recovery' );
delete_option( 'church_connector_notice_reference' );
if ( function_exists( 'wp_unschedule_hook' ) ) {
	wp_unschedule_hook( 'church_connector_expire_rest_preview' );
	wp_unschedule_hook( 'church_connector_revision_cleanup' );
	wp_unschedule_hook( 'church_connector_expire_post' );
}

foreach ( array( 'church_connector_redirect_lock', 'church_connector_redirect_audit' ) as $option ) {
	delete_option( $option );
}
if ( function_exists( 'wp_unschedule_hook' ) ) {
	wp_unschedule_hook( 'church_connector_expire_redirect_preview' );
}

delete_option( 'church_connector_integration_audit' );
if ( function_exists( 'wp_unschedule_hook' ) ) {
	wp_unschedule_hook( 'church_connector_expire_integration_preview' );
}

foreach ( array( 'church_connector_adapter_setup', 'church_connector_adapter_setup_lock' ) as $option ) {
	delete_option( $option );
}

foreach ( array( 'church_connector_update_status', 'church_connector_auto_default_connector', 'church_connector_auto_default_adapter' ) as $option ) {
	delete_option( $option );
}

foreach ( array( 'church_connector_generatepress_pair', 'church_connector_generatepress_setup', 'church_connector_generatepress_lock', 'church_connector_auto_default_generatepress' ) as $option ) {
	delete_option( $option );
}
if ( function_exists( 'wp_unschedule_hook' ) ) {
	wp_unschedule_hook( 'church_connector_expire_generatepress_pair' );
}

// Remove only this connector's per-account warning preference.
delete_metadata( 'user', 0, 'church_connector_dismissed_rocket_notice', '', true );

// Keep Yoast's native drafts and remove only the Connector's link and timers.
delete_metadata( 'post', 0, '_cwc_yoast_working_original', '', true );
if ( function_exists( 'wp_unschedule_hook' ) ) {
	foreach ( array( 'church_connector_yoast_republish', 'church_connector_expire_yoast_review', 'church_connector_expire_yoast_copy' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
}
