<?php
/**
 * Administrator-only Connector updates over the bound site's MCP connection.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\UpdateTools;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Require the local update capabilities and the exact active site binding.
 *
 * @param mixed $input Requested site and optional selected version.
 * @return true|\WP_Error
 */
function permission( $input ) {
	if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'update_plugins' )
		|| ! Connector\feature_enabled( 'generatepress_bridge' ) || ! is_array( $input ) || ( $input['site_url'] ?? null ) !== Connector\bound_site() ) {
		return new \WP_Error( 'church_connector_update_denied', __( 'This action requires an administrator with permission to update plugins on the verified website.', 'church-website-connector' ), array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Refresh the native offer and report the website and versions to the caller.
 *
 * @param array $input Bound website address.
 * @return array|\WP_Error
 */
function check( $input ) {
	$allowed = permission( $input );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$offer = Updates\refresh_offer();
	if ( is_wp_error( $offer ) ) {
		return $offer;
	}
	return array(
		'site_url'          => Connector\bound_site(),
		'installed_version' => Connector\VERSION,
		'version'           => $offer['version'],
		'status'            => $offer['status'],
	);
}

/**
 * Install only the selected stable release after checking the offer again.
 *
 * @param array $input Bound website address and exact version to install.
 * @return array|\WP_Error
 */
function install( $input ) {
	$allowed = permission( $input );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$version = $input['version'] ?? '';
	if ( ! Updates\stable_version( $version ) ) {
		return new \WP_Error( 'church_connector_update_version', __( 'Select the exact stable Connector version to install.', 'church-website-connector' ), array( 'status' => 400 ) );
	}
	if ( ! wp_is_file_mod_allowed( 'plugins' ) ) {
		return new \WP_Error( 'church_connector_update_policy', __( 'This website blocks plugin file changes.', 'church-website-connector' ), array( 'status' => 403 ) );
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/update.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

	if ( ! \WP_Upgrader::create_lock( 'auto_updater' ) ) {
		return new \WP_Error( 'church_connector_update_busy', __( 'Another WordPress update is in progress. Check again after it finishes.', 'church-website-connector' ), array( 'status' => 409 ) );
	}
	try {
		$file    = Updates\plugin_file();
		$header  = WP_PLUGIN_DIR . '/' . $file;
		$current = get_plugin_data( $header, false, false )['Version'];
		if ( Connector\VERSION !== $current || ! is_plugin_active( $file ) ) {
			return new \WP_Error( 'church_connector_update_changed', __( 'The installed Connector changed. Read connection status in a fresh request.', 'church-website-connector' ), array( 'status' => 409 ) );
		}
		$offer = check( $input );
		if ( is_wp_error( $offer ) ) {
			return $offer;
		}
		if ( $version !== $offer['version'] ) {
			return new \WP_Error( 'church_connector_update_changed', __( 'The selected version differs from the latest stable release. Check again before installing.', 'church-website-connector' ), array( 'status' => 409 ) );
		}
		if ( 'available' !== $offer['status'] ) {
			return $offer;
		}

		// Pin the URL as well as the existing updater's checksum and unpacked header checks.
		$pin_package = static function ( $reply, $package, $upgrader, $extra ) use ( $file, $version ) {
			if ( ( $extra['plugin'] ?? null ) === $file && Updates\asset_url( $version, 'zip' ) !== $package ) {
				return new \WP_Error( 'church_connector_update_changed', __( 'The WordPress package differs from the selected release.', 'church-website-connector' ) );
			}
			return $reply;
		};
		$skin        = new \WP_Ajax_Upgrader_Skin();
		add_filter( 'upgrader_pre_download', $pin_package, 1, 4 );
		try {
			// Core's AJAX updater uses this path to keep an active plugin active.
			$upgrader = new \Plugin_Upgrader( $skin );
			$results  = $upgrader->bulk_upgrade( array( $file ), array( 'clear_update_cache' => false ) );
		} finally {
			remove_filter( 'upgrader_pre_download', $pin_package, 1 );
		}
		$result = is_array( $results ) ? ( $results[ $file ] ?? false ) : false;
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result || $skin->get_errors()->has_errors() || get_plugin_data( $header, false, false )['Version'] !== $version || ! is_plugin_active( $file ) ) {
			return new \WP_Error( 'church_connector_update_incomplete', __( 'WordPress could not verify the installed Connector. Check connection status before retrying.', 'church-website-connector' ), array( 'status' => 503 ) );
		}
		$offer['installed_version'] = $version;
		$offer['status']            = 'installed';
		return $offer;
	} finally {
		\WP_Upgrader::release_lock( 'auto_updater' );
	}
}

/** Register the administrator update actions on this website. */
function register(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! Connector\feature_enabled( 'generatepress_bridge' ) ) {
		return;
	}
	$schema = array(
		'type'                 => 'object',
		'properties'           => array( 'site_url' => array( 'type' => 'string' ) ),
		'required'             => array( 'site_url' ),
		'additionalProperties' => false,
	);
	$args   = array(
		'label'               => __( 'Check for a Connector update', 'church-website-connector' ),
		'description'         => __( 'Check GitHub immediately for this bound site and refresh only its Connector update offer. This action never installs a release.', 'church-website-connector' ),
		'category'            => 'church-connector',
		'input_schema'        => $schema,
		'permission_callback' => __NAMESPACE__ . '\\permission',
		'execute_callback'    => __NAMESPACE__ . '\\check',
		'meta'                => array(
			'show_in_rest' => false,
			'mcp'          => array( 'public' => true ),
			'annotations'  => array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			),
		),
	);
	wp_register_ability( 'church-connector/check-connector-update', $args );

	$rocket                                    = $args;
	$rocket['label']                           = __( 'Check WP Rocket version', 'church-website-connector' );
	$rocket['description']                     = __( 'Check the active WP Rocket version and licensed offer on this bound website. Verify ambiguous versions against the public WP Rocket plugin changelog without installing anything.', 'church-website-connector' );
	$rocket['execute_callback']                = Connector\RocketUpdates\check( ... );
	$rocket['meta']['annotations']['readonly'] = true;
	wp_register_ability( 'church-connector/check-rocket-update', $rocket );

	$args['label']                                 = __( 'Install the selected Connector update', 'church-website-connector' );
	$args['description']                           = __( 'After explicit administrator approval, recheck GitHub and update only this site’s Connector to the selected exact version. Preserve the automatic-update preference. Verify connection status in a fresh request.', 'church-website-connector' );
	$args['input_schema']['properties']['version'] = array(
		'type'      => 'string',
		'pattern'   => '^[0-9]+\\.[0-9]+\\.[0-9]+$',
		'maxLength' => 32,
	);
	$args['input_schema']['required'][]            = 'version';
	$args['execute_callback']                      = __NAMESPACE__ . '\\install';
	$args['meta']['annotations']['destructive']    = true;
	wp_register_ability( 'church-connector/install-connector-update', $args );

	$args['label']       = __( 'Update WP Rocket', 'church-website-connector' );
	$args['description'] = __( 'Only on administrator instruction, install the exact licensed stable WP Rocket version on this bound site. Verify active version in a fresh request.', 'church-website-connector' );
	$args['input_schema']['properties']['version']['pattern'] = Connector\RocketUpdates\PATTERN;
	$args['execute_callback']                                 = Connector\RocketUpdates\install( ... );
	wp_register_ability( 'church-connector/install-rocket-update', $args );
}
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register' );
