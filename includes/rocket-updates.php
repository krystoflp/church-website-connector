<?php
/**
 * On-demand WP Rocket upgrades through the active site's licensed updater.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\RocketUpdates;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\UpdateTools;

defined( 'ABSPATH' ) || exit;

const PLUGIN  = 'wp-rocket/wp-rocket.php';
const PATTERN = '^(0|[1-9][0-9]*)(\.(0|[1-9][0-9]*)){1,3}$';
const MINIMUM = '3.24';

/**
 * Accept stable vendor versions, including four-part patches.
 *
 * @param mixed $version Candidate version.
 */
function stable( mixed $version ): bool {
	return is_string( $version ) && strlen( $version ) <= 32 && 1 === preg_match( '/' . PATTERN . '/D', $version );
}

/**
 * Keep compatibility separate from permission to install a new series.
 *
 * @param mixed $version Installed WP Rocket version.
 */
function supported( mixed $version ): bool {
	return stable( $version ) && version_compare( $version, MINIMUM, '>=' );
}

/**
 * Never propagate third-party messages or package URLs.
 *
 * @param string $reason Internal offer check identifier.
 */
function failure( string $reason = '' ): \WP_Error {
	$message = __( 'WP Rocket update could not be verified.', 'church-website-connector' );
	$detail  = match ( $reason ) {
		'local'     => __( 'Active plugin or file version mismatch.', 'church-website-connector' ),
		'updater'   => __( 'Updater unavailable.', 'church-website-connector' ),
		'transport' => __( 'Vendor request failed.', 'church-website-connector' ),
		'http'      => __( 'Vendor returned a non-200 response.', 'church-website-connector' ),
		'response'  => __( 'Malformed vendor response.', 'church-website-connector' ),
		'plugin'    => __( 'Offer identifies another plugin.', 'church-website-connector' ),
		'version'   => __( 'Invalid or ineligible version.', 'church-website-connector' ),
		'empty'     => __( 'No download package supplied.', 'church-website-connector' ),
		'url'       => __( 'Package URL rejected.', 'church-website-connector' ),
		'exception' => __( 'Unexpected updater exception.', 'church-website-connector' ),
		default     => '',
	};
	if ( '' !== $detail ) {
		$message .= ' [rocket:' . $reason . '] ' . $detail;
	}
	return new \WP_Error( 'church_rocket_update_failed', $message, array( 'status' => 409 ) );
}

/** Read the loaded version even when the optional plugin is absent. */
function active_version(): string {
	return defined( 'WP_ROCKET_VERSION' ) ? (string) WP_ROCKET_VERSION : '';
}

/** Read only the running plugin's own offer. Never use a submitted URL. */
function offer(): object {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$path = WP_PLUGIN_DIR . '/' . PLUGIN;
	if ( ! defined( 'WP_ROCKET_VERSION' ) || ! supported( WP_ROCKET_VERSION )
		|| ! is_plugin_active( PLUGIN ) || ! is_readable( $path ) || WP_ROCKET_VERSION !== get_plugin_data( $path, false, false )['Version'] ) {
		return failure( 'local' );
	}
	try {
		$container = apply_filters( 'rocket_container', null );
		$service   = is_object( $container ) && is_callable( array( $container, 'get' ) ) ? $container->get( 'plugin_updater_subscriber' ) : null;
		if ( ! is_object( $service ) || ! is_callable( array( $service, 'get_latest_version_data' ) ) ) {
			return failure( 'updater' );
		}
		$data = $service->get_latest_version_data();
		if ( is_wp_error( $data ) ) {
			$error = $data->get_error_data();
			if ( is_array( $error ) && isset( $error['error_code'] ) ) {
				return failure( 'transport' );
			}
			return failure( is_array( $error ) && isset( $error['http_code'] ) ? 'http' : 'response' );
		}
		if ( ! is_object( $data ) || ! isset( $data->plugin ) ) {
			return failure( 'response' );
		}
		if ( PLUGIN !== $data->plugin ) {
			return failure( 'plugin' );
		}
		if ( ! stable( $data->new_version ?? null ) || ! stable( $data->stable_version ?? null )
			|| version_compare( $data->new_version, $data->stable_version, '>' ) ) {
			return failure( 'version' );
		}
		if ( '' === ( $data->package ?? '' ) ) {
			return failure( 'empty' );
		}
		if ( ! is_string( $data->package ?? null ) || ! preg_match( '~^https://(?:api\.|download\.|downloads\.)?wp-rocket\.me/[a-zA-Z0-9_./%-]+\.zip$~D', $data->package ) ) {
			return failure( 'url' );
		}
		return $data;
	} catch ( \Throwable ) {
		return failure( 'exception' );
	}
}

/**
 * Return only the site and version comparison.
 *
 * @param array $input Bound site.
 */
function check( array $input ): array|\WP_Error {
	$allowed = UpdateTools\permission( $input );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$data = offer();
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	return array(
		'site_url'          => C\bound_site(),
		'installed_version' => active_version(),
		'version'           => $data->new_version,
		'approval_required' => version_compare( active_version(), $data->new_version, '<' ) && ! same_series( $data->new_version ),
		'status'            => version_compare( active_version(), $data->new_version, '<' ) ? 'available' : 'current',
	);
}

/**
 * Reject a substituted download before core replaces the active plugin.
 *
 * @param string $source  Extracted directory.
 * @param string $version Expected release.
 */
function validate_source( string $source, string $version ): string|\WP_Error {
	$file = trailingslashit( $source ) . 'wp-rocket.php';
	if ( 'wp-rocket' !== basename( $source ) || ! is_readable( $file ) ) {
		return failure();
	}
	$header = get_plugin_data( $file, false, false );
	return $version === $header['Version'] && 'WP Rocket' === $header['Name']
		&& is_php_version_compatible( $header['RequiresPHP'] ) && is_wp_version_compatible( $header['RequiresWP'] ) ? $source : failure();
}

/**
 * Compare both series components as complete numbers.
 *
 * @param string $version Offered stable version.
 */
function same_series( string $version ): bool {
	$current = active_version();
	return stable( $current ) && stable( $version )
		&& array_slice( explode( '.', $current ), 0, 2 ) === array_slice( explode( '.', $version ), 0, 2 );
}

/** Show only cached version information. Do not initiate a vendor check. */
function policy(): array {
	$current = active_version();
	$pending = get_site_transient( 'update_plugins' )->response[ PLUGIN ]->new_version ?? '';
	$newer   = stable( $current ) && stable( $pending ) && version_compare( $pending, $current, '>' );
	return array(
		'patches_enabled'   => C\feature_enabled( 'rocket_patches' ),
		'offered_version'   => $newer ? $pending : null,
		'approval_required' => $newer && ! same_series( $pending ),
	);
}

/**
 * WP Rocket normally disables all native auto-updates at priority ten.
 * Permit only a stable forward patch on the active, bound site during cron.
 *
 * @param mixed  $decision Existing WordPress decision.
 * @param object $item     Plugin update offer.
 * @return mixed
 */
function automatic( $decision, $item ) {
	// A preference probe with no offer must retain the existing plugin policy.
	if ( PLUGIN !== ( $item->plugin ?? null ) || ( null === $decision && '' === ( $item->new_version ?? '' ) ) ) {
		return $decision;
	}
	$version = $item->new_version ?? '';
	if ( ! wp_doing_cron() || ! stable( $version ) || ! same_series( $version ) || ! empty( $item->disable_autoupdate )
		|| ! C\feature_enabled( 'rocket_patches' ) || ! supported( active_version() )
		|| ! version_compare( $version, active_version(), '>' ) || ! in_array( PLUGIN, (array) get_option( 'active_plugins', array() ), true ) ) {
		return false;
	}
	C\Maintenance\update_api();
	return wp_is_file_mod_allowed( 'plugins' ) && wp_is_auto_update_enabled_for_type( 'plugin' );
}
add_filter( 'auto_update_plugin', __NAMESPACE__ . '\\automatic', 11, 2 );

/**
 * Bind the unpacked version to the specific automatic upgrader instance.
 *
 * @return \WeakMap<object,string>
 */
function targets(): \WeakMap {
	static $targets;
	return $targets ??= new \WeakMap();
}

/**
 * The manual AJAX skin inherits the automatic skin but has explicit approval.
 *
 * @param object $worker WordPress upgrader.
 */
function background_worker( object $worker ): bool {
	return $worker->skin instanceof \Automatic_Upgrader_Skin && ! ( $worker->skin instanceof \WP_Ajax_Upgrader_Skin );
}

/**
 * Recheck the site licence and the series when core actually downloads.
 *
 * @param mixed  $reply   Existing pre-download result.
 * @param string $package Package location from core.
 * @param object $worker  Upgrader instance.
 * @param array  $extra   Core plugin context.
 * @return mixed
 */
function background_download( $reply, $package, $worker, $extra ) {
	if ( PLUGIN !== ( $extra['plugin'] ?? null ) || ! background_worker( $worker ) ) {
		return $reply;
	}
	$cached = get_site_transient( 'update_plugins' )->response[ PLUGIN ] ?? null;
	if ( ! $cached || PLUGIN !== ( $cached->plugin ?? null ) || ! automatic( false, $cached ) || false !== $reply ) {
		return failure();
	}
	$data = offer();
	if ( is_wp_error( $data ) || $data->new_version !== $cached->new_version || $package !== $data->package ) {
		return failure();
	}
	targets()[ $worker ] = $data->new_version;
	return $reply;
}
add_filter( 'upgrader_pre_download', __NAMESPACE__ . '\\background_download', PHP_INT_MAX, 4 );

/**
 * Stop even a correctly named patch archive if its contents cross series.
 *
 * @param mixed  $source Extracted directory or earlier error.
 * @param string $remote Temporary parent.
 * @param object $worker Upgrader instance.
 * @param array  $extra  Core plugin context.
 * @return mixed
 */
function background_source( $source, $remote, $worker, $extra ) {
	if ( PLUGIN !== ( $extra['plugin'] ?? null ) || ! background_worker( $worker ) || is_wp_error( $source ) ) {
		return $source;
	}
	$version = targets()[ $worker ] ?? '';
	unset( targets()[ $worker ] );
	return same_series( $version ) && C\feature_enabled( 'rocket_patches' ) ? validate_source( $source, $version ) : failure();
}
add_filter( 'upgrader_source_selection', __NAMESPACE__ . '\\background_source', PHP_INT_MAX, 4 );

/**
 * Pin this request's update without persisting the private offer.
 *
 * @param object $data Fresh vendor offer.
 */
function upgrade( object $data ): bool {
	$skin     = new \WP_Ajax_Upgrader_Skin();
	$upgrader = new \Plugin_Upgrader( $skin );
	$version  = $data->new_version;
	$package  = $data->package;
	$inject   = static function ( $updates ) use ( $data ) {
		$updates                     = is_object( $updates ) ? clone $updates : new \stdClass();
		$updates->response[ PLUGIN ] = clone $data;
		return $updates;
	};
	$pin      = static function ( $reply, $url, $worker ) use ( $upgrader, $package ) {
		return $worker === $upgrader && $url !== $package ? failure() : $reply;
	};
	$verify   = static function ( $source, $remote, $worker ) use ( $upgrader, $version ) {
		if ( $worker !== $upgrader || is_wp_error( $source ) ) {
			return $source;
		}
		return validate_source( $source, $version );
	};
	add_filter( 'site_transient_update_plugins', $inject, PHP_INT_MAX );
	add_filter( 'upgrader_pre_download', $pin, PHP_INT_MAX, 3 );
	add_filter( 'upgrader_source_selection', $verify, PHP_INT_MAX, 3 );
	try {
		$results = $upgrader->bulk_upgrade( array( PLUGIN ), array( 'clear_update_cache' => false ) );
	} finally {
		remove_filter( 'site_transient_update_plugins', $inject, PHP_INT_MAX );
		remove_filter( 'upgrader_pre_download', $pin, PHP_INT_MAX );
		remove_filter( 'upgrader_source_selection', $verify, PHP_INT_MAX );
	}
	return is_array( $results ) && is_array( $results[ PLUGIN ] ?? null ) && ! $skin->get_errors()->has_errors();
}

/**
 * Recheck the selected version under the core update lock.
 *
 * @param array $input Bound site and exact approved version.
 */
function install( array $input ): array|\WP_Error {
	$allowed = UpdateTools\permission( $input );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$version = $input['version'] ?? null;
	if ( ! stable( $version ) || ! wp_is_file_mod_allowed( 'plugins' ) || is_multisite() ) {
		return failure();
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/update.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	if ( 'direct' !== get_filesystem_method( array(), WP_PLUGIN_DIR ) || ! \WP_Upgrader::create_lock( 'auto_updater' ) ) {
		return failure();
	}
	try {
		$data = offer();
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( $version !== $data->new_version || version_compare( $version, active_version(), '<' ) ) {
			return failure();
		}
		$status = 'current';
		if ( active_version() !== $version ) {
			if ( ! upgrade( $data ) || ! is_plugin_active( PLUGIN ) || get_plugin_data( WP_PLUGIN_DIR . '/' . PLUGIN, false, false )['Version'] !== $version ) {
				return failure();
			}
			$status = 'installed';
		}
		return array(
			'site_url'          => C\bound_site(),
			'installed_version' => $version,
			'version'           => $version,
			'status'            => $status,
		);
	} catch ( \Throwable ) {
		return failure();
	} finally {
		\WP_Upgrader::release_lock( 'auto_updater' );
	}
}
