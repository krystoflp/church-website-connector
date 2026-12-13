<?php
/**
 * Read plugin headers for the current bound website.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\PluginInventory;

use ChurchWebsiteConnector as Connector;

defined( 'ABSPATH' ) || exit;

/**
 * Require the same administrator and website binding as native connection status.
 *
 * @return true|\WP_Error
 */
function permission(): true|\WP_Error {
	$permission = Connector\status_permission();
	if ( is_wp_error( $permission ) ) {
		return $permission;
	}
	if ( ! Connector\is_bound() ) {
		return new \WP_Error( 'church_connector_site_binding', 'Review the website binding before reading the plugin inventory.', array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Read only the fields needed to identify and review active plugins.
 *
 * @param string $file Plugin file relative to its WordPress plugin directory.
 * @param array  $data Native plugin headers.
 * @param string $mode Activation type.
 * @return array
 */
function plugin_row( string $file, array $data, string $mode ): array {
	$name         = sanitize_text_field( $data['Name'] );
	$version      = sanitize_text_field( $data['Version'] );
	$requires_php = sanitize_text_field( $data['RequiresPHP'] );

	return array(
		'plugin'       => $file,
		'name'         => '' === $name ? $file : $name,
		'version'      => '' === $version ? null : $version,
		'requires_php' => '' === $requires_php ? null : $requires_php,
		'activation'   => $mode,
	);
}

/**
 * List active and must-use plugin files using the current site's WordPress registry.
 *
 * @return array|\WP_Error
 */
function read(): array|\WP_Error {
	$permission = permission();
	if ( is_wp_error( $permission ) ) {
		return $permission;
	}

	require_once ABSPATH . 'wp-admin/includes/plugin.php';

	$plugins = array();
	foreach ( get_plugins() as $file => $data ) {
		if ( is_plugin_active( $file ) ) {
			$plugins[] = plugin_row( $file, $data, 'active' );
		}
	}
	foreach ( get_mu_plugins() as $file => $data ) {
		$plugins[] = plugin_row( $file, $data, 'must_use' );
	}

	return array(
		'current_site_url'  => Connector\current_identity()['home'],
		'bound_site_url'    => Connector\bound_site(),
		'native_endpoint'   => Connector\connection_details()['generatepress_mcp'],
		'wordpress_version' => get_bloginfo( 'version' ),
		'php_version'       => PHP_VERSION,
		'plugins'           => $plugins,
	);
}

/** Register the inventory only when the connector is bound to this website. */
function register_ability(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! Connector\is_bound() ) {
		return;
	}

	wp_register_ability(
		'church-connector/list-active-plugins',
		array(
			'label'               => 'List active WordPress plugins',
			'description'         => 'Read the bound website’s active and must-use plugins, installed versions, declared minimum PHP versions, and the current WordPress and PHP versions. Requires an administrator.',
			'category'            => 'church-connector',
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
			),
			'permission_callback' => static fn(): bool => true === permission(),
			'execute_callback'    => __NAMESPACE__ . '\\read',
			'meta'                => array(
				'show_in_rest' => false,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'open_world'  => false,
				),
			),
		)
	);
}

add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_ability' );
