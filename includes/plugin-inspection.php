<?php
/**
 * On-demand evidence for individual installed plugins. Never load target code here.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\PluginManagement;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\RestTools as R;

defined( 'ABSPATH' ) || exit;

// Positive list only. No inferred authority from a name, directory or version.
const TARGETS = array(
	'health-check/health-check.php'             => array( 'Health Check & Troubleshooting', '1.7.1', 'health[-_]check|healthcheck', 'Review sessions, screenshots and troubleshooting files. Uninstall removes settings, user metadata and transients and can remove troubleshooting helpers.' ),
	'generatecloud/generatecloud.php'           => array( 'GenerateCloud', '1.2.0', 'generate[-_]?cloud|gblocks_public_keys|gblocks_pattern|gb_cloud', 'Verify local and remote libraries, keys, clients, licence and patterns. Settings and content may remain.' ),
	'ml-slider/ml-slider.php'                   => array( 'MetaSlider Slideshow', '3.116.0', 'meta[-_]?slider|ml[-_]slide|mlslider', 'Verify slider definitions, slides, Pro and rendered output. Uninstall clears campaign state and cache. Preserve slider exports.' ),
	'wordpress-importer/wordpress-importer.php' => array( 'WordPress Importer', '0.9.7', 'wordpress[-_]importer|wp_import|import_start|import_end|wxr_parser', 'Confirm completed import, archives, jobs, imported content and rollback. Removing files does not reverse an import.' ),
	'migrate-guru/migrateguru.php'              => array( 'Migrate Guru', '6.86', 'migrate[-_]?guru|migrateguru|bv_dynamic|bv_services|mg_clear_bv', 'Inspection only. Deactivation can contact a vendor. Review shared services, jobs, archives and rollback manually.' ),
);

/** Report enabled management version problems without a database usage scan. */
function diagnostics(): array {
	if ( ! C\feature_enabled( 'plugin_deactivation' ) && ! C\feature_enabled( 'plugin_deletion' ) ) {
		return array();
	}
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$errors  = array();
	$plugins = get_plugins();
	foreach ( TARGETS as $file => [$name, $minimum] ) {
		if ( isset( $plugins[ $file ] ) && ! C\DependencyVersions\accepts( $plugins[ $file ]['Version'], $minimum ) ) {
			$errors[ 'management_' . dirname( $file ) ] = C\FeatureErrors\problem( 'Plugin management', $name, $plugins[ $file ]['Version'], $minimum, null, '', 'Changes are blocked.' );
		}
	}
	return $errors;
}

/**
 * Digest the complete tree including hidden files. Reject non-ordinary entries.
 *
 * @throws \RuntimeException For an unsafe or incomplete tree.
 * @param string $dir Absolute directory.
 * @param string $pattern Optional theme reference pattern.
 */
function tree( string $dir, string $pattern = '' ): array {
	clearstatcache( true );
	if ( realpath( $dir ) !== $dir || ! is_dir( $dir ) ) {
		throw new \RuntimeException();
	}
	$items    = array();
	$bytes    = 0;
	$hits     = 0;
	$iterator = new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS );
	foreach ( new \RecursiveIteratorIterator( $iterator, \RecursiveIteratorIterator::SELF_FIRST ) as $item ) {
		$path = $item->getPathname();
		$key  = substr( $path, strlen( $dir ) + 1 );
		if ( $item->isLink() || realpath( $path ) !== $path || count( $items ) >= 5000 || ! preg_match( '/^[^\x00-\x1f]+$/uD', $key ) ) {
			throw new \RuntimeException();
		}
		if ( $item->isDir() ) {
			$items[ $key . '/' ] = '';
			continue;
		}
		$bytes += $item->getSize();
		if ( ! $item->isFile() || 1 !== stat( $path )['nlink'] || $bytes > 100000000 || ! is_readable( $path ) ) {
			throw new \RuntimeException();
		}
		$digest = hash_file( 'sha256', $path );
		if ( false === $digest ) {
			throw new \RuntimeException();
		}
		$items[ $key ] = $digest;
		if ( $pattern && preg_match( '/\.(php\d*|phtml|inc|html?|js|json|twig)$/iD', $key ) ) {
			if ( $item->getSize() > 4194304 ) {
				throw new \RuntimeException();
			}
			$source = ( new \SplFileObject( $path, 'rb' ) )->fread( $item->getSize() + 1 );
			if ( false === $source || strlen( $source ) !== $item->getSize() || false === preg_match( $pattern, $source, $match ) ) {
				throw new \RuntimeException();
			}
			if ( $match ) {
				++$hits;
			}
		}
	}
	ksort( $items, SORT_STRING );
	$context = hash_init( 'sha256' );
	foreach ( $items as $key => $digest ) {
		hash_update( $context, $key . "\0" . $digest . "\n" );
	}
	return array(
		'fingerprint' => hash_final( $context ),
		'entries'     => count( $items ),
		'references'  => $hits,
	);
}

/**
 * Count matches and bind their contents without returning any source or values.
 *
 * @throws \RuntimeException For invalid or incomplete results.
 * @param string $table Native table.
 * @param array  $fields Trusted column names.
 * @param string $pattern Provider pattern.
 * @param string $exclude Options excluded by name.
 */
function matches( string $table, array $fields, string $pattern, string $exclude = '' ): array {
	global $wpdb;
	// Use the short identifier for padding. Limit the scanned bytes before a regex scan.
	$fields = array_pad( $fields, 6, $fields[0] );
	$size   = C\Integrations\WriteGuard\native_rows(
		$wpdb->prepare(
			'SELECT SUM(COALESCE(OCTET_LENGTH(%i),0)+COALESCE(OCTET_LENGTH(%i),0)+COALESCE(OCTET_LENGTH(%i),0)+COALESCE(OCTET_LENGTH(%i),0)+COALESCE(OCTET_LENGTH(%i),0)+COALESCE(OCTET_LENGTH(%i),0)) AS bytes,COUNT(*) AS total FROM %i',
			$fields[0],
			$fields[1],
			$fields[2],
			$fields[3],
			$fields[4],
			$fields[5],
			$table
		)
	);
	if ( is_wp_error( $size ) || ! isset( $size[0]['total'] ) || (int) $size[0]['total'] > 250000 || (int) $size[0]['bytes'] > 134217728 ) {
		throw new \RuntimeException();
	}
	$sql  = $wpdb->prepare(
		"SELECT SHA2(value_text,256) AS digest FROM (SELECT CONCAT_WS(' ',%i,%i,%i,%i,%i,%i) AS value_text FROM %i WHERE %i NOT REGEXP %s) AS records WHERE LOWER(value_text) REGEXP %s LIMIT 501",
		$fields[0],
		$fields[1],
		$fields[2],
		$fields[3],
		$fields[4],
		$fields[5],
		$table,
		$fields[0],
		$exclude ? $exclude : '(?!)',
		$pattern
	);
	$rows = C\Integrations\WriteGuard\native_rows( $sql );
	if ( is_wp_error( $rows ) || count( $rows ) > 500 ) {
		throw new \RuntimeException();
	}
	$values = array_column( $rows, 'digest' );
	if ( count( $values ) !== count( $rows ) || in_array( null, $values, true ) ) {
		throw new \RuntimeException();
	}
	sort( $values );
	return array(
		'count'  => count( $values ),
		'digest' => hash( 'sha256', implode( '', $values ) ),
	);
}

/**
 * Inspect stored content, both active themes and scheduled work.
 *
 * @throws \RuntimeException If any mandatory check fails.
 * @param string $pattern Fixed provider markers.
 * @param string $slug Target directory.
 */
function usage( string $pattern, string $slug ): array {
	global $wpdb;
	$result = array();
	$tables = C\Integrations\WriteGuard\native_rows( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
	if ( is_wp_error( $tables ) || ! $tables ) {
		throw new \RuntimeException();
	}
	$names = array_map( 'current', $tables );
	foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->options ) as $required ) {
		if ( ! in_array( $required, $names, true ) ) {
			throw new \RuntimeException();
		}
	}
	$regex              = '/' . $pattern . '/i';
	$result['tables']   = array( 'count' => count( preg_grep( $regex, array_map( static fn( $name ) => substr( $name, strlen( $wpdb->prefix ) ), $names ) ) ) );
	$result['content']  = matches( $wpdb->posts, array( 'ID', 'post_type', 'post_status', 'post_content', 'post_excerpt', 'post_content_filtered' ), $pattern );
	$result['metadata'] = matches( $wpdb->postmeta, array( 'post_id', 'meta_key', 'meta_value' ), $pattern );
	// Preserve provider-owned housekeeping records separately from possible live references.
	$owned = match ( $slug ) {
		'ml-slider' => 'metaslider_(activate|plugin_version|plugin_path|new_user|campaign_state|tour_cancelled_on)|ms_was_installed_on',
		'health-check' => 'health-check-(dashboard-notices|default-theme|current-theme)',
		default => '(?!)',
	};
	// MetaSlider resets its cart price cache on every deleted post, even without a cart.
	if ( 'ml-slider' === $slug ) {
		$stamp = R\option_bytes( 'metaslider_ppcart_price_cache' );
		if ( is_string( $stamp ) && preg_match( '/^[1-9][0-9]{9}$/D', $stamp ) && (int) $stamp <= time() ) {
			$owned .= '|metaslider_ppcart_price_cache';
		}
	}
	$result['retained'] = matches( $wpdb->options, array( 'option_name', 'option_value' ), '^(' . $owned . ') ' );
	$result['settings'] = matches( $wpdb->options, array( 'option_name', 'option_value' ), $pattern, '^(active_plugins|recently_activated|auto_update_plugins|uninstall_plugins|cron|_site_transient_update_plugins|_site_transient_timeout_update_plugins|church_connector_pm_(state|audit)|' . $owned . ')$' );
	$queue              = $wpdb->prefix . 'actionscheduler_actions';
	if ( in_array( $queue, $names, true ) ) {
		$result['scheduler'] = matches( $queue, array( 'action_id', 'hook', 'status', 'args', 'extended_args' ), $pattern );
	}
	$result['users'] = matches( $wpdb->usermeta, array( 'meta_key', 'meta_value' ), $pattern );
	$cron            = R\option_bytes( 'cron' );
	if ( ! is_string( $cron ) || ! is_serialized( $cron ) ) {
		throw new \RuntimeException();
	}
	$result['jobs'] = array( 'count' => preg_match( $regex, $cron ) );
	$snippets       = $wpdb->prefix . 'snippets';
	if ( in_array( $snippets, $names, true ) ) {
		if ( 'ok' !== ( C\PluginInventory\snippets()['status'] ?? null ) ) {
			throw new \RuntimeException();
		}
		$result['snippets'] = matches( $snippets, array( 'id', 'active', 'code' ), $pattern );
	} elseif ( is_plugin_active( 'code-snippets/code-snippets.php' ) ) {
		throw new \RuntimeException();
	}
	foreach ( array_unique( array( get_template_directory(), get_stylesheet_directory() ) ) as $index => $dir ) {
		$theme                       = tree( $dir, $regex );
		$result[ 'theme_' . $index ] = array(
			'count'  => $theme['references'],
			'digest' => $theme['fingerprint'],
		);
	}
	return $result;
}

/** Check both generations of the troubleshooting helper, including broken links. */
function troubleshooting(): bool {
	foreach ( array( 'health-check-troubleshooting-mode.php', 'health-check-disable-plugins.php' ) as $name ) {
		$path = WPMU_PLUGIN_DIR . '/' . $name;
		if ( file_exists( $path ) || is_link( $path ) ) {
			return true;
		}
	}
	return is_dir( WPMU_PLUGIN_DIR ) && ! is_readable( WPMU_PLUGIN_DIR );
}

/**
 * Rebuild the registry and collect actionable findings. Never infer safe removal.
 *
 * @throws \RuntimeException Caught here to report incomplete evidence.
 * @param string $file Exact known plugin file.
 */
function inspect( string $file ): array {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	if ( ! isset( TARGETS[ $file ] ) ) {
		return array(
			'plugin' => $file,
			'blocks' => array( 'protected_or_unsupported' ),
		);
	}
	[$name, $minimum, $pattern, $effects] = TARGETS[ $file ];
	$slug                                 = dirname( $file );
	$dir                                  = WP_PLUGIN_DIR . '/' . $slug;
	$blocks                               = array();
	$report                               = compact( 'name', 'minimum', 'effects' );
	$report['plugin']                     = $file;
	$report['external_review']            = 'Verify runtime and indirect dependencies, other code and storage, public pages, retained data, jobs, backups, package, hooks and independent recovery. Missing evidence blocks changes.';
	if ( 'migrate-guru' === $slug ) {
		$blocks[] = 'external_side_effects';
	}
	$old = $wpdb->suppress_errors();
	try {
		wp_clean_plugins_cache( false );
		$plugins = get_plugins();
		$active  = get_option( 'active_plugins' );
		if ( ! is_array( $active ) || count( array_unique( $active ) ) !== count( $active ) || maybe_serialize( $active ) !== R\option_bytes( 'active_plugins' ) || array_diff( $active, array_keys( $plugins ) ) ) {
			throw new \RuntimeException();
		}
		$report['registry'] = hash( 'sha256', maybe_serialize( array( $plugins, $active, get_mu_plugins(), get_dropins() ) ) );
		if ( ! isset( $plugins[ $file ] ) ) {
			$report['state'] = file_exists( $dir ) || is_link( $dir ) ? 'unrecognised' : 'absent';
			$blocks[]        = 'missing';
		} else {
			$target            = $plugins[ $file ];
			$report['state']   = in_array( $file, $active, true ) ? 'active' : 'inactive';
			$report['version'] = $target['Version'];
			if ( ! C\DependencyVersions\accepts( $target['Version'], $minimum ) || html_entity_decode( $target['Name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== $name ) {
				$blocks[] = 'identity_or_version';
			}
			$report['requires'] = $target['RequiresPlugins'] ?? '';
			if ( $report['requires'] ) {
				$blocks[] = 'requires_review';
			}
			foreach ( $plugins as $other => $data ) {
				if ( $file === $other ) {
					continue;
				}
				if ( dirname( $other ) === $slug ) {
					$blocks[] = 'shared_directory';
				}
				if ( in_array( $slug, array_map( 'trim', explode( ',', strtolower( $data['RequiresPlugins'] ?? '' ) ) ), true ) || ( 'ml-slider' === $slug && 'ml-slider-pro' === dirname( $other ) ) ) {
					$report['dependants'][] = $other;
					$blocks[]               = 'required';
				}
			}
			$report['package'] = tree( $dir );
			$hooks             = get_option( 'uninstall_plugins', array() );
			if ( ! is_array( $hooks ) || isset( $hooks[ $file ] ) || has_action( 'deactivate_' . $file ) || ( has_action( 'activate_' . $file ) && ! ( 'ml-slider' === $slug && false !== has_action( 'activate_' . $file, 'metaslider_activate' ) ) ) ) {
				$blocks[] = 'unreviewed_hooks';
			}
			$report['uninstaller'] = is_file( $dir . '/uninstall.php' );
			if ( in_array( $slug, array( 'health-check', 'ml-slider' ), true ) !== $report['uninstaller'] ) {
				$blocks[] = 'unrecognised_uninstaller';
			}
			if ( 'health-check' === $slug && troubleshooting() ) {
				$blocks[] = 'troubleshooting_helper';
			}
			$evidence           = usage( $pattern, $slug );
			$report['counts']   = array_map( static fn( $row ) => $row['count'], $evidence );
			$report['evidence'] = hash_hmac( 'sha256', maybe_serialize( $evidence ), wp_salt() );
			foreach ( $report['counts'] as $group => $count ) {
				if ( $count && 'retained' !== $group ) {
					$blocks[] = 'references_' . $group;
				}
			}
		}
	} catch ( \Throwable ) {
		$blocks[] = 'incomplete';
	} finally {
		$wpdb->suppress_errors( $old );
	}
	$report['finding'] = match ( true ) {
		in_array( 'external_side_effects', $blocks, true ) => 'protected',
		in_array( 'incomplete', $blocks, true ) || in_array( 'identity_or_version', $blocks, true ) => 'unknown',
		in_array( 'required', $blocks, true ) => 'required',
		! empty( $blocks ) => 'blocked',
		! empty( $report['counts']['retained'] ) => 'stored_data',
		default => 'no_local_matches',
	};
	$report['blocks'] = array_values( array_unique( $blocks ) );
	return $report;
}
