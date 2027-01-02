<?php
/**
 * Plugin Name: ChurchWeb Connector
 * Description: Prepares GeneratePress AI and WP Rocket connections, allows the official Codex client, adds protected tools through MCP, and provides website configuration including Imagify PDF protection.
 * Version: 2.27.0
 * Requires at least: 7.2
 * Requires PHP: 8.5
 * Author: Church Website Toolkit
 * License: GPL-2.0-or-later
 * Text Domain: church-website-connector
 * Update URI: https://github.com/krystoflp/church-website-connector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector;

defined( 'ABSPATH' ) || exit;

const VERSION  = '2.27.0';
const SETTINGS = 'church_website_connector_settings';

function settings(): array {
	$value = get_option( SETTINGS, array() );
	return is_array( $value ) ? $value : array();
}

/**
 * Cross-check a configured HTTPS address or an origin-form discovery path.
 * Compare bytes first. Quote non-URI path bytes only for the RFC parser so
 * existing WordPress directory names keep their exact reviewed spelling.
 *
 * @param string      $input Original address or request path without the query.
 * @param string      $path  Path extracted by WordPress.
 * @param string|null $host  Validated site hostname, absent for request paths.
 * @return bool
 */
function site_uri_matches( string $input, string $path, ?string $host = null ): bool {
	$origin = null === $host ? '' : 'https://' . $host;
	if ( $origin . $path !== $input ) {
		return false;
	}
	$raw = preg_replace_callback( '#%(?![a-fA-F0-9]{2})|[^a-zA-Z0-9._~!$&\'()*+,;=:@%/-]+#', static fn( $bytes ) => rawurlencode( $bytes[0] ), $path );
	$uri = \Uri\Rfc3986\Uri::parse( $origin . $raw );
	return $uri && $uri->getRawHost() === $host && $uri->getRawPath() === $raw;
}

/** Accept canonical HTTPS WordPress addresses; never use HTTP_HOST or request input. */
function valid_address( string $url ): bool {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || ( $parts['scheme'] ?? '' ) !== 'https' || empty( $parts['host'] ) ) {
		return false;
	}
	if ( isset( $parts['port'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || preg_match( '/[\x00-\x20\\\\]/', $url ) ) {
		return false;
	}
	if ( ! preg_match( '/\A[a-z0-9]+(?:[.-][a-z0-9]+)*\.[a-z]{2,63}\z/', $parts['host'] ) ) {
		return false;
	}
	$path = $parts['path'] ?? '';
	if ( '' !== $path && ( '/' !== $path[0] || preg_match( '~(?:^|/)(?:\.|\.\.)(?:/|$)~', rawurldecode( $path ) ) || str_contains( rawurldecode( $path ), '\\' ) ) ) {
		return false;
	}
	return untrailingslashit( $url ) === $url && site_uri_matches( $url, $path, $parts['host'] );
}

function current_identity(): array {
	// site_url() can inherit the current request's scheme, including CLI/proxy
	// requests. Bind to configured addresses so a request cannot change identity.
	return array(
		'home'      => untrailingslashit( (string) get_option( 'home', '' ) ),
		'wordpress' => untrailingslashit( (string) get_option( 'siteurl', '' ) ),
	);
}

function valid_identity( array $identity ): bool {
	// Only reuse the syntax check for this exact pair. Never cache the site binding.
	static $valid_pair = null;
	$pair              = array( $identity['home'] ?? '', $identity['wordpress'] ?? '' );
	if ( $pair === $valid_pair ) {
		return true;
	}
	if ( ! valid_address( $pair[0] ) || ! valid_address( $pair[1] ) || wp_parse_url( $pair[0], PHP_URL_HOST ) !== wp_parse_url( $pair[1], PHP_URL_HOST ) ) {
		return false;
	}
	$valid_pair = $pair;
	return true;
}

function bound_site(): string {
	$saved = settings();
	return is_string( $saved['home'] ?? null ) ? $saved['home'] : '';
}

/** Bind to a reviewed address pair even when a migration rewrites URL strings in options. */
function identity_fingerprint( array $identity ): string {
	return hash( 'sha256', $identity['home'] . "\0" . $identity['wordpress'] );
}

function reviewed_identity( array $saved ): array {
	$encoded = $saved['reviewed_addresses'] ?? '';
	$decoded = is_string( $encoded ) ? base64_decode( $encoded, true ) : false;
	$parts   = false === $decoded ? array() : explode( "\0", $decoded );
	if ( 2 !== count( $parts ) ) {
		return array();
	}
	$identity = array(
		'home'      => $parts[0],
		'wordpress' => $parts[1],
	);
	return valid_identity( $identity ) && identity_fingerprint( $identity ) === ( $saved['binding_hash'] ?? '' ) ? $identity : array();
}

/** Legacy URL-only settings need one explicit review since their origin cannot be distinguished after migration. */
function is_bound(): bool {
	return settings_are_bound( settings() );
}

function settings_are_bound( array $saved ): bool {
	if ( is_multisite() ) {
		return false;
	}
	$identity = current_identity();
	return 1 === ( $saved['schema'] ?? null ) && true === ( $saved['enabled'] ?? false ) && empty( $saved['grant_cleanup_pending'] )
		&& valid_identity( $identity ) && settings_match( $saved, $identity ) && reviewed_identity( $saved ) === $identity;
}

function legacy_used_css(): array {
	$equivalents = array(
		'all-saints-used-css/all-saints-used-css.php',
		'church-toolkit-used-css/church-toolkit-used-css.php',
	);
	return array_values( array_intersect( $equivalents, (array) get_option( 'active_plugins', array() ) ) );
}

function feature_enabled( string $feature ): bool {
	// Retired switches may remain in saved options until the next reviewed save.
	if ( str_ends_with( $feature, '_tools' ) && ! in_array( $feature, array( 'rest_tools', 'redirection_tools', 'tsf_tools', 'snippets_tools', 'wsform_tools' ), true ) ) {
		return false;
	}
	$saved = settings();
	return settings_are_bound( $saved ) && true === ( $saved[ $feature ] ?? in_array( $feature, array( 'rest_tools', 'imagify_pdf_protection', 'disable_comments', 'yoast_duplicate_post', 'rocket_patches' ), true ) );
}

/** Grant only the current administrator, and only when native Used CSS is ready. */
function maybe_grant_used_css() {
	if ( feature_enabled( 'used_css' ) && current_user_can( 'manage_options' ) && current_user_can( 'rocket_remove_unused_css' ) && ! is_wp_error( UsedCss\environment() ) ) {
		return UsedCss\activate();
	}
	return true;
}

function revoke_recorded_grants() {
	return UsedCss\revoke_grants();
}

/** Compare only the connector's requested keys, allowing additional stored metadata. */
function settings_match( $values, array $requested ): bool {
	if ( ! is_array( $values ) ) {
		return false;
	}
	foreach ( $requested as $key => $value ) {
		if ( ( $values[ $key ] ?? null ) !== $value ) {
			return false;
		}
	}
	return true;
}

/** The WordPress nonce binds an entire rendered settings form to these inputs. */
function settings_review_action( $stored, array $identity ): string {
	return 'church_connector_save_' . hash( 'sha256', maybe_serialize( array( $stored, $identity ) ) );
}

function settings_conflict(): \WP_Error {
	return new \WP_Error( 'church_connector_settings_changed', 'The saved settings or website address changed during review. Reload ChurchWeb Connector settings to review them again.', array( 'status' => 409 ) );
}

/** Apply native option filters, then condition the write on the exact reviewed database row. */
function save_reviewed_settings( array $saved, $previous, array $identity ) {
	global $wpdb;
	$filtered = sanitize_option( SETTINGS, $saved );
	$filtered = apply_filters( 'pre_update_option_' . SETTINGS, $filtered, $previous, SETTINGS );
	$filtered = apply_filters( 'pre_update_option', $filtered, SETTINGS, $previous );
	if ( ! settings_match( $filtered, $saved ) ) {
		return new \WP_Error( 'church_connector_settings_storage', 'WordPress could not save all the requested settings. Review the stored choices before trying again.', array( 'status' => 500 ) );
	}
	if ( current_identity() !== $identity || get_option( SETTINGS, null ) !== $previous ) {
		return settings_conflict();
	}
	if ( $filtered === $previous ) {
		return true;
	}
	$creating = null === $previous;
	if ( $creating ) {
		do_action( 'add_option', SETTINGS, $filtered );
	} else {
		do_action( 'update_option', SETTINGS, $previous, $filtered );
	}
	if ( current_identity() !== $identity ) {
		return settings_conflict();
	}
	if ( $creating ) {
		$changed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", SETTINGS, maybe_serialize( $filtered ) ) );
		wp_cache_delete( 'notoptions', 'options' );
	} else {
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND HEX(option_value) = HEX(%s)", maybe_serialize( $filtered ), SETTINGS, maybe_serialize( $previous ) ) );
	}
	wp_cache_delete( SETTINGS, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	if ( false === $changed ) {
		return new \WP_Error( 'church_connector_settings_storage', 'WordPress could not store the reviewed settings.', array( 'status' => 500 ) );
	}
	if ( 1 !== $changed ) {
		return get_option( SETTINGS, null ) !== $previous ? settings_conflict() : new \WP_Error( 'church_connector_settings_storage', 'WordPress could not store the reviewed settings.', array( 'status' => 500 ) );
	}
	if ( $creating ) {
		do_action( 'add_option_' . SETTINGS, SETTINGS, $filtered );
		do_action( 'added_option', SETTINGS, $filtered );
	} else {
		do_action( 'update_option_' . SETTINGS, $previous, $filtered, SETTINGS );
		do_action( 'updated_option', SETTINGS, $previous, $filtered );
	}
	return true;
}

function configure( array $flags, string $reviewed_binding = '' ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return new \WP_Error( 'church_connector_forbidden', 'Only an administrator can configure website connections.', array( 'status' => 403 ) );
	}
	$identity = current_identity();
	if ( is_multisite() || ! valid_identity( $identity ) ) {
		return new \WP_Error( 'church_connector_site', 'Use a single WordPress site with HTTPS Site Address and WordPress Address on the same host, without custom ports.', array( 'status' => 400 ) );
	}
	$stored   = get_option( SETTINGS, null );
	$previous = is_array( $stored ) ? $stored : array();
	if ( '' !== $reviewed_binding && settings_review_action( $stored, $identity ) !== $reviewed_binding ) {
		return settings_conflict();
	}
	$saved = array(
		'schema'             => 1,
		'home'               => $identity['home'],
		'wordpress'          => $identity['wordpress'],
		'binding_hash'       => identity_fingerprint( $identity ),
		'reviewed_addresses' => base64_encode( $identity['home'] . "\0" . $identity['wordpress'] ),
	);
	foreach ( array( 'enabled', 'compatibility', 'codex', 'used_css' ) as $key ) {
		$saved[ $key ] = ( $flags[ $key ] ?? false ) === true;
	}
	$retention = RevisionRetention\choices( $flags, $previous );
	if ( is_wp_error( $retention ) ) {
		return $retention;
	}
	$saved += $retention;

	// Missing flags in older callers preserve this configuration choice; new or legacy absence receives the enabled default.
	$saved['imagify_pdf_protection'] = ( $flags['imagify_pdf_protection'] ?? $previous['imagify_pdf_protection'] ?? true ) === true;
	$saved['disable_comments']       = ( $flags['disable_comments'] ?? $previous['disable_comments'] ?? true ) === true;
	$saved['rest_tools']             = ( $flags['rest_tools'] ?? true ) === true;
	$saved['redirection_tools']      = ( $flags['redirection_tools'] ?? false ) === true;
	$saved['yoast_duplicate_post']   = ( $flags['yoast_duplicate_post'] ?? $previous['yoast_duplicate_post'] ?? true ) === true;
	foreach ( array( 'tsf_tools', 'snippets_tools', 'wsform_tools' ) as $key ) {
		$saved[ $key ] = ( $flags[ $key ] ?? false ) === true; }
	// Save the actual choice; rendering never invents a different checkbox value.
	$saved['rocket_patches']       = ( $flags['rocket_patches'] ?? $previous['rocket_patches'] ?? true ) === true;
	$saved['generatepress_bridge'] = ( $flags['generatepress_bridge'] ?? false ) === true;
	$saved['setup_pending']        = ( $flags['setup_pending'] ?? $previous['setup_pending'] ?? false ) === true;
	if ( 1 === ( $previous['schema'] ?? null ) ) {
		// Other registered settings filters may have persisted additional metadata.
		$saved += array_diff_key( $previous, array( 'grant_cleanup_pending' => true ) );
	}
	// Rebinding a copy or an unverifiable legacy installation must clear inherited grants before any helper resumes.
	$cleanup                      = null !== $stored && ( reviewed_identity( $previous ) !== $identity || ! settings_match( $previous, $identity ) || ! empty( $previous['grant_cleanup_pending'] ) );
	$saved['plugin_deactivation'] = ! $cleanup && true === ( current_user_can( 'activate_plugins' ) ? ( $flags['plugin_deactivation'] ?? $previous['plugin_deactivation'] ?? false ) : ( $previous['plugin_deactivation'] ?? false ) );
	$saved['plugin_deletion']     = ! $cleanup && true === ( current_user_can( 'delete_plugins' ) ? ( $flags['plugin_deletion'] ?? $previous['plugin_deletion'] ?? false ) : ( $previous['plugin_deletion'] ?? false ) );
	$public_key                   = current_user_can( 'activate_plugins' ) && current_user_can( 'delete_plugins' ) ? ( $flags['plugin_review_key'] ?? null ) : null;
	$public_key                 ??= $previous['plugin_review_key'] ?? '';
	$saved['plugin_review_key']   = ! $cleanup && is_string( $public_key ) && preg_match( '/^[a-f0-9]{64}$/D', $public_key ) ? $public_key : '';
	if ( $cleanup ) {
		$saved['grant_cleanup_pending'] = true;
	}
	if ( '' !== $reviewed_binding ) {
		$result = save_reviewed_settings( $saved, $stored, $identity );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
	} else {
		$all_choices = static function ( $proposed, $option, $old ) use ( $saved ) {
			return SETTINGS === $option && ! settings_match( $proposed, $saved ) ? $old : $proposed;
		};
		add_filter( 'pre_update_option', $all_choices, PHP_INT_MAX, 3 );
		try {
			update_option( SETTINGS, $saved, false );
		} finally {
			remove_filter( 'pre_update_option', $all_choices, PHP_INT_MAX );
		}
	}
	if ( ! settings_match( settings(), $saved ) ) {
		return new \WP_Error( 'church_connector_settings_storage', 'WordPress could not save all the requested settings. Review the stored choices before trying again.', array( 'status' => 500 ) );
	}
	if ( $cleanup ) {
		$result = revoke_recorded_grants();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$pending = settings();
		if ( ! settings_match( $pending, $saved ) ) {
			return settings_conflict();
		}
		unset( $saved['grant_cleanup_pending'] );
		$result = save_reviewed_settings( $saved, $pending, $identity );
		if ( is_wp_error( $result ) || ! settings_match( settings(), $saved ) || ! empty( settings()['grant_cleanup_pending'] ) ) {
			return is_wp_error( $result ) ? $result : settings_conflict();
		}
	}
	$result = maybe_grant_used_css();
	return is_wp_error( $result ) ? $result : true;
}

function activate( $network_wide = false ): void {
	if ( $network_wide || is_multisite() ) {
		wp_die( 'ChurchWeb Connector currently supports single-site WordPress only.' );
	}
	if ( ! current_user_can( 'activate_plugins' ) || ! current_user_can( 'manage_options' ) ) {
		wp_die( 'An administrator must activate ChurchWeb Connector.' );
	}
	// Only a missing settings option identifies a new installation. A copy or
	// unrecognised configuration must be reviewed in Settings before rebinding.
	$saved    = get_option( SETTINGS, null );
	$identity = current_identity();
	if ( null !== $saved && ( ! is_array( $saved ) || 1 !== ( $saved['schema'] ?? null )
		|| ! settings_match( $saved, $identity ) || reviewed_identity( $saved ) !== $identity || ! empty( $saved['grant_cleanup_pending'] ) ) ) {
		return;
	}
	if ( null !== $saved ) {
		RevisionRetention\migrate();
		$saved = settings();
	}
	$flags            = $saved ?? array(
		'compatibility'          => true,
		'codex'                  => false,
		'used_css'               => true,
		'rest_tools'             => true,
		'imagify_pdf_protection' => true,
		'disable_comments'       => true,
		'redirection_tools'      => true,
		'yoast_duplicate_post'   => true,
		'tsf_tools'              => true,
		'snippets_tools'         => true,
		'wsform_tools'           => true,
		'generatepress_bridge'   => true,
		'rocket_patches'         => true,
		'setup_pending'          => true,
	);
	$flags['enabled'] = true;
	$result           = configure( $flags );
	if ( is_wp_error( $result ) ) {
		wp_die( esc_html( $result->get_error_message() ) );
	}
	if ( null === $saved ) {
		set_transient( welcome_key(), current_identity(), DAY_IN_SECONDS );
		Maintenance\initial_auto_update( Updates\plugin_file() );
		AdapterSetup\schedule();
	}
}

if ( isset( $_SERVER['HTTP_X_CHURCHWEB_RENDER'] ) ) {
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	add_action(
		'init',
		static function () {
			load_editorial_tools();
			CardMigration\render();
		},
		99
	);
}

// Configuration hooks load on every request, independently of MCP readiness or sign-in.
require_once __DIR__ . '/includes/configuration.php';
require_once __DIR__ . '/includes/discussion.php';
require_once __DIR__ . '/includes/revision-retention.php';
require_once __DIR__ . '/includes/media-alt.php';
require_once __DIR__ . '/includes/review-actions.php';
require_once __DIR__ . '/includes/classic-hooks.php';
require_once __DIR__ . '/includes/post-expiry.php';
require_once __DIR__ . '/includes/listing-transcript.php';
require_once __DIR__ . '/includes/used-css.php';
require_once __DIR__ . '/includes/page-cache.php';
require_once __DIR__ . '/includes/compatibility.php';
require_once __DIR__ . '/includes/rest-tools.php';

/** Load editorial callbacks before registration, including nested REST dispatches. */
function load_editorial_tools(): void {
	require_once __DIR__ . '/includes/post-files.php';
	require_once __DIR__ . '/includes/post-details.php';
	require_once __DIR__ . '/includes/draft-blocks.php';
	require_once __DIR__ . '/includes/legacy-blocks.php';
	require_once __DIR__ . '/includes/legacy-migration.php';
	require_once __DIR__ . '/includes/section-migration.php';
	require_once __DIR__ . '/includes/migration-editor.php';
	require_once __DIR__ . '/includes/card-migration.php';
	require_once __DIR__ . '/includes/card-comparison.php';
	require_once __DIR__ . '/includes/card-exception.php';
	require_once __DIR__ . '/includes/block-fields.php';
	require_once __DIR__ . '/includes/page-body.php';
	require_once __DIR__ . '/includes/editorial.php';
	require_once __DIR__ . '/includes/navigation.php';
	require_once __DIR__ . '/includes/elements.php';
}

if ( 'cli' === PHP_SAPI || is_admin() || wp_doing_cron() || did_action( 'wp_abilities_api_init' ) ) {
	load_editorial_tools();
} else {
	add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\load_editorial_tools', -1 );
}

require_once __DIR__ . '/includes/post-tools.php';
require_once __DIR__ . '/includes/routine-notices.php';
require_once __DIR__ . '/includes/editorial-abilities.php';
require_once __DIR__ . '/includes/scoped-abilities.php';
require_once __DIR__ . '/includes/yoast-duplicate-post.php';
require_once __DIR__ . '/includes/yoast-republish.php';
require_once __DIR__ . '/includes/design-tools.php';
require_once __DIR__ . '/includes/footer-copyright.php';
require_once __DIR__ . '/includes/pdf-upload.php';
require_once __DIR__ . '/includes/workbook.php';
require_once __DIR__ . '/includes/media-removal.php';
require_once __DIR__ . '/includes/redirection-tools.php';
require_once __DIR__ . '/includes/redirection-admin.php';
require_once __DIR__ . '/includes/generatepress-bridge.php';
require_once __DIR__ . '/includes/integration-tools.php';
require_once __DIR__ . '/includes/adapter-setup.php';
require_once __DIR__ . '/includes/generatepress-setup.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/privacy.php';
require_once __DIR__ . '/includes/post-attribution.php';
require_once __DIR__ . '/includes/attribution-admin.php';
require_once __DIR__ . '/includes/feature-errors.php';
require_once __DIR__ . '/includes/plugin-inventory.php';
require_once __DIR__ . '/includes/plugin-management.php';
require_once __DIR__ . '/includes/css-lookup.php';
require_once __DIR__ . '/includes/search-health.php';
require_once __DIR__ . '/includes/search-index.php';
require_once __DIR__ . '/includes/updates.php';
require_once __DIR__ . '/includes/connector-update-tools.php';
require_once __DIR__ . '/includes/rocket-updates.php';
require_once __DIR__ . '/includes/object-cache-status.php';
require_once __DIR__ . '/includes/server-resources.php';
require_once __DIR__ . '/includes/maintenance.php';
require_once __DIR__ . '/includes/defaults.php';
require_once __DIR__ . '/includes/status.php';

register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );
register_activation_hook( __FILE__, __NAMESPACE__ . '\\RevisionRetention\\schedule' );
add_action( 'deactivate_' . plugin_basename( __FILE__ ), __NAMESPACE__ . '\\RevisionRetention\\unschedule' );
add_action( 'admin_menu', __NAMESPACE__ . '\\admin_menu' );
add_action( 'admin_notices', __NAMESPACE__ . '\\dependency_notice' );
add_action( 'admin_post_church_connector_save', __NAMESPACE__ . '\\admin_save' );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), __NAMESPACE__ . '\\plugin_links' );
