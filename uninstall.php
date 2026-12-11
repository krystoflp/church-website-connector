<?php
declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/used-css.php';
$revoked = \ChurchWebsiteConnector\UsedCss\revoke_grants();
if ( is_wp_error( $revoked ) ) {
	wp_die( esc_html( $revoked->get_error_message() ), '', array( 'response' => 500 ) );
}
foreach ( array( 'church_website_connector_settings', 'church_connector_used_css_log', 'church_connector_used_css_lock', 'church_connector_used_css_last_clear' ) as $option ) {
	delete_option( $option );
}

global $wpdb;
if ( isset( $wpdb ) && is_callable( array( $wpdb, 'get_col' ) ) ) {
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'church_connector_rest_preview_' ) . '%', $wpdb->esc_like( 'church_connector_rest_lock_' ) . '%', $wpdb->esc_like( 'church_connector_redirect_preview_' ) . '%' ) );
	foreach ( $names as $name ) {
		delete_option( $name ); }
	$update_cache = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_church_connector_release_' ) . '%', $wpdb->esc_like( '_transient_timeout_church_connector_release_' ) . '%', $wpdb->esc_like( '_transient_church_connector_defaults_result_' ) . '%', $wpdb->esc_like( '_transient_timeout_church_connector_defaults_result_' ) . '%' ) );
	foreach ( $update_cache as $name ) {
		delete_option( $name ); }
}
delete_option( 'church_connector_rest_audit' );
delete_option( 'church_connector_notice_reference' );
if ( function_exists( 'wp_unschedule_hook' ) ) {
	wp_unschedule_hook( 'church_connector_expire_rest_preview' ); }

foreach ( array( 'church_connector_redirect_lock', 'church_connector_redirect_audit' ) as $option ) {
	delete_option( $option ); }
if ( function_exists( 'wp_unschedule_hook' ) ) {
	wp_unschedule_hook( 'church_connector_expire_redirect_preview' ); }

// Remove bounded integration previews, locks and expiry events; preserve vendor data.
if ( isset( $wpdb ) && is_callable( array( $wpdb, 'get_col' ) ) ) {
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'church_connector_integration_preview_' ) . '%', $wpdb->esc_like( 'church_connector_integration_lock_' ) . '%' ) );
	foreach ( $names as $name ) {
		delete_option( $name ); }
}
delete_option( 'church_connector_integration_audit' );
if ( function_exists( 'wp_unschedule_hook' ) ) {
	wp_unschedule_hook( 'church_connector_expire_integration_preview' ); }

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

// Uninstall removes Connector workflow records and timers. Keep Yoast's native drafts.
if ( isset( $wpdb ) && is_callable( array( $wpdb, 'get_col' ) ) ) {
	$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'church_connector_yoast_' ) . '%' ) );
	foreach ( $names as $name ) {
		delete_option( $name );
	}
}
delete_metadata( 'post', 0, '_cwc_yoast_working_original', '', true );
if ( function_exists( 'wp_unschedule_hook' ) ) {
	foreach ( array( 'church_connector_yoast_republish', 'church_connector_expire_yoast_review', 'church_connector_expire_yoast_copy' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
}
