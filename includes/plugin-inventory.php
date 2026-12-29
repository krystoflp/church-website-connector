<?php
/**
 * Read plugin headers for the current bound website.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\PluginInventory;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\Integrations as I;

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
 * Read only the fields needed to identify and review installed plugins.
 *
 * @param string $file Plugin file relative to its WordPress plugin directory.
 * @param array  $data Native plugin headers.
 * @param string $mode Activation type.
 * @return array
 */
function plugin_row( string $file, array $data, string $mode ): array {
	$name         = (string) $data['Name'];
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
	return inventory( false );
}

/**
 * Check the requested site before collecting either inventory.
 *
 * @param array|null $input Optional expected addresses, inventory scope and one-call override.
 */
function read_site( ?array $input = null ): array|\WP_Error {
	$status = Connector\mcp_connection_status();
	if ( is_wp_error( $status ) ) {
		return $status;
	}
	$endpoint = $status['connections']['generatepress_mcp'];
	if ( $input && ( ( $input['site_url'] ?? null ) !== $status['current_site_url']
		|| $input['site_url'] !== $status['bound_site_url'] || ( $input['native_endpoint'] ?? null ) !== $endpoint ) ) {
		return new \WP_Error( 'church_connector_site_binding', 'Check the expected website and native endpoint before reading inventory.', array( 'status' => 403 ) );
	}

	$result                    = array_intersect_key(
		$status,
		array_flip(
			array(
				'current_site_url',
				'bound_site_url',
				'enabled_on_current_site',
				'plugin_version',
				'connector_auto_updates',
				'github_update_check',
				'serious_issues',
				'rest_tools_enabled',
				'revision_cleanup',
			)
		)
	);
	$result['native_endpoint'] = $endpoint;
	$result['dependencies']    = array_intersect_key( $status['dependencies'], array_flip( array( 'wp_rocket_version', 'mcp_adapter', 'mcp_adapter_minimum' ) ) );
	$result['rocket_updates']  = array_intersect_key( $status['rocket_updates'] ?? array(), array_flip( array( 'offered_version', 'approval_required' ) ) );
	$readiness                 = array_flip( array( 'enabled', 'compatible' ) );
	$result['redirection']     = array_intersect_key( $status['redirection'], $readiness );
	$result['integrations']    = array_map( static fn( array $item ): array => array_intersect_key( $item, $readiness ), $status['integrations'] );

	$sample                     = $status['server_resources'];
	$result['server_resources'] = array( 'sampled_at_utc' => $sample['sampled_at_utc'] );
	foreach ( array( 'server', 'opcache', 'request' ) as $scope ) {
		$result['server_resources'][ $scope ] = array(
			'warnings' => $sample[ $scope ]['warnings'],
			'metrics'  => array_filter( $sample[ $scope ]['metrics'], static fn( string $key ): bool => str_ends_with( $key, '_percent' ), ARRAY_FILTER_USE_KEY ),
		);
	}
	$override                  = $input['override_overload'] ?? false;
	$result['inventory_state'] = inventory_state( $sample, true === $override );
	if ( 'deferred' === $result['inventory_state'] ) {
		return $result;
	}
	return inventory( 'full' === ( $input['inventory'] ?? 'full' ), $result );
}

/**
 * Use the existing critical assessment plus the earlier OPcache key threshold.
 *
 * @param array $sample   Current request's resource snapshot.
 * @param bool  $override Explicit permission for this read only.
 */
function inventory_state( array $sample, bool $override ): string {
	if ( ( $sample['opcache']['metrics']['keys_percent'] ?? 0 ) >= 94 || in_array( 'critical', array_column( $sample, 'health' ), true ) ) {
		return $override ? 'overridden' : 'deferred';
	}
	return 'complete';
}

/**
 * Collect metadata only after the calling ability has verified the binding.
 *
 * @param bool  $full   Include inactive plugins, themes and snippet metadata.
 * @param array $result Verified connection summary for a combined request.
 */
function inventory( bool $full, array $result = array() ): array|\WP_Error {
	$permission = permission();
	if ( is_wp_error( $permission ) ) {
		return $permission;
	}
	if ( ! $result ) {
		$result = array(
			'current_site_url' => Connector\current_identity()['home'],
			'bound_site_url'   => Connector\bound_site(),
			'native_endpoint'  => Connector\connection_details()['generatepress_mcp'],
		);
	}

	require_once ABSPATH . 'wp-admin/includes/plugin.php';

	// Refresh the WordPress plugin list without clearing update offers or other caches.
	wp_clean_plugins_cache( false );
	$plugins = array();
	foreach ( get_plugins() as $file => $data ) {
		$active = is_plugin_active( $file );
		if ( $full || $active ) {
			$plugins[] = plugin_row( $file, $data, $active ? 'active' : 'inactive' );
		}
	}
	foreach ( get_mu_plugins() as $file => $data ) {
		$plugins[] = plugin_row( $file, $data, 'must_use' );
	}

	if ( $full ) {
		foreach ( get_dropins() as $file => $data ) {
			$plugins[] = plugin_row( $file, $data, 'drop_in' );
		}
	}

	$result += array(
		'wordpress_version' => get_bloginfo( 'version' ),
		'php_version'       => PHP_VERSION,
		'plugins'           => $plugins,
	);
	if ( $full ) {
		$result['themes']   = themes();
		$result['snippets'] = snippets();
	}
	return $result;
}

/** Retain broken themes and distinguish the parent in use by a child. */
function themes(): array {
	$rows       = array();
	$stylesheet = get_stylesheet();
	$template   = get_template();
	foreach ( wp_get_themes( array( 'errors' => null ) ) as $theme ) {
		$id      = $theme->get_stylesheet();
		$name    = (string) $theme->get( 'Name' );
		$version = sanitize_text_field( (string) $theme->get( 'Version' ) );
		$rows[]  = array(
			'stylesheet' => $id,
			'name'       => '' === $name ? $id : $name,
			'version'    => '' === $version ? null : $version,
			'activation' => $id === $stylesheet ? 'active' : ( $id === $template ? 'parent' : 'inactive' ),
			'broken'     => (bool) $theme->errors(),
		);
	}
	return $rows;
}

/** Read site-local snippet metadata only. Never infer an empty collection from a refusal. */
function snippets(): array {
	$failure = array( 'status' => 'unavailable' );
	try {
		$status = I\status( 'code-snippets' );
		if ( null === $status['installed_version'] ) {
			return array( 'status' => 'not_loaded' );
		}
		if ( ! $status['enabled'] ) {
			return array( 'status' => 'disabled' );
		}
		if ( ! $status['compatible'] ) {
			return array( 'status' => 'incompatible' );
		}
		if ( is_wp_error( I\base_permission() ) || is_wp_error( I\Snippets\permission() ) ) {
			return array( 'status' => 'forbidden' );
		}
		global $wpdb;
		$table = \Code_Snippets\code_snippets()->db->get_table_name( false );
		if ( $wpdb->prefix . 'snippets' !== $table || is_multisite() ) {
			return $failure;
		}
		// Read only site metadata. A failed native collection read can cache a false empty list.
		$previous = $wpdb->suppress_errors();
		try {
			$count = $wpdb->prepare( 'SELECT COUNT(*) AS total FROM %i', $table );
			$start = I\WriteGuard\native_rows( $count );
			if ( is_wp_error( $start ) || ! isset( $start[0]['total'] ) || ! ctype_digit( (string) $start[0]['total'] ) ) {
				return $failure;
			}
			$total  = (int) $start[0]['total'];
			$items  = array();
			$last   = 0;
			$scopes = \Code_Snippets\Model\Snippet::get_all_scopes();
			$usage  = array();
			do {
				$rows = I\WriteGuard\native_rows(
					$wpdb->prepare( 'SELECT id, name, scope, active, condition_id FROM %i WHERE id > %d ORDER BY id LIMIT 200', $table, $last )
				);
				if ( is_wp_error( $rows ) ) {
					return $failure;
				}
				foreach ( $rows as $row ) {
					$id     = (int) ( $row['id'] ?? 0 );
					$scope  = $row['scope'] ?? null;
					$active = (string) ( $row['active'] ?? '' );
					$link   = (string) ( $row['condition_id'] ?? '' );
					if ( $id <= $last || (string) $id !== (string) $row['id'] || ! is_string( $row['name'] ?? null )
						|| ! ctype_digit( $link ) || (string) (int) $link !== $link
						|| ! in_array( $scope, $scopes, true ) || ! in_array( $active, array( '-1', '0', '1' ), true ) ) {
						return $failure;
					}
					if ( '0' !== $link && 'condition' !== $scope && '-1' !== $active ) {
						if ( '1' === $active ) {
							$usage[ $link ] = 'in_use';
						} else {
							$usage[ $link ] ??= 'inactive_only';
						}
					}
					$last    = $id;
					$items[] = array(
						'id'         => $id,
						'name'       => $row['name'],
						'scope'      => $scope,
						'activation' => '-1' === $active ? 'trashed' : ( '1' === $active && 'condition' !== $scope ? 'active' : 'inactive' ),
					);
				}
				$more = 200 === count( $rows ) && count( $items ) < $total;
			} while ( $more );
			if ( count( $items ) !== $total || I\WriteGuard\native_rows( $count ) !== $start ) {
				return $failure;
			}
			// References can precede or follow their condition, including across batches.
			foreach ( $items as $index => $item ) {
				if ( 'condition' === $item['scope'] ) {
					$items[ $index ]['condition_usage'] = $usage[ $item['id'] ] ?? 'unreferenced';
				}
			}
			return array(
				'status' => 'ok',
				'items'  => $items,
			);
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	} catch ( \Throwable ) {
		return $failure;
	}
}

/** Register the inventory only when the connector is bound to this website. */
function register_ability(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! Connector\is_bound() ) {
		return;
	}

	$common = array(
		'category'            => 'church-connector',
		'input_schema'        => array(
			'type'                 => 'object',
			'additionalProperties' => false,
		),
		'permission_callback' => static fn(): bool => true === permission(),
		'meta'                => array(
			'show_in_rest' => false,
			'mcp'          => array( 'public' => true ),
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'open_world'  => false,
			),
		),
	);
	wp_register_ability(
		'church-connector/list-active-plugins',
		$common + array(
			'label'            => 'List active WordPress plugins',
			'description'      => 'Read the bound website’s active and must-use plugins, installed versions, declared minimum PHP versions, and the current WordPress and PHP versions. Requires an administrator.',
			'execute_callback' => __NAMESPACE__ . '\\read',
		)
	);
	$common['input_schema']['properties'] = array(
		'site_url'          => array( 'type' => 'string' ),
		'native_endpoint'   => array( 'type' => 'string' ),
		'inventory'         => array(
			'type' => 'string',
			'enum' => array( 'active', 'full' ),
		),
		'override_overload' => array( 'type' => 'boolean' ),
	);
	wp_register_ability(
		'church-connector/list-site-inventory',
		$common + array(
			'label'            => 'List installed plugins, themes and snippets',
			'description'      => 'Read connection status and active plugins or full inventory including inactive plugins, themes and permitted snippet metadata. Defaults to full. Supply both site_url and native_endpoint with any options. Defer under pressure unless explicitly authorised to override for this read. Bound administrators only.',
			'execute_callback' => __NAMESPACE__ . '\\read_site',
		)
	);
}

add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_ability' );
