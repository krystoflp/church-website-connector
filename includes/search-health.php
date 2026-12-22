<?php
/**
 * On-demand Relevanssi inspection for a bound website.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Search;

use ChurchWebsiteConnector as Connector;

defined( 'ABSPATH' ) || exit;

// Only enable versions verified against the native search and indexing fixtures.
const REVIEWED_STANDARD = array( '4.28.12' );

const STATE   = 'church_connector_search_checkpoint';
const BATCH   = 10;
const ACTIONS = array( 'counts', 'missing', 'selected', 'initial', 'rebuild', 'resume' );

/**
 * Stop without exposing database, plugin or query text.
 *
 * @param string $reason Fixed public explanation.
 */
function failure( string $reason ): \WP_Error {
	return new \WP_Error( 'church_connector_search', $reason, array( 'status' => 409 ) );
}

/** Check both direct execution and transport calls. */
function permitted(): bool {
	return Connector\is_bound() && Connector\feature_enabled( 'generatepress_bridge' ) && current_user_can( 'manage_options' );
}

/**
 * Snapshot native candidates, including non-public statuses. Keep full ID sets private.
 *
 * @param array $base Identity and provider.
 * @param \wpdb $storage Same connection used for the native index and batch lock.
 * @throws \RuntimeException On an incomplete read or unexpected table.
 */
function inspect( array $base, \wpdb $storage ): array {
	global $relevanssi_variables;
	$table = $storage->prefix . 'relevanssi';
	if ( ( $relevanssi_variables['relevanssi_table'] ?? null ) !== $table || ( $relevanssi_variables['plugin_version'] ?? null ) !== $base['version'] ) {
		throw new \RuntimeException();
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fresh native index and catalog reads only.
	$query = relevanssi_generate_indexing_query( relevanssi_valid_status_array(), false, relevanssi_post_type_restriction(), ' LIMIT 25001' );
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The plugin builds its own eligibility query, no client SQL.
	$eligible = array_unique( array_map( 'intval', $storage->get_col( $query ) ) );
	if ( ! empty( $storage->last_error ) ) {
		throw new \RuntimeException();
	}
	$indexed = array_map( 'intval', $storage->get_col( $storage->prepare( 'SELECT DISTINCT doc FROM %i ORDER BY doc DESC LIMIT 25001', $table ) ) );
	if ( ! empty( $storage->last_error ) ) {
		throw new \RuntimeException();
	}
	$stats = $storage->get_row( $storage->prepare( 'SELECT COUNT(*) AS entries, COUNT(DISTINCT term) AS vocabulary FROM %i', $table ), ARRAY_A );
	if ( ! $stats || ( (int) $stats['entries'] && ! $indexed ) ) {
		throw new \RuntimeException();
	}
	if ( count( $eligible ) > 25000 || count( $indexed ) > 25000 ) {
		return array( 'report' => $base + array( 'health' => 'unsupported' ) );
	}
	$published = array();
	$revisions = array();
	foreach ( array_chunk( $eligible, 500 ) as $chunk ) {
		$rows = $storage->get_results( $storage->prepare( 'SELECT ID, post_status, post_modified_gmt FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY ID', $storage->posts, ...$chunk ) );
		if ( ! is_array( $rows ) || count( $rows ) !== count( $chunk ) ) {
			throw new \RuntimeException();
		}
		foreach ( $rows as $row ) {
			$revisions[] = $row->post_modified_gmt . '/' . $row->post_status;
			if ( 'publish' === $row->post_status ) {
				$published[] = (int) $row->ID;
			}
		}
	}
	$revision = hash( 'sha256', implode( '|', $revisions ) );
	$sizes    = $storage->get_results( $storage->prepare( 'SELECT TABLE_NAME AS name, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s)', $table, $table . '_log', $storage->posts ), ARRAY_A );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
	$bytes   = array_column( $sizes, 'bytes', 'name' );
	$missing = array_values( array_diff( $eligible, $indexed ) );
	$extra   = array_values( array_diff( $indexed, $eligible ) );
	$public  = array_intersect( $eligible, $published );
	$done    = 'done' === get_option( 'relevanssi_indexed' );
	$stale   = count( $indexed ) !== (int) get_option( 'relevanssi_doc_count' ) || (int) get_option( 'relevanssi_terms_count' ) !== (int) $stats['entries'];
	$state   = maybe_unserialize( $storage->get_var( $storage->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $storage->options, STATE ) ) ?? '' );
	if ( ! empty( $storage->last_error ) ) {
		throw new \RuntimeException();
	}
	$fields   = get_option( 'relevanssi_index_fields', '' );
	$settings = array();
	foreach ( array( 'index_post_types', 'index_taxonomies_list', 'index_comments', 'index_excerpt', 'expand_shortcodes', 'title_boost', 'post_type_weights', 'implicit_operator', 'fuzzy', 'min_word_length', 'log_queries', 'excerpts', 'highlight' ) as $key ) {
		$value            = get_option( 'relevanssi_' . $key );
		$settings[ $key ] = is_scalar( $value ) ? (string) $value : $value;
	}
	$settings['custom_fields'] = in_array( $fields, array( 'all', 'visible' ), true ) ? $fields : ( $fields ? 'selected' : 'none' );
	$status                    = match ( true ) {
		! empty( $state['building'] ) => 'interrupted',
		! $eligible => 'no_candidates',
		! $indexed => 'empty',
		(bool) $missing || (bool) $extra => 'partial',
		! $done => 'pending',
		$stale => 'stale_counts',
		default => 'complete',
	};
	$report = $base + array(
		'health'             => $status,
		'recommendation'     => match ( $status ) {
			'interrupted' => ! empty( $state['resetting'] ) ? 'rebuild' : 'resume',
			'empty' => $done ? 'rebuild' : 'initial',
			'partial' => $extra ? 'review_extra' : 'missing',
			'pending' => 'initial',
			'stale_counts' => 'counts',
			'no_candidates' => 'review_settings',
			default => 'none',
		},
		'initialised'        => $done,
		'eligible'           => count( $eligible ),
		'indexed'            => count( $indexed ),
		'published_eligible' => count( $public ),
		'published_indexed'  => count( array_intersect( $public, $indexed ) ),
		'coverage_percent'   => $eligible ? round( 100 * ( count( $eligible ) - count( $missing ) ) / count( $eligible ), 2 ) : null,
		'missing'            => count( $missing ),
		'extra'              => count( $extra ),
		'missing_sample'     => array_slice( $missing, 0, 20 ),
		'extra_sample'       => array_slice( $extra, 0, 20 ),
		'entries'            => (int) $stats['entries'],
		'distinct_terms'     => (int) $stats['vocabulary'],
		'stale_counts'       => $stale,
		'recorded_documents' => (int) get_option( 'relevanssi_doc_count' ),
		'recorded_entries'   => (int) get_option( 'relevanssi_terms_count' ),
		'expensive_options'  => array_keys(
			array_filter(
				array(
					'all_custom_fields'   => 'all' === $fields,
					'shortcode_expansion' => 'on' === $settings['expand_shortcodes'],
					'query_logging'       => 'on' === $settings['log_queries'],
					'partial_matching'    => 'always' === $settings['fuzzy'],
				)
			)
		),
		'index_bytes'        => isset( $bytes[ $table ] ) ? (int) $bytes[ $table ] : null,
		'log_bytes'          => isset( $bytes[ $table . '_log' ] ) ? (int) $bytes[ $table . '_log' ] : null,
		'posts_bytes'        => isset( $bytes[ $storage->posts ] ) ? (int) $bytes[ $storage->posts ] : null,
		'settings'           => $settings,
	);
	return compact( 'report', 'state', 'eligible', 'indexed', 'missing', 'fields', 'revision' );
}

/** Only enable the reviewed Standard implementation and the current local table. */
function snapshot(): array {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$plugins = get_plugins();
	$file    = 'relevanssi/relevanssi.php';
	$premium = 'relevanssi-premium/relevanssi.php';
	if ( is_plugin_active( $premium ) || ( ! isset( $plugins[ $file ] ) && isset( $plugins[ $premium ] ) ) ) {
		$file = $premium;
	}
	$base = array(
		'current_site_url' => Connector\current_identity()['home'],
		'bound_site_url'   => Connector\bound_site(),
		'native_endpoint'  => Connector\connection_details()['generatepress_mcp'],
		'installed'        => isset( $plugins[ $file ] ),
		'active'           => is_plugin_active( $file ),
		'version'          => $plugins[ $file ]['Version'] ?? null,
		'minimum_version'  => REVIEWED_STANDARD[0],
		'edition'          => isset( $plugins[ $file ] ) ? ( $premium === $file ? 'premium' : 'standard' ) : null,
	);
	if ( ! $base['active'] ) {
		return array( 'report' => $base + array( 'health' => 'inactive' ) );
	}
	if ( ( function_exists( 'relevanssi_log_debug' ) && relevanssi_log_debug() ) || $file === $premium || ! in_array( $base['version'], REVIEWED_STANDARD, true ) || is_multisite() || function_exists( 'relevanssi_premium_indexing' ) ) {
		return array( 'report' => $base + array( 'health' => 'unsupported' ) );
	}
	$previous = $GLOBALS['wpdb']->suppress_errors();
	try {
		return inspect( $base, $GLOBALS['wpdb'] );
	} catch ( \Throwable $exception ) {
		return array( 'report' => $base + array( 'health' => 'fault' ) );
	} finally {
		$GLOBALS['wpdb']->suppress_errors( $previous );
	}
}

/**
 * Query the engine directly, bypassing excerpt rendering, logging and lazy count writes.
 *
 * @param array $input Optional plain query and expected public ID.
 */
function read( $input = array() ): array|\WP_Error {
	if ( ! permitted() ) {
		return failure( 'A bound administrator connection is required.' );
	}
	$data   = snapshot();
	$report = $data['report'];
	if ( ! isset( $input['query'], $data['indexed'] ) ) {
		return $report;
	}
	$text = trim( $input['query'] );
	if ( '' === $text || strlen( $text ) > 128 ) {
		return failure( 'Use a short non-empty public search phrase.' );
	}
	$count = static fn() => max( 1, $report['indexed'] );
	add_filter( 'pre_option_relevanssi_doc_count', $count );
	try {
		$search = new \WP_Query();
		$search->parse_query(
			array(
				's'           => $text,
				'fields'      => 'ids',
				'post_status' => 'publish',
			)
		);
		$start  = microtime( true );
		$result = relevanssi_search( relevanssi_compile_search_args( $search, $text ) );
		$ids    = array();
		foreach ( $result['hits'] as $hit ) {
			$post = get_post( $hit );
			if ( $post && is_post_publicly_viewable( $post ) && ! $post->post_password ) {
				$ids[] = $post->ID;
			}
		}
		$report['probe'] = array(
			'milliseconds'   => round( ( microtime( true ) - $start ) * 1000, 2 ),
			'public_hits'    => count( $ids ),
			'first_ids'      => array_slice( $ids, 0, 10 ),
			'expected_found' => isset( $input['expected_id'] ) ? in_array( $input['expected_id'], $ids, true ) : null,
		);
		return $report;
	} catch ( \Throwable $exception ) {
		return failure( 'Search probe unavailable.' );
	} finally {
		remove_filter( 'pre_option_relevanssi_doc_count', $count );
	}
}
