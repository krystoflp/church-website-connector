<?php
/**
 * Serial previewed Relevanssi batches. No background worker.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Search;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * Derive the scope again inside the site lock. Exclude volatile size estimates.
 *
 * @param array $input Requested action.
 * @param array $data Fresh inspection.
 */
function plan( array $input, array $data ): array|\WP_Error {
	$report   = $data['report'];
	$action   = $input['action'];
	$ids      = $input['ids'] ?? array();
	$building = ! empty( $data['state']['building'] );
	if ( empty( $data['eligible'] ) || $report['bound_site_url'] !== $input['site_url'] || ! in_array( $action, ACTIONS, true ) ) {
		return failure( 'Check binding, provider support and eligible documents first.' );
	}
	if ( 'selected' === $action ) {
		if ( ! is_array( $ids ) || ! $ids || array_filter( $ids, static fn( $id ) => ! is_int( $id ) || $id < 1 ) || count( $ids ) > BATCH || array_diff( $ids, $data['eligible'] ) || count( array_unique( $ids ) ) !== count( $ids ) ) {
			return failure( 'Select one to ten distinct eligible document IDs.' );
		}
	} elseif ( $ids ) {
		return failure( 'IDs apply only to selected indexing.' );
	}
	if ( ( $building && ! in_array( $action, array( 'resume', 'rebuild' ), true ) )
		|| ( 'resume' === $action && ! $building )
		|| ( 'initial' === $action && $report['initialised'] )
		|| ( 'missing' === $action && ! $data['missing'] ) ) {
		return failure( 'Action does not match the current index. Check health and review the recommendation.' );
	}
	$config = $data['config'];
	if ( 'resume' === $action && 'review_rebuild' === $report['recommendation'] ) {
		return failure( $report['recovery'] );
	}
	if ( 'resume' === $action && ( ! empty( $data['state']['resetting'] ) || $config !== $data['state']['building'] ) ) {
		return failure( 'Index settings changed. Review a fresh full rebuild.' );
	}
	$reset   = in_array( $action, array( 'initial', 'rebuild' ), true );
	$targets = match ( $action ) {
		'counts' => array(),
		'selected' => $ids,
		'initial', 'rebuild' => $data['eligible'],
		default => $data['missing'],
	};
	if ( 'resume' === $action ) {
		$targets = array_values( array_unique( array_merge( array_intersect( $data['state']['pending'] ?? array(), $data['eligible'] ), $targets ) ) );
	}
	$review = array(
		'site_url'     => $report['bound_site_url'],
		'action'       => $action,
		'total'        => count( $targets ),
		'batch_ids'    => array_slice( $targets, 0, BATCH ),
		'clears_index' => $reset,
		'warning'      => $reset ? 'Clears the existing index. Search may be incomplete until all batches finish.' : '',
	);
	unset( $report['index_bytes'], $report['posts_bytes'], $report['log_bytes'] );
	$data['report'] = $report;
	$time           = $input['expires'] ?? time() + 600;
	$payload        = wp_json_encode( array( get_current_user_id(), $time, $review, $data ) );
	if ( false === $payload ) {
		return failure( 'Cannot verify index scope.' );
	}
	$plan = $review + array(
		'expires'       => $time,
		'preview'       => hash_hmac( 'sha256', $payload, wp_salt() ),
		'configuration' => $config,
	);
	if ( isset( $input['preview'] ) ) {
		$plan['policy']    = $data['policy'];
		$plan['skips']     = $reset ? array() : $data['skips'];
		$plan['revisions'] = array_intersect_key( $data['revisions'], array_flip( $plan['batch_ids'] ) );
		$plan['retrying']  = 'resume' === $action && ! empty( $data['state']['pending'] );
		$plan['protect']   = $reset && $report['indexed'];
	}
	return $plan;
}

/**
 * Do not erase a working index without evidence of usable first-batch content.
 * Only run after approval. Decline ambiguous batches instead of running shortcodes.
 *
 * @param array $ids Reviewed first batch.
 */
function viable_start( array $ids ): bool {
	foreach ( $ids as $id ) {
		$post = get_post( $id );
		if ( $post && ! apply_filters( 'relevanssi_do_not_index', false, $id, clone $post )
			&& relevanssi_tokenize( $post->post_title . ' ' . wp_strip_all_tags( substr( $post->post_content, 0, 8192 ) ), true ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Observe the native result before external adjustments and verify exclusions.
 *
 * @param int   $id Reviewed document.
 * @param mixed $fields Validated custom fields.
 */
function index_one( int $id, mixed $fields ): string {
	global $wpdb;
	$native   = null;
	$denied   = false;
	$capture  = static function ( $count, $document ) use ( &$native, $id ) {
		if ( $document === $id ) {
			$native = $count;
		}
		return $count;
	};
	$excluded = static function ( $skip, $document ) use ( &$denied, $id ) {
		if ( (int) $document === $id ) {
			$denied = true === $skip || ( is_string( $skip ) && '' !== $skip );
		}
		return $skip;
	};
	add_filter( 'relevanssi_after_index_doc_n', $capture, PHP_INT_MIN, 2 );
	add_filter( 'relevanssi_do_not_index', $excluded, PHP_INT_MAX, 2 );
	try {
		$result = relevanssi_index_doc( $id, true, $fields, true );
		if ( $wpdb->last_error ) {
			return 'fault';
		}
		return match ( true ) {
			$denied && 'donotindex' === $result => 'excluded',
			$denied || ! is_int( $result ) || $result !== $native || $result < 0 => 'fault',
			0 === $result => 'no_terms',
			default => 'indexed',
		};
	} finally {
		remove_filter( 'relevanssi_after_index_doc_n', $capture, PHP_INT_MIN );
		remove_filter( 'relevanssi_do_not_index', $excluded, PHP_INT_MAX );
	}
}

/**
 * Write one bounded batch, invalidating the previous approval before native changes.
 *
 * @param array $plan Reviewed scope.
 */
function apply_batch( array $plan ): array|\WP_Error {
	global $wpdb;
	$resources = Resources\snapshot();
	foreach ( array( 'server', 'opcache', 'request' ) as $group ) {
		if ( 'critical' === $resources[ $group ]['health'] ) {
			return failure( 'Critical resource pressure. Defer indexing.' );
		}
	}
	$fields = relevanssi_get_custom_fields();
	if ( ! in_array( $fields, array( false, 'visible', 'all' ), true ) && ( ! is_array( $fields ) || array_filter( $fields, static fn( $field ) => ! is_string( $field ) ) ) ) {
		return failure( 'Unexpected indexing settings. Check health before continuing.' );
	}
	if ( $plan['protect'] && ! viable_start( $plan['batch_ids'] ) ) {
		return failure( 'No usable first-batch text confirmed. Existing index preserved. Inspect exclusions, stopwords and document content.' );
	}
	if ( indexing_policy() !== $plan['policy'] ) {
		return failure( 'Indexing configuration changed. Review again.' );
	}
	$action     = $plan['action'];
	$building   = $plan['clears_index'] || 'resume' === $action;
	$checkpoint = array(
		'generation' => wp_generate_uuid4(),
		'config'     => $plan['configuration'],
		'skips'      => $plan['skips'],
		'retrying'   => $plan['retrying'],
		'resetting'  => $plan['clears_index'],
		'pending'    => $building ? $plan['batch_ids'] : array(),
		'building'   => $building ? $plan['configuration'] : '',
	);
	if ( ! update_option( STATE, $checkpoint, false ) ) {
		return failure( 'Could not reserve this batch.' );
	}
	if ( $plan['clears_index'] ) {
		if ( has_filter( 'relevanssi_truncate_index' ) || false === relevanssi_truncate_index() || 0 !== ( snapshot()['report']['indexed'] ?? null ) ) {
			return failure( 'Reset failed. Inspect the index before a new rebuild.' );
		}
		update_option( 'relevanssi_indexed', '' );
		$checkpoint['resetting'] = false;
		if ( 'done' === get_option( 'relevanssi_indexed' ) || ! update_option( STATE, $checkpoint, false ) ) {
			return failure( 'Reset unverified. Inspect and review a fresh rebuild.' );
		}
	}
	$expected = array();
	$skipped  = array();
	foreach ( $plan['batch_ids'] as $id ) {
		$outcome = index_one( $id, $fields );
		if ( 'fault' === $outcome ) {
			return failure( 'Unverified provider result. Inspect health before previewing another batch.' );
		}
		unset( $checkpoint['skips'][ $id ] );
		if ( 'indexed' === $outcome ) {
			$expected[] = $id;
		} else {
			$skipped[ $id ]             = $outcome;
			$checkpoint['skips'][ $id ] = array(
				'reason'   => $outcome,
				'revision' => $plan['revisions'][ $id ],
			);
		}
	}
	$after = snapshot();
	if ( ! isset( $after['indexed'] ) || $after['config'] !== $plan['configuration']
		|| array_diff_assoc( $plan['revisions'], $after['revisions'] )
		|| array_diff( $expected, $after['indexed'] ) || array_intersect( array_keys( $skipped ), $after['indexed'] ) ) {
		return failure( 'Unverified document coverage. Inspect health before continuing.' );
	}
	if ( $building || $checkpoint['skips'] !== $plan['skips'] ) {
		$checkpoint['pending']  = array();
		$checkpoint['retrying'] = false;
		$after['missing']       = array_diff( $after['missing'], array_keys( $skipped ) );
		if ( $building && ! $after['missing'] && ! $after['report']['extra'] ) {
			update_option( 'relevanssi_indexed', 'done' );
			if ( 'done' !== get_option( 'relevanssi_indexed' ) ) {
				return failure( 'Cannot verify completion. Inspect before continuing.' );
			}
			$checkpoint['building'] = '';
		}
		if ( ! update_option( STATE, $checkpoint, false ) ) {
			return failure( 'Could not verify progress. Inspect before continuing.' );
		}
	}
	relevanssi_update_doc_count();
	update_option( 'relevanssi_terms_count', $after['report']['entries'], false );
	$fresh = snapshot()['report'];
	if ( ! isset( $fresh['indexed'] ) || $fresh['stale_counts'] || $fresh['indexed'] !== $after['report']['indexed'] || $fresh['entries'] !== $after['report']['entries'] ) {
		return failure( 'Unverified counts. Inspect health before continuing.' );
	}
	return array(
		'batch_verified'    => true,
		'processed'         => count( $plan['batch_ids'] ),
		'skipped_documents' => $skipped,
		'remaining'         => $fresh['missing'] ?? null,
		'unverified_ids'    => array(),
		'report'            => $fresh,
	);
}

/**
 * A connection-scoped database lock survives native TRUNCATE implicit commits.
 *
 * @param array $input Validated management request.
 */
function manage( array $input ): array|\WP_Error {
	global $wpdb;
	if ( ! isset( $input['site_url'], $input['action'] ) || ! permitted() || ! current_user_can( 'edit_others_posts' ) || ! current_user_can( 'edit_others_pages' ) ) {
		return failure( 'A bound administrator with editorial access is required.' );
	}
	$apply = isset( $input['preview'] );
	if ( ( $apply && ( ! is_string( $input['preview'] ) || ! is_int( $input['expires'] ?? null ) ) ) || isset( $input['expires'] ) !== $apply || ( true === ( $input['confirm'] ?? false ) ) !== $apply ) {
		return failure( 'Supply the exact preview, expiry and confirmation together.' );
	}
	return locked_batch( $wpdb, $input, $apply );
}

/**
 * Use one storage connection for reservation and release, including error paths.
 *
 * @param \wpdb $storage Current WordPress database.
 * @param array $input Requested batch.
 * @param bool  $apply Whether to consume the reviewed preview.
 */
function locked_batch( \wpdb $storage, array $input, bool $apply ): array|\WP_Error {
	$key = 'cwc_search_' . md5( (string) $storage->get_var( 'SELECT DATABASE()' ) . '|' . $storage->prefix );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Connection lock, never cache.
	if ( '1' !== (string) $storage->get_var( $storage->prepare( 'SELECT GET_LOCK(%s,0)', $key ) ) ) {
		return failure( 'Index lock unavailable. Wait and inspect again.' );
	}
	try {
		$plan = plan( $input, snapshot() );
		if ( ! $apply || is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( $plan['expires'] <= time() || $plan['expires'] > time() + 600 || ! hash_equals( $plan['preview'], $input['preview'] ) ) {
			return failure( 'Stale approval. Inspect and preview again.' );
		}
		if ( ! permitted() || ! current_user_can( 'edit_others_posts' ) || ! current_user_can( 'edit_others_pages' ) || Connector\bound_site() !== $plan['site_url'] ) {
			return failure( 'Access or binding changed. Review again.' );
		}
		return apply_batch( $plan );
	} catch ( \Throwable $exception ) {
		return failure( 'Index operation interrupted. Check health before further action.' );
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the same connection lock.
		$storage->get_var( $storage->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	}
}

/** Keep diagnostics and writes separately discoverable. */
function register(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! \ChurchWebsiteConnector\is_bound() ) {
		return;
	}
	$id    = array(
		'type'    => 'integer',
		'minimum' => 1,
	);
	$read  = array(
		'query'       => array(
			'type'      => 'string',
			'maxLength' => 128,
		),
		'expected_id' => $id,
	);
	$write = array(
		'site_url' => array( 'type' => 'string' ),
		'action'   => array(
			'type' => 'string',
			'enum' => ACTIONS,
		),
		'ids'      => array(
			'type'     => 'array',
			'items'    => $id,
			'minItems' => 1,
			'maxItems' => BATCH,
		),
		'preview'  => array( 'type' => 'string' ),
		'expires'  => $id,
		'confirm'  => array( 'type' => 'boolean' ),
	);
	foreach ( array(
		'get-search-health'   => $read,
		'manage-search-index' => $write,
	) as $name => $properties ) {
		$change = 'manage-search-index' === $name;
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
		if ( $change ) {
			$schema['required'] = array( 'site_url', 'action' );
		}
		wp_register_ability(
			'church-connector/' . $name,
			array(
				'label'               => $change ? 'Manage search index' : 'Check search health',
				'description'         => $change ? 'Preview a Relevanssi batch. Initial and rebuild clear the index. Apply only with explicit approval, identical inputs, preview, expires and confirm=true. Preview resume for each further full-build batch.' : 'Read Relevanssi settings, coverage and size. Optional query tests public IDs without reading visitor logs.',
				'category'            => 'church-connector',
				'input_schema'        => $schema,
				'permission_callback' => __NAMESPACE__ . '\\permitted',
				'execute_callback'    => __NAMESPACE__ . ( $change ? '\\manage' : '\\read' ),
				'meta'                => array(
					'show_in_rest' => false,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => ! $change,
						'destructive' => $change,
					),
				),
			)
		);
	}
}
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register' );
