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

// The indexing query, table layout and write callbacks are specific to the reviewed series.
const MINIMUM = '4.28.13';
const BEFORE  = '4.29';

/**
 * Allow stable patches of the reviewed Standard series.
 *
 * @param mixed $version Active plugin header.
 */
function supported( mixed $version ): bool {
	return is_string( $version ) && 1 === preg_match( '/^4\.28\.(0|[1-9][0-9]*)$/D', $version )
		&& version_compare( $version, MINIMUM, '>=' ) && version_compare( $version, BEFORE, '<' );
}

// Bind non-public configuration by digest only. Never report exclusion lists or stopwords.
const INDEX_OPTIONS = array(
	'index_author',
	'index_image_files',
	'internal_links',
	'disable_shortcodes',
	'index_synonyms',
	'synonyms',
	'stopwords',
	'punctuation',
	'index_taxonomies',
	'index_terms',
	'respect_exclude',
	'seo_noindex',
	'exclude_posts',
	'excat',
	'extag',
	'cat',
	'class',
	'polylang_all_languages',
	'wpml_only_current',
	'index_fields',
	'index_post_types',
	'index_taxonomies_list',
	'index_comments',
	'index_excerpt',
	'expand_shortcodes',
	'min_word_length',
);

/**
 * Bind all reviewed native indexing options, including language-specific stopwords.
 *
 * @throws \RuntimeException If options cannot be encoded reliably.
 */
function indexing_policy(): string {
	$language = get_option( 'WPLANG' );
	$options  = array( $language ? $language : 'en_US' );
	foreach ( INDEX_OPTIONS as $name ) {
		$value            = get_option( 'relevanssi_' . $name );
		$options[ $name ] = is_scalar( $value ) ? (string) $value : $value;
	}
	$encoded = wp_json_encode( $options );
	if ( false === $encoded ) {
		throw new \RuntimeException();
	}
	return hash( 'sha256', $encoded );
}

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
 * Validate native filter output even when the installed PHPDoc promises a string.
 *
 * @param mixed $value Provider response.
 */
function native_text( mixed $value ): bool {
	return is_string( $value ) && '' !== $value;
}

/**
 * Validate arguments and hits returned by the provider before using them.
 *
 * @param mixed $value Provider response.
 */
function native_list( mixed $value ): bool {
	return is_array( $value );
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
	$statuses    = relevanssi_valid_status_array();
	$restriction = relevanssi_post_type_restriction();
	if ( ! native_text( $statuses ) || ! native_text( $restriction ) ) {
		throw new \RuntimeException();
	}
	$query = relevanssi_generate_indexing_query( $statuses, false, $restriction, ' LIMIT 25001' );
	if ( ! native_text( $query ) || ! preg_match( '/^SELECT post\.ID\s+FROM ' . preg_quote( $storage->posts, '/' ) . ' post\s/', $query ) || ! preg_match( '/ORDER BY post\.ID DESC\s+LIMIT 25001$/D', $query ) || str_contains( $query, ';' ) ) {
		throw new \RuntimeException();
	}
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
	if ( ! isset( $stats['entries'], $stats['vocabulary'] ) || in_array( 0, $eligible, true ) || in_array( 0, $indexed, true ) || ( (int) $stats['entries'] && ! $indexed ) ) {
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
			$revisions[ (int) $row->ID ] = $row->post_modified_gmt . '/' . $row->post_status;
			if ( 'publish' === $row->post_status ) {
				$published[] = (int) $row->ID;
			}
		}
	}
	$revision = hash( 'sha256', (string) wp_json_encode( $revisions ) );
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
	$policy                    = indexing_policy();
	$config                    = hash( 'sha256', (string) wp_json_encode( array( $base['version'], $settings, $policy ) ) );
	$skips                     = array();
	if ( ( $state['config'] ?? null ) === $config ) {
		foreach ( $state['skips'] ?? array() as $id => $skip ) {
			if ( isset( $revisions[ $id ] ) && ( $skip['revision'] ?? null ) === $revisions[ $id ]
				&& in_array( $skip['reason'] ?? null, array( 'no_terms', 'excluded' ), true ) ) {
				$skips[ $id ] = $skip;
			}
		}
	}
	$skips   = array_intersect_key( $skips, array_flip( $missing ) );
	$missing = array_values( array_diff( $missing, array_keys( $skips ) ) );
	$blocked = ! empty( $state['building'] ) && ( $state['building'] !== $config || ! empty( $state['retrying'] ) || $extra );
	$status  = match ( true ) {
		! empty( $state['building'] ) => 'interrupted',
		! $eligible => 'no_candidates',
		! $indexed && ! $missing && $skips => 'no_terms',
		! $indexed => 'empty',
		(bool) $missing || (bool) $extra => 'partial',
		! $done => 'pending',
		$stale => 'stale_counts',
		default => 'complete',
	};
	$report = $base + array(
		'health'             => $status,
		'recommendation'     => match ( $status ) {
			'interrupted' => $blocked ? 'review_rebuild' : ( ! empty( $state['resetting'] ) ? 'rebuild' : 'resume' ),
			'no_terms' => 'review_settings',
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
		'skipped'            => count( $skips ),
		'skipped_sample'     => array_slice(
			array_map(
				static fn( $id, $skip ) => array(
					'id'     => $id,
					'reason' => $skip['reason'],
				),
				array_keys( $skips ),
				$skips
			),
			0,
			20
		),
		'recovery'           => $blocked ? 'Stop. Check pending documents, exclusions and settings. A new reviewed rebuild is required.' : '',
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
	return compact( 'report', 'state', 'eligible', 'indexed', 'missing', 'fields', 'revision', 'revisions', 'policy', 'config', 'skips' );
}

/**
 * Match the native positional calls before invoking any provider code.
 *
 * @param string $name Native callback.
 * @param int    $count Arguments supplied.
 */
function callable_shape( string $name, int $count ): bool {
	if ( ! function_exists( $name ) ) {
		return false;
	}
	$callback = new \ReflectionFunction( $name );
	if ( $callback->getNumberOfRequiredParameters() > $count || $callback->getNumberOfParameters() < $count ) {
		return false;
	}
	foreach ( array_slice( $callback->getParameters(), 0, $count ) as $parameter ) {
		if ( $parameter->isPassedByReference() || $parameter->hasType() ) {
			return false;
		}
	}
	return true;
}

/** Read the active header without relying on the cached inventory after an update. */
function provider(): array {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$premium = 'relevanssi-premium/relevanssi.php';
	$file    = 'relevanssi/relevanssi.php';
	if ( is_plugin_active( $premium ) || ( ! is_file( WP_PLUGIN_DIR . '/' . $file ) && is_file( WP_PLUGIN_DIR . '/' . $premium ) ) ) {
		$file = $premium;
	}
	$path      = WP_PLUGIN_DIR . '/' . $file;
	$installed = is_readable( $path );
	return array(
		'installed'       => $installed,
		'active'          => is_plugin_active( $file ),
		'version'         => $installed ? get_file_data( $path, array( 'version' => 'Version' ) )['version'] : null,
		'minimum_version' => MINIMUM,
		'before_version'  => BEFORE,
		'edition'         => $installed ? ( $premium === $file ? 'premium' : 'standard' ) : null,
	);
}

/**
 * Check required columns without scanning index rows or exposing SQL errors.
 *
 * @param \wpdb $storage Local WordPress connection.
 */
function index_available( \wpdb $storage ): bool {
	global $relevanssi_variables;
	$table = $storage->prefix . 'relevanssi';
	if ( ( $relevanssi_variables['relevanssi_table'] ?? null ) !== $table || has_filter( 'relevanssi_truncate_index' ) ) {
		return false;
	}
	$previous = $storage->suppress_errors();
	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check the live table shape before native writes.
		$result = $storage->query( $storage->prepare( 'SELECT doc, term, term_reverse, content, title, comment, tag, link, author, category, excerpt, taxonomy, customfield, type, taxonomy_detail, customfield_detail, mysqlcolumn, mysqlcolumn_detail FROM %i LIMIT 0', $table ) );
		return false !== $result && ! $storage->last_error;
	} finally {
		$storage->suppress_errors( $previous );
	}
}

/**
 * Shared preflight for settings, authenticated diagnostics and both tools.
 *
 * @param array $base Current installation.
 */
function issue( array $base ): ?array {
	global $relevanssi_variables, $wpdb;
	if ( ! $base['active'] ) {
		return null;
	}
	$reason = '';
	$detail = '';
	try {
		if ( 'standard' !== $base['edition'] || is_multisite() || function_exists( 'relevanssi_premium_indexing' ) ) {
			$reason = 'unsupported_environment';
			$detail = 'Only single-site Standard is supported.';
		} elseif ( ! supported( $base['version'] ) ) {
			$detail = 'The installed release is outside the supported stable patches.';
		} elseif ( ( $relevanssi_variables['plugin_version'] ?? null ) !== $base['version'] ) {
			$reason = 'provider_mismatch';
			$detail = 'The active code and plugin header disagree. Reload after the update.';
		} else {
			$calls = array(
				'relevanssi_generate_indexing_query' => 4,
				'relevanssi_valid_status_array'      => 0,
				'relevanssi_post_type_restriction'   => 0,
				'relevanssi_search'                  => 1,
				'relevanssi_compile_search_args'     => 2,
				'relevanssi_truncate_index'          => 0,
				'relevanssi_get_custom_fields'       => 0,
				'relevanssi_tokenize'                => 2,
				'relevanssi_index_doc'               => 4,
				'relevanssi_update_doc_count'        => 0,
				'relevanssi_log_debug'               => 0,
			);
			foreach ( $calls as $name => $count ) {
				if ( ! callable_shape( $name, $count ) ) {
					$reason = 'incompatible_interface';
					$detail = 'A required native function is missing or incompatible.';
					break;
				}
			}
			if ( ! $reason && relevanssi_log_debug() ) {
				$reason = 'debug_enabled';
				$detail = 'Disable provider debug output before using search management.';
			}
			if ( ! $reason && ! index_available( $wpdb ) ) {
				$reason = 'index_unavailable';
				$detail = 'Check the local index table and reset filters before retrying.';
			}
			if ( ! $reason ) {
				return null;
			}
		}
	} catch ( \Throwable $exception ) {
		$reason = 'provider_fault';
		$detail = 'The provider check failed. Inspect the plugin before retrying.';
	}
	return Connector\FeatureErrors\problem( 'Search management', 'Relevanssi Standard', (string) $base['version'], MINIMUM, BEFORE, $reason, $detail . ' Index changes are blocked. Check visitor search separately.' );
}

/** Only enable the reviewed Standard implementation and the current local table. */
function snapshot(): array {
	$base = provider() + array(
		'current_site_url' => Connector\current_identity()['home'],
		'bound_site_url'   => Connector\bound_site(),
		'native_endpoint'  => Connector\connection_details()['generatepress_mcp'],
	);
	if ( ! $base['active'] ) {
		return array( 'report' => $base + array( 'health' => 'inactive' ) );
	}
	$error = issue( $base );
	if ( $error ) {
		return array(
			'report' => $base + array(
				'health' => 'index_unavailable' === $error['code'] ? 'fault' : 'unsupported',
				'error'  => $error,
			),
		);
	}
	$previous = $GLOBALS['wpdb']->suppress_errors();
	try {
		return inspect( $base, $GLOBALS['wpdb'] );
	} catch ( \Throwable $exception ) {
		return array(
			'report' => $base + array(
				'health' => 'fault',
				'error'  => Connector\FeatureErrors\problem( 'Search management', 'Relevanssi Standard', (string) $base['version'], MINIMUM, BEFORE, 'provider_fault', 'Check the native index tables and provider output. Index changes are blocked. Check visitor search separately.' ),
			),
		);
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
		$start = microtime( true );
		$args  = relevanssi_compile_search_args( $search, $text );
		if ( ! native_list( $args ) || ! $args ) {
			return failure( 'Search probe unavailable.' );
		}
		$result = relevanssi_search( $args );
		if ( ! isset( $result['hits'] ) || ! native_list( $result['hits'] ) ) {
			return failure( 'Search probe unavailable.' );
		}
		$ids = array();
		foreach ( $result['hits'] as $hit ) {
			if ( ! ( $hit instanceof \WP_Post ) && ! ( is_numeric( $hit ) && (int) $hit > 0 ) ) {
				return failure( 'Search probe unavailable.' );
			}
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
