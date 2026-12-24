<?php
/**
 * Reviewed publication of a linked Yoast working draft.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\YoastRepublish;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\DuplicatePost as Yoast;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;
use Yoast\WP\Duplicate_Post\Permissions_Helper;
use Yoast\WP\Duplicate_Post\Post_Duplicator;

defined( 'ABSPATH' ) || exit;

const JOB               = 'church_connector_yoast_job_';
const PREVIEW           = 'church_connector_yoast_review_';
const DUE               = 'church_connector_yoast_republish';
const EXPIRE            = 'church_connector_expire_yoast_review';
const MANAGED           = '_cwc_yoast_working_original';
const META              = array(
	'_thumbnail_id'                      => 'Featured image',
	'_wp_page_template'                  => 'Page template',
	'_generate-sidebar-layout-meta'      => 'GeneratePress sidebar layout',
	'_generate-footer-widget-meta'       => 'GeneratePress footer widgets',
	'_generate-disable-headline'         => 'GeneratePress title display',
	'_generate-full-width-content'       => 'GeneratePress content container',
	'_yoast_wpseo_title'                 => 'SEO title',
	'_yoast_wpseo_metadesc'              => 'SEO description',
	'_yoast_wpseo_focuskw'               => 'SEO focus keyphrase',
	'_yoast_wpseo_canonical'             => 'SEO canonical URL',
	'_yoast_wpseo_meta-robots-noindex'   => 'SEO indexing',
	'_yoast_wpseo_meta-robots-nofollow'  => 'SEO link following',
	'_yoast_wpseo_opengraph-title'       => 'SEO social title',
	'_yoast_wpseo_opengraph-description' => 'SEO social description',
);
const COLUMNS           = array(
	'post_title'     => 'Title',
	'post_content'   => 'Body',
	'post_excerpt'   => 'Excerpt',
	'menu_order'     => 'Menu order',
	'comment_status' => 'Comments',
	'ping_status'    => 'Pingbacks',
);
const PROTECTED_COLUMNS = array(
	'post_name'     => 'slug',
	'post_parent'   => 'parent',
	'post_status'   => 'visibility',
	'post_date'     => 'publication date',
	'post_date_gmt' => 'publication time',
	'post_author'   => 'author',
	'post_password' => 'password',
);

/**
 * Run native editorial writes with locks and read-back in one transaction.
 *
 * @param array         $ids Posts whose records and associated fields must be locked.
 * @param callable      $operation Native writes and their verification.
 * @param callable|null $on_commit Disarm any pending file rollback immediately on commit.
 */
function atomic( array $ids, callable $operation, ?callable $on_commit = null ) {
	global $wpdb;
	$failure = Yoast\error( 'storage', 'WordPress could not protect the complete operation. Read the saved item before retrying.', 503 );
	$tables  = array( $wpdb->posts, $wpdb->postmeta, $wpdb->options, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->comments, $wpdb->commentmeta );
	if ( ! $wpdb instanceof \WP_SQLite_DB ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check every table written by the native operations before opening a transaction.
		$engines = $wpdb->get_results( 'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()', OBJECT_K );
		foreach ( $tables as $table ) {
			if ( ! in_array( $engines[ $table ]->ENGINE ?? '', array( 'InnoDB', 'XtraDB' ), true ) ) {
				return $failure;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Refuse to commit another caller's open transaction.
		if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) ) {
			return $failure;
		}
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Native writes must succeed or roll back together.
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return $failure;
	}
	$committed = false;
	$touched   = array();
	$track     = static function ( $id ) use ( &$touched ) {
		$touched[] = (int) $id;
	};
	add_action( 'clean_post_cache', $track );
	add_action( 'wp_insert_post', $track );
	try {
		$ids = array_unique( array_map( 'intval', $ids ) );
		sort( $ids );
		foreach ( $ids as $id ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the actual saved rows and gaps, then invalidate request caches.
			$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $id ) );
			if ( $wpdb->last_error || (int) $locked !== $id
				|| ! RestTools\related_read_succeeded( $wpdb->get_col( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE post_id = %d FOR UPDATE', $wpdb->postmeta, $id ) ) )
				|| ! RestTools\related_read_succeeded( $wpdb->get_col( $wpdb->prepare( 'SELECT term_taxonomy_id FROM %i WHERE object_id = %d FOR UPDATE', $wpdb->term_relationships, $id ) ) ) ) {
				return $failure;
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			clear_read_caches( $id );
		}
		$result = $operation();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Make the verified native writes durable.
		$committed = false !== $wpdb->query( 'COMMIT' );
		if ( $committed && null !== $on_commit ) {
			$on_commit();
		}
		return $committed ? $result : $failure;
	} catch ( \Throwable $exception ) {
		return $exception instanceof \RuntimeException && str_starts_with( $exception->getMessage(), 'Attached files' )
			? Yoast\error( 'physical_copy', $exception->getMessage() )
			: $failure;
	} finally {
		if ( ! $committed ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Roll back a rejected native write.
			$wpdb->query( 'ROLLBACK' );
			foreach ( $ids as $id ) {
				wp_cache_delete( JOB . $id, 'options' );
			}
		}
		remove_action( 'clean_post_cache', $track );
		remove_action( 'wp_insert_post', $track );
		foreach ( array_unique( array_merge( $ids, $touched ) ) as $id ) {
			clear_read_caches( $id );
		}
		if ( $touched ) {
			// A receipt-only retry has no changed posts or terms to invalidate site-wide.
			wp_cache_delete( 'last_changed', 'posts' );
			wp_cache_delete( 'last_changed', 'terms' );
		}
		if ( ! $committed ) {
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'cron', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
	}
}

/**
 * Discard cached state before a locked or visitor read-back.
 *
 * @param int $id WordPress post ID.
 */
function clear_read_caches( int $id ): void {
	wp_cache_delete( $id, 'posts' );
	wp_cache_delete( $id, 'post_meta' );
	// Avoid dispatching editorial hooks after the final read-back or commit.
	foreach ( get_taxonomies() as $taxonomy ) {
		wp_cache_delete( $id, $taxonomy . '_relationships' );
	}
}

/**
 * Read the authoritative job or check for conflicting links inside the same transaction.
 *
 * @param int $id Original post.
 * @param int $copy Optional native copy for the reverse reference check.
 */
function workflow_value( int $id, int $copy = 0 ): ?string {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Never trust cached ownership or uncommitted receipts.
	return $wpdb->get_var(
		$wpdb->prepare(
			"SELECT CASE WHEN %d = 0 THEN
				(SELECT option_value FROM %i WHERE option_name = %s)
			ELSE EXISTS (
				SELECT 1 FROM %i WHERE
				(meta_key = '_dp_has_rewrite_republish_copy' AND meta_value = %d AND post_id <> %d)
				OR (meta_key = '_dp_original' AND meta_value = %d AND post_id <> %d
				AND post_id IN (SELECT post_id FROM %i WHERE meta_key = '_dp_is_rewrite_republish_copy'))
			) END",
			$copy,
			$wpdb->options,
			JOB . $id,
			$wpdb->postmeta,
			$copy,
			$id,
			$id,
			$copy,
			$wpdb->postmeta
		)
	);
}

/**
 * Read the current job only if it belongs to this verified website.
 *
 * @param int $id Original WordPress post ID.
 */
function job( int $id ): ?array {
	$record = maybe_unserialize( workflow_value( $id ) );
	return is_array( $record ) && RestTools\preview_site_matches( $record ) ? $record : null;
}

/**
 * Persist the current draft or publication receipt with its site binding.
 *
 * @param int   $id Original WordPress post ID.
 * @param array $record Current local workflow state.
 */
function save_job( int $id, array $record ): bool {
	$stored = $record + array(
		'site'      => Connector\current_identity(),
		'site_hash' => Connector\identity_fingerprint( Connector\current_identity() ),
	);
	update_option( JOB . $id, $stored, false );
	return job( $id ) === $stored;
}

/**
 * Check that the live target is a published, unprotected original.
 *
 * @param mixed $id Original WordPress post ID.
 */
function original( $id ) {
	$post = Yoast\post( $id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( 'publish' !== $post->post_status || $post->post_password || ( new Permissions_Helper() )->is_rewrite_and_republish_copy( $post ) ) {
		return Yoast\error( 'original', 'Choose the published original of a public, unprotected post or page.' );
	}
	return $post;
}

/**
 * Validate the native relationship and its Connector baseline before review.
 *
 * @param int  $id Original WordPress post ID.
 * @param bool $discard_existing Only for approved unmanaged discard.
 */
function pair( int $id, bool $discard_existing = false ) {
	$original = original( $id );
	if ( is_wp_error( $original ) ) {
		return $original;
	}
	$record  = job( $id );
	$copy_id = (int) ( new Permissions_Helper() )->get_rewrite_and_republish_copy_id( $original );
	$draft   = $copy_id ? Yoast\post( $copy_id ) : null;
	if ( is_wp_error( $draft ) ) {
		return $draft;
	}
	if ( ! $draft ) {
		return Yoast\error( 'working_draft', 'No linked working draft was found. Check Yoast copy status before starting a new rewrite.' );
	}
	if ( $discard_existing || ! $record ) {
		$check = discard_candidate( $original, $draft );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		if ( ! $discard_existing ) {
			return Yoast\error( 'unmanaged', 'This linked draft has no Connector baseline. Starting again cannot create one. Review both copies and use discard_existing only if authorised to discard.' );
		}
		return array( $original, $draft, $check );
	}
	if ( ( $record['copy_id'] ?? null ) !== $copy_id || 'draft' !== $draft->post_status || $draft->post_password
		|| ! in_array( $record['state'] ?? null, array( 'draft', 'scheduled', 'paused' ), true )
		|| ! is_array( $record['live_base'] ?? null ) || ! is_array( $record['draft_base'] ?? null )
		|| $draft->post_type !== $original->post_type || (int) get_post_meta( $copy_id, MANAGED, true ) !== $id
		|| (int) get_post_meta( $copy_id, '_dp_original', true ) !== $id || ! ( new Permissions_Helper() )->is_rewrite_and_republish_copy( $draft ) ) {
		return Yoast\error( 'working_draft', 'The rewrite record or relationship is inconsistent. Stop and inspect both copies and the schedule in Yoast.' );
	}
	return array( $original, $draft, $record );
}

/**
 * Inspect the requested IDs without staging, adopting or following a different copy.
 *
 * @param mixed $input Site, original and expected draft.
 */
function diagnose_discard( $input ) {
	$allowed = Yoast\authorize( $input, array( 'id', 'draft_id' ) );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$id   = $input['id'] ?? null;
	$copy = $input['draft_id'] ?? null;
	if ( ! is_int( $id ) || ! is_int( $copy ) || min( $id, $copy ) < 1 || $id === $copy ) {
		return Yoast\error( 'input', 'Supply distinct positive original and draft IDs.', 400 );
	}
	$original = Yoast\post( $id );
	$draft    = Yoast\post( $copy );
	if ( is_wp_error( $original ) || is_wp_error( $draft ) ) {
		return Yoast\error( 'forbidden', 'Both items must be accessible and eligible for editing.', 403 );
	}
	$checks = discard_checks( $original, $draft );
	return array(
		'state'       => array_diff( array_column( $checks, 'status' ), array( 'passed' ) ) ? 'refused' : 'clear',
		'checks'      => $checks,
		'next_step'   => 'Keep both copies intact. Only a separately authorised preview can start a discard.',
		'apply_ready' => false,
	);
}

/**
 * Shared with preview and locked apply. Never return raw evidence.
 *
 * @param \WP_Post $original Published post.
 * @param \WP_Post $draft Expected copy.
 */
function discard_checks( \WP_Post $original, \WP_Post $draft ): array {
	global $wpdb;
	$id     = $original->ID;
	$copy   = $draft->ID;
	$checks = array();
	$check  = static function ( string $role, string $code, ?bool $passed, string $step ) use ( &$checks ) {
		$checks[] = array(
			'role'      => $role,
			'code'      => $code,
			'status'    => null === $passed ? 'unevaluated' : ( $passed ? 'passed' : 'failed' ),
			'next_step' => $passed ? '' : $step,
		);
	};
	$review = 'Verify both IDs and the native rewrite relationship in Yoast. Do not restart or edit metadata.';
	$helper = new Permissions_Helper();
	$check( 'original', 'published', 'publish' === $original->post_status, $review );
	$check( 'original', 'original_role', ! $helper->is_rewrite_and_republish_copy( $original ), $review );
	$check( 'original', 'expected_copy', (int) $helper->get_rewrite_and_republish_copy_id( $original ) === $copy, $review );
	$check( 'draft', 'draft_status', 'draft' === $draft->post_status, $review );
	$check( 'pair', 'matching_type', $original->post_type === $draft->post_type, $review );
	$check( 'original', 'copy_link', array( (string) $copy ) === get_post_meta( $id, '_dp_has_rewrite_republish_copy', false ), $review );
	$check( 'draft', 'original_link', array( (string) $id ) === get_post_meta( $copy, '_dp_original', false ), $review );
	$check( 'draft', 'rewrite_marker', array( '1' ) === get_post_meta( $copy, '_dp_is_rewrite_republish_copy', false ), $review );
	$check( 'draft', 'no_original_marker', ! metadata_exists( 'post', $copy, '_dp_has_rewrite_republish_copy' ), $review );
	$check( 'original', 'no_copy_marker', ! metadata_exists( 'post', $id, '_dp_is_rewrite_republish_copy' ), $review );
	$events = array();
	foreach ( _get_cron_array() as $hooks ) {
		foreach ( $hooks[ DUE ] ?? array() as $event ) {
			$events[] = (int) ( $event['args'][0] ?? 0 );
		}
	}
	foreach ( array(
		'original' => $original,
		'draft'    => $draft,
	) as $role => $post ) {
		$job     = RestTools\option_bytes( JOB . $post->ID );
		$editing = Connector\MigrationEditor\editing_conflicts( $post );
		$check( $role, 'unprotected', ! $post->post_password, 'Leave password protection intact and review eligibility.' );
		$check( $role, 'job_readable', false !== $job, 'Stop and investigate unavailable job evidence.' );
		$check( $role, 'no_stored_job', false === $job ? null : null === $job, 'Check Connector job history before proceeding.' );
		$check( $role, 'no_managed_marker', ! metadata_exists( 'post', $post->ID, MANAGED ), 'Review the managed rewrite workflow.' );
		$check( $role, 'no_editor_lock', ! $editing['locked'], 'Wait for the other editor to finish.' );
		$check( $role, 'no_newer_autosave', ! $editing['newer_autosave'], 'Review unsaved work with the editor.' );
		$check( $role, 'no_wordpress_event', ! wp_next_scheduled( 'publish_future_post', array( $post->ID ) ), 'Review the WordPress publication schedule.' );
		$check( $role, 'no_connector_event', ! in_array( $post->ID, $events, true ), 'Review the Connector rewrite schedule.' );
	}
	$other = workflow_value( $id, $copy );
	$known = ! $wpdb->last_error && in_array( $other, array( '0', '1' ), true );
	$check( 'pair', 'links_readable', $known, 'Stop and investigate unavailable relationship evidence.' );
	$check( 'pair', 'no_conflicting_links', $known ? '0' === $other : null, $review );
	$check( 'draft', 'recoverable_trash', (bool) EMPTY_TRASH_DAYS, 'Keep the draft until recoverable Trash is available.' );
	$check( 'draft', 'delete_permission', current_user_can( 'delete_post', $copy ), 'Ask an authorised administrator to review the draft.' );
	return $checks;
}

/**
 * Prove an exact native pair without assuming any historical baseline.
 *
 * @param \WP_Post $original Published post.
 * @param \WP_Post $draft Working copy.
 */
function discard_candidate( \WP_Post $original, \WP_Post $draft ): array|\WP_Error {
	$copy = $draft->ID;
	foreach ( discard_checks( $original, $draft ) as $check ) {
		if ( 'passed' === $check['status'] ) {
			continue;
		}
		if ( in_array( $check['code'], array( 'recoverable_trash', 'delete_permission' ), true ) ) {
			return Yoast\error( 'trash_unavailable', 'Recoverable Trash and permission to trash this draft are required. Leave both copies intact.', 403 );
		}
		return Yoast\error( 'relationship', 'The rewrite is scheduled, locked, already managed or inconsistent. Use diagnose-yoast-discard with both expected IDs. Do not restart.' );
	}
	return array(
		'site'      => Connector\current_identity(),
		'site_hash' => Connector\identity_fingerprint( Connector\current_identity() ),
		'state'     => 'unmanaged',
		'copy_id'   => $copy,
		'current'   => fingerprint( array( $original->to_array(), $draft->to_array(), get_permalink( $original ) ) ),
	);
}

/**
 * Hash typed WordPress values to compare them without storing content twice.
 *
 * @param mixed $value Value in its stored representation.
 */
function fingerprint( $value ): string {
	return hash( 'sha256', serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Preserve the stored WordPress value types; this hash is never decoded.
}

/** Reuse the Connector's known SEO fields when the corresponding plugin is available. */
function metadata_fields(): array {
	$fields = META;
	foreach ( array( 'seo-framework', 'rank-math' ) as $provider ) {
		if ( ! Connector\Integrations\status( $provider )['compatible'] ) {
			continue;
		}
		$map = 'seo-framework' === $provider ? Connector\Integrations\Seo\tsf_map() : Connector\Integrations\Seo\rank_map();
		foreach ( $map as $name => $key ) {
			$fields[ $key ] = array( $provider, 'SEO ' . str_replace( '_', ' ', $name ) );
		}
	}
	return $fields;
}

/**
 * Capture supported values and hashes of protected or unsupported fields.
 *
 * @param \WP_Post $post Verified editable original or working draft.
 */
function snapshot( \WP_Post $post ) {
	$fields = array();
	foreach ( COLUMNS as $key => $label ) {
		$fields[ $key ] = $post->$key;
	}
	$metadata_fields = metadata_fields();
	foreach ( array_keys( $metadata_fields ) as $key ) {
		$fields[ $key ] = get_post_meta( $post->ID, $key, false );
	}
	$taxonomies = get_object_taxonomies( $post, 'objects' );
	foreach ( $taxonomies as $key => $taxonomy ) {
		$terms = wp_get_object_terms(
			$post->ID,
			$key,
			array(
				'fields'        => 'ids',
				'cache_results' => false,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		sort( $terms, SORT_NUMERIC );
		$fields[ 'tax:' . $key ] = $terms;
	}
	$other = array();
	foreach ( PROTECTED_COLUMNS as $key => $label ) {
		$other[ 'post:' . $label ] = fingerprint( $post->$key );
	}
	$volatile = array( MANAGED, '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme', '_wp_trash_meta_status', '_wp_trash_meta_time' );
	foreach ( get_post_meta( $post->ID ) as $key => $values ) {
		if ( ! isset( $metadata_fields[ $key ] ) && ! in_array( $key, $volatile, true ) && ! str_starts_with( $key, '_dp_' ) ) {
			$other[ 'meta:' . $key ] = fingerprint( $values );
		}
	}
	ksort( $fields );
	ksort( $other );
	return array(
		'fields' => $fields,
		'hashes' => array_map( __NAMESPACE__ . '\fingerprint', $fields ) + $other,
	);
}

/**
 * Create or resume a private native rewrite and capture its initial comparison.
 *
 * @param mixed $input Bound-site request and original post ID.
 */
function start( $input ) {
	$allowed = Yoast\authorize( $input, array( 'id' ) );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$original = original( $input['id'] ?? null );
	if ( is_wp_error( $original ) ) {
		return $original;
	}
	$id = $original->ID;
	return atomic(
		array( $id ),
		static function () use ( $id ) {
			$original = original( $id );
			if ( is_wp_error( $original ) ) {
				return $original;
			}
			$source = Yoast\post( $id, true );
			if ( is_wp_error( $source ) ) {
				return $source;
			}
			$helper   = new Permissions_Helper();
			$existing = (int) $helper->get_rewrite_and_republish_copy_id( $original );
			if ( $existing ) {
				$draft = get_post( $existing );
				if ( $draft && 'trash' !== $draft->post_status ) {
					$pair = pair( $id );
					return is_wp_error( $pair ) ? $pair : array(
						'original' => Yoast\describe( $original ),
						'draft'    => Yoast\describe( $pair[1] ),
						'resumed'  => true,
					);
				}
				delete_post_meta( $id, '_dp_has_rewrite_republish_copy', $existing );
			}
			$baseline = snapshot( $original );
			if ( is_wp_error( $baseline ) ) {
				return $baseline;
			}
			$copy_id = ( new Post_Duplicator() )->create_duplicate_for_rewrite_and_republish( $original );
			if ( is_wp_error( $copy_id ) ) {
				return $copy_id;
			}
			$draft = Yoast\post( $copy_id );
			if ( is_wp_error( $draft ) || 'draft' !== $draft->post_status || (int) get_post_meta( $draft->ID, '_dp_original', true ) !== $id
				|| (int) get_post_meta( $id, '_dp_has_rewrite_republish_copy', true ) !== $draft->ID
				|| ! add_post_meta( $draft->ID, MANAGED, $id, true ) ) {
				return Yoast\error( 'draft_verification', 'WordPress could not create a verifiable private Yoast rewrite.', 503 );
			}
			$draft_base = snapshot( $draft );
			$live       = snapshot( get_post( $id ) );
			if ( is_wp_error( $draft_base ) || is_wp_error( $live ) || $live['hashes'] !== $baseline['hashes']
				|| ! save_job(
					$id,
					array(
						'state'      => 'draft',
						'copy_id'    => $draft->ID,
						'live_base'  => $baseline['hashes'],
						'draft_base' => $draft_base['hashes'],
					)
				) ) {
				return Yoast\error( 'draft_baseline', 'The original changed or the rewrite baseline could not be kept.', 503 );
			}
			return array(
				'original' => Yoast\describe( $original ),
				'draft'    => Yoast\describe( $draft ),
				'resumed'  => false,
			);
		}
	);
}

/**
 * Name the reviewed metadata, term or core field for the editorial preview.
 *
 * @param string $key Stored field or taxonomy identifier.
 */
function label( string $key ): string {
	if ( str_starts_with( $key, 'tax:' ) ) {
		return get_taxonomy( substr( $key, 4 ) )->label ?? substr( $key, 4 );
	}
	$field = metadata_fields()[ $key ] ?? $key;
	return COLUMNS[ $key ] ?? ( is_array( $field ) ? $field[1] : $field );
}

/**
 * Check that the current account can apply this saved draft value.
 *
 * @param string   $key Supported field or taxonomy.
 * @param mixed    $value Saved draft value.
 * @param \WP_Post $original Published destination.
 */
function change_allowed( string $key, $value, \WP_Post $original ): bool {
	if ( str_starts_with( $key, 'tax:' ) ) {
		$taxonomy = get_taxonomy( substr( $key, 4 ) );
		return $taxonomy && $taxonomy->show_in_rest && current_user_can( $taxonomy->cap->assign_terms );
	}
	if ( isset( COLUMNS[ $key ] ) ) {
		return true;
	}
	$field = metadata_fields()[ $key ] ?? null;
	if ( null === $field || ! is_array( $value ) || count( $value ) > 1 || ( $value && ! is_string( $value[0] ) ) ) {
		return false;
	}
	if ( is_array( $field ) && true !== Connector\Integrations\Seo\permission(
		array(
			'provider' => $field[0],
			'kind'     => 'post',
			'id'       => $original->ID,
		)
	) ) {
		return false;
	}
	$value = $value[0] ?? '';
	if ( '_thumbnail_id' === $key && '' !== $value ) {
		return ctype_digit( $value ) && wp_attachment_is_image( (int) $value ) && current_user_can( 'read_post', (int) $value );
	}
	if ( '_wp_page_template' === $key && ! in_array( $value, array( '', 'default' ), true ) ) {
		return array_key_exists( $value, wp_get_theme()->get_page_templates( $original ) );
	}
	return strlen( $value ) <= 5000;
}

/**
 * Compare original and draft against both baselines and identify conflicts.
 *
 * @param array  $pair Original, working draft and their baseline.
 * @param string $action The proposed editorial operation.
 * @param int    $when Scheduled UNIX timestamp or zero for an immediate operation.
 */
function plan( array $pair, string $action, int $when ) {
	list( $original, $draft, $record ) = $pair;
	$publishing                        = in_array( $action, array( 'publish', 'schedule' ), true );
	if ( $publishing && ! PostTools\can_publish_type( $original->post_type ) ) {
		return Yoast\error( 'forbidden', 'The signed-in user cannot publish this post type.', 403 );
	}
	if ( 'discard' === $action && ! current_user_can( 'delete_post', $draft->ID ) ) {
		return Yoast\error( 'forbidden', 'The signed-in user cannot trash this draft.', 403 );
	}
	if ( 'discard' === $action && ! EMPTY_TRASH_DAYS ) {
		return Yoast\error( 'trash_disabled', 'WordPress Trash is disabled. The working draft is still linked and can be edited or republished.' );
	}
	if ( 'cancel' === $action && ! in_array( $record['state'], array( 'scheduled', 'paused' ), true ) ) {
		return Yoast\error( 'schedule', 'This rewrite has no pending schedule.' );
	}
	$live = snapshot( $original );
	$work = snapshot( $draft );
	if ( is_wp_error( $live ) || is_wp_error( $work ) ) {
		return Yoast\error( 'storage', 'WordPress could not read the current rewrite fields.', 503 );
	}
	$url        = get_permalink( $original );
	$changes    = array();
	$comparison = array();
	$conflicts  = array();
	$omitted    = array();
	foreach ( array_keys( $work['hashes'] + ( $record['draft_base'] ?? array() ) ) as $key ) {
		if ( ! $publishing || ( $work['hashes'][ $key ] ?? null ) === ( $record['draft_base'][ $key ] ?? null ) ) {
			continue;
		}
		if ( ! array_key_exists( $key, $work['fields'] ) || ! change_allowed( $key, $work['fields'][ $key ], $original ) ) {
			$omitted[] = label( $key );
			continue;
		}
		if ( ( $live['hashes'][ $key ] ?? null ) === $work['hashes'][ $key ] ) {
			continue;
		}
		$comparison[ $key ] = array(
			'field' => label( $key ),
			'live'  => $live['fields'][ $key ] ?? null,
			'draft' => $work['fields'][ $key ],
		);
		if ( ( $live['hashes'][ $key ] ?? null ) !== ( $record['live_base'][ $key ] ?? null ) ) {
			$conflicts[] = $key;
		}
		$changes[ $key ] = $work['fields'][ $key ];
	}
	$review = array(
		'original'       => Yoast\describe( $original ),
		'draft'          => Yoast\describe( $draft ),
		'action'         => $action,
		'changes'        => $comparison,
		'conflicts'      => $conflicts,
		'omitted_fields' => $omitted,
		'date_utc'       => $when ? gmdate( 'c', $when ) : null,
		'date_local'     => $when ? wp_date( 'Y-m-d H:i:s T', $when ) : null,
	);
	if ( 'discard_existing' === $action ) {
		$review['live_content']  = $original->post_content;
		$review['draft_content'] = $draft->post_content;
	}
	if ( $publishing && ! EMPTY_TRASH_DAYS ) {
		$review['working_copy_after_publish'] = 'WordPress Trash is disabled. The working copy will be kept as an ordinary draft.';
	}
	if ( strlen( (string) wp_json_encode( $review ) ) > 196608 ) {
		return Yoast\error( 'review_size', 'The comparison is too large to review through this tool.', 413 );
	}
	return array(
		'review'    => $review,
		'changes'   => $changes,
		'live'      => $live,
		'url'       => $url,
		'signature' => fingerprint( array( $work['hashes'], $live['hashes'], $review, $record['copy_id'], wp_timezone_string() ) ),
	);
}

/**
 * Retire an expired review without removing a later replacement.
 *
 * @param int    $user WordPress user who staged the review.
 * @param string $hash Hash of the original approval token.
 */
function expire( int $user, string $hash ): void {
	$name  = PREVIEW . $user;
	$value = get_option( $name );
	if ( is_array( $value ) && ( $value['token_hash'] ?? null ) === $hash && time() >= $value['expires'] ) {
		RestTools\conditional_delete( $name, $value );
	}
}

/**
 * Save the exact comparison and return one user-bound approval token.
 *
 * @param array  $pair Original, working draft and their baseline.
 * @param string $action The proposed editorial operation.
 * @param int    $when Scheduled UNIX timestamp or zero.
 */
function stage( array $pair, string $action, int $when ) {
	$plan = plan( $pair, $action, $when );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	if ( in_array( $action, array( 'publish', 'schedule' ), true ) && ! $plan['changes'] ) {
		return $plan['review'] + array( 'no_applicable_changes' => true );
	}
	$saved = RestTools\stage_review(
		array(
			'original'     => $pair[0]->ID,
			'copy_id'      => $pair[1]->ID,
			'action'       => $action,
			'when'         => $when,
			'signature'    => $plan['signature'],
			'job_revision' => fingerprint( $pair[2] ),
		),
		null,
		PREVIEW,
		EXPIRE,
		RestTools\TTL,
		'church_connector_yoast_'
	);
	return is_wp_error( $saved ) ? $saved : $saved + $plan['review'] + array(
		'existing_schedule_utc' => 'scheduled' === $pair[2]['state'] ? gmdate( 'c', $pair[2]['time_utc'] ) : null,
	);
}

/**
 * Stage an immediate or scheduled rewrite review.
 *
 * @param mixed $input Bound-site request and original ID, optionally with a local time.
 */
function preview( $input ) {
	$allowed = Yoast\authorize( $input, array( 'id', 'date_local' ) );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$id   = $input['id'] ?? null;
	$pair = is_int( $id ) ? pair( $id ) : Yoast\error( 'target', 'Supply the original post ID.', 400 );
	if ( is_wp_error( $pair ) ) {
		return $pair;
	}
	$when = 0;
	if ( array_key_exists( 'date_local', $input ) ) {
		$local = PostTools\local_date( $input['date_local'] );
		if ( is_wp_error( $local ) ) {
			return $local;
		}
		$when = $local['timestamp'];
		if ( $when <= time() + 60 || $when > time() + YEAR_IN_SECONDS ) {
			return Yoast\error( 'schedule_time', 'Use a time in the website timezone from one minute to one year ahead.', 400 );
		}
	}
	return stage( $pair, $when ? 'schedule' : 'publish', $when );
}

/**
 * Stage the cancellation of a schedule or the discard of a rewrite.
 *
 * @param mixed $input Bound-site request, original ID and selected action.
 */
function preview_stop( $input ) {
	$allowed = Yoast\authorize( $input, array( 'id', 'action' ) );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$id     = $input['id'] ?? null;
	$action = $input['action'] ?? null;
	if ( ! is_int( $id ) || ! in_array( $action, array( 'cancel', 'discard', 'discard_existing' ), true ) ) {
		return Yoast\error( 'input', 'Supply the original post ID and choose cancel or discard.', 400 );
	}
	$pair = pair( $id, 'discard_existing' === $action );
	return is_wp_error( $pair ) ? $pair : stage( $pair, $action, 0 );
}

/**
 * Release the original’s Yoast link after verification or approved discard.
 *
 * @param int $id Original post ID.
 * @param int $draft Managed working draft ID.
 */
function finish_draft( int $id, int $draft ): bool {
	if ( EMPTY_TRASH_DAYS ) {
		wp_trash_post( $draft );
		clear_read_caches( $draft );
		if ( 'trash' !== get_post_status( $draft ) ) {
			return false;
		}
	}
	delete_post_meta( $id, '_dp_has_rewrite_republish_copy', $draft );
	delete_post_meta( $draft, '_dp_is_rewrite_republish_copy' );
	delete_post_meta( $draft, MANAGED );
	return true;
}

/**
 * Clear the event for the exact approved review being replaced.
 *
 * @param int   $id Original post ID.
 * @param array $previous The job record as read during approval.
 */
function cancel_event( int $id, array $previous ): bool {
	if ( ! in_array( $previous['state'], array( 'scheduled', 'paused' ), true ) || empty( $previous['review_hash'] ) ) {
		return true;
	}
	$args   = array( $id, $previous['review_hash'] );
	$result = wp_clear_scheduled_hook( DUE, $args, true );
	return is_int( $result ) && false === wp_next_scheduled( DUE, $args );
}

/**
 * Write the reviewed fields before closing and verifying the job.
 *
 * @param array $pair Original, working draft and their baseline.
 * @param array $plan Reviewed field changes and expected storage state.
 */
function write_reviewed( array $pair, array $plan ) {
	$id      = $pair[0]->ID;
	$changes = $plan['changes'];
	foreach ( array_diff_key( $changes, COLUMNS ) as $key => $value ) {
		if ( str_starts_with( $key, 'tax:' ) ) {
			$terms = wp_set_object_terms( $id, $value, substr( $key, 4 ) );
			if ( is_wp_error( $terms ) ) {
				return $terms;
			}
			continue;
		}
		if ( $value ) {
			update_post_meta( $id, $key, wp_slash( $value[0] ) );
		} else {
			delete_post_meta( $id, $key );
		}
	}
	// Always run WordPress post update hooks after the approved metadata is available.
	$updated = wp_update_post( wp_slash( array( 'ID' => $id ) + array_intersect_key( $changes, COLUMNS ) ), true );
	if ( $id !== $updated ) {
		return is_wp_error( $updated ) ? $updated : Yoast\error( 'publish', 'WordPress declined the original post update.', 503 );
	}
	return true;
}

/**
 * Close the rewrite and verify the stored job and both posts after all write hooks.
 *
 * @param array      $pair Original, working draft and their baseline.
 * @param array      $plan Expected live fields and public URL.
 * @param array      $record Final job with its approved action.
 * @param array|null $preview Immediate approval to retire in the same transaction.
 */
function complete_job( array $pair, array $plan, array $record, ?array $preview = null ) {
	$id      = $pair[0]->ID;
	$draft   = $pair[1]->ID;
	$changes = $plan['changes'];
	if ( 'published' === $record['state'] ) {
		$result = write_reviewed( $pair, $plan );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$record['result'] = array(
			'verified'       => true,
			'id'             => $id,
			'url'            => $plan['url'],
			'changed_fields' => array_keys( $changes ),
		);
	}
	if ( ! finish_draft( $id, $draft ) ) {
		return Yoast\error( 'cleanup', 'WordPress could not move the working draft to Trash. The rewrite is still linked.', 503 );
	}
	$status                                = EMPTY_TRASH_DAYS ? 'trash' : 'draft';
	$record['result']['draft_disposition'] = EMPTY_TRASH_DAYS ? 'trashed' : 'kept_as_draft';
	if ( ! EMPTY_TRASH_DAYS ) {
		$record['result']['message'] = 'WordPress Trash is disabled. The working copy was kept as an ordinary draft.';
	}
	unset( $record['live_base'], $record['draft_base'] );
	if ( $preview && ! RestTools\retire_preview( $preview, PREVIEW, EXPIRE ) ) {
		return Yoast\error( 'storage', 'The reviewed approval changed before the operation finished.', 503 );
	}
	if ( ! save_job( $id, $record ) ) {
		return Yoast\error( 'storage', 'The operation receipt could not be stored.', 503 );
	}
	wp_cache_delete( JOB . $id, 'options' );
	clear_read_caches( $draft );
	$after_draft = get_post( $draft );
	if ( job( $id ) !== $record || ! $after_draft || $after_draft->post_status !== $status || $after_draft->post_type !== $pair[1]->post_type
		|| ( ! EMPTY_TRASH_DAYS && (int) get_post_meta( $draft, '_dp_original', true ) !== $id )
		|| metadata_exists( 'post', $draft, MANAGED ) || metadata_exists( 'post', $draft, '_dp_is_rewrite_republish_copy' ) ) {
		return Yoast\error( 'verification', 'The saved receipt or final working copy did not match the approved operation.', 503 );
	}
	clear_read_caches( $id );
	$after_post = get_post( $id );
	$after      = $after_post ? snapshot( $after_post ) : null;
	$expected   = array_map( __NAMESPACE__ . '\fingerprint', $changes ) + $plan['live']['hashes'];
	if ( ! is_array( $after ) || get_post_meta( $id, '_dp_has_rewrite_republish_copy', true ) || $after_post->post_type !== $pair[0]->post_type || get_permalink( $after_post ) !== $plan['url'] ) {
		return Yoast\error( 'verification', 'The approved content or public URL could not be verified. WordPress did not commit the rewrite.', 503 );
	}
	// Plugin hooks may maintain their own derived metadata. Verify the supported fields and preserved post columns.
	$verify   = static fn( $key ) => ! str_starts_with( $key, 'meta:' );
	$expected = array_filter( $expected, $verify, ARRAY_FILTER_USE_KEY );
	$actual   = array_filter( $after['hashes'], $verify, ARRAY_FILTER_USE_KEY );
	ksort( $expected );
	ksort( $actual );
	if ( 'discard_existing' === ( $preview['action'] ?? '' ) && ( $after['hashes'] !== $plan['live']['hashes']
		|| metadata_exists( 'post', $id, '_dp_has_rewrite_republish_copy' ) || $after_draft->post_content !== $pair[1]->post_content
		|| 'draft' !== get_post_meta( $draft, '_wp_trash_meta_status', true ) ) ) {
		return Yoast\error( 'verification', 'The original, rewrite link or recoverable copy changed. Discard rolled back.', 503 );
	}
	if ( $expected !== $actual ) {
		return Yoast\error( 'verification', 'A WordPress hook changed a field outside the approved result. The rewrite was rolled back.', 503 );
	}
	return receipt( $id, $record );
}

/**
 * Commit a reviewed operation or return its existing receipt on retry.
 *
 * @param mixed $input Original ID and the signed-in editor’s approval token.
 */
function apply( $input ) {
	$allowed = Yoast\authorize( $input, array( 'id', 'preview_token', 'approved' ) );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$id    = $input['id'] ?? null;
	$token = $input['preview_token'] ?? null;
	if ( ! is_int( $id ) || $id < 1 || true !== ( $input['approved'] ?? null ) || ! is_string( $token ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $token ) ) {
		return Yoast\error( 'approval', 'Supply the original ID, the preview token and approval of that preview.', 400 );
	}
	$owner    = get_current_user_id();
	$hash     = hash( 'sha256', $token );
	$previous = job( $id );
	if ( $previous && ( $previous['owner'] ?? null ) === $owner && ( $previous['review_hash'] ?? null ) === $hash && current_user_can( 'edit_post', $id ) ) {
		return receipt( $id, $previous );
	}
	$saved = get_option( PREVIEW . $owner );
	if ( ! is_array( $saved ) || ( $saved['owner'] ?? null ) !== $owner || ( $saved['original'] ?? null ) !== $id
		|| ! is_string( $saved['token_hash'] ?? null ) || ! hash_equals( $saved['token_hash'], $hash ) || ! RestTools\preview_site_matches( $saved )
		|| ! is_int( $saved['expires'] ?? null ) || time() >= $saved['expires'] || ! is_int( $saved['copy_id'] ?? null ) || $saved['copy_id'] < 1
		|| ! in_array( $saved['action'] ?? null, array( 'schedule', 'cancel', 'discard', 'discard_existing', 'publish' ), true )
		|| ! is_int( $saved['when'] ?? null ) || ( 'schedule' === $saved['action'] ? $saved['when'] < 1 : 0 !== $saved['when'] )
		|| ! RestTools\valid_digest( $saved['signature'] ?? null ) || ! RestTools\valid_digest( $saved['job_revision'] ?? null ) ) {
		return Yoast\error( 'expired', 'The preview is no longer available for this account.', 410 );
	}
	$result = atomic(
		array( $id, $saved['copy_id'] ),
		static function () use ( $id, $saved, $owner, $hash ) {
			global $wpdb;
			$name = PREVIEW . $owner;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the approval while the reviewed data is applied.
			$wpdb->get_var( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, $name ) );
			if ( $wpdb->last_error ) {
				return Yoast\error( 'storage', 'The approved review could not be locked.', 503 );
			}
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( JOB . $id, 'options' );
			$previous = job( $id );
			if ( $previous && ( $previous['owner'] ?? null ) === $owner && ( $previous['review_hash'] ?? null ) === $hash && current_user_can( 'edit_post', $id ) ) {
				return receipt( $id, $previous );
			}
			if ( get_option( PREVIEW . $owner ) !== $saved ) {
				return Yoast\error( 'stale', 'The active review changed before this request ran.' );
			}
			$pair = pair( $id, 'discard_existing' === $saved['action'] );
			if ( is_wp_error( $pair ) ) {
				return $pair;
			}
			$plan = plan( $pair, $saved['action'], $saved['when'] );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			if ( $saved['copy_id'] !== $pair[1]->ID || ! hash_equals( $saved['signature'], $plan['signature'] ) || ! hash_equals( $saved['job_revision'], fingerprint( $pair[2] ) ) ) {
				return Yoast\error( 'stale', 'The draft, live page or publication settings changed after review.' );
			}
			if ( ! cancel_event( $id, $pair[2] ) ) {
				return Yoast\error( 'schedule', 'WordPress could not replace or cancel the previous event.', 503 );
			}
			$record = array_merge(
				$pair[2],
				array(
					'owner'       => $owner,
					'review_hash' => $hash,
					'signature'   => $saved['signature'],
					'time_utc'    => $saved['when'],
					'reason'      => null,
					'result'      => null,
				)
			);
			switch ( $saved['action'] ) {
				case 'schedule':
					$args = array( $id, $hash );
					if ( $saved['when'] <= time() || true !== wp_schedule_single_event( $saved['when'], DUE, $args, true )
						|| wp_next_scheduled( DUE, $args ) !== $saved['when'] ) {
						return Yoast\error( 'schedule', 'WordPress could not schedule this rewrite at the approved time.', 503 );
					}
					$record['state'] = 'scheduled';
					break;
				case 'cancel':
					$record['state'] = 'draft';
					break;
				case 'discard_existing':
				case 'discard':
					$record['state'] = 'discarded';
					return complete_job( $pair, $plan, $record, $saved );
				case 'publish':
					$record['state'] = 'published';
					return complete_job( $pair, $plan, $record, $saved );
			}
			return save_job( $id, $record ) ? receipt( $id, $record ) : Yoast\error( 'storage', 'The operation receipt could not be stored.', 503 );
		}
	);
	if ( ! is_wp_error( $result ) ) {
		if ( in_array( $result['state'], array( 'published', 'discarded' ), true ) ) {
			return $result;
		}
		RestTools\retire_preview( $saved, PREVIEW, EXPIRE );
	} elseif ( 'church_connector_yoast_stale' === $result->get_error_code() ) {
		$pair = pair( $id );
		if ( ! is_wp_error( $pair ) ) {
			return RestTools\refreshed_error( $result, stage( $pair, $saved['action'], $saved['when'] ), $saved, PREVIEW, EXPIRE );
		}
	}
	return $result;
}

/**
 * Return the operation result without exposing the workflow baseline.
 *
 * @param int   $id Original post ID.
 * @param array $record Committed job or draft state.
 */
function receipt( int $id, array $record ): array {
	return array(
		'id'       => $id,
		'state'    => $record['state'],
		'draft_id' => $record['copy_id'],
		'date_utc' => empty( $record['time_utc'] ) ? null : gmdate( 'c', $record['time_utc'] ),
		'reason'   => $record['reason'] ?? null,
	) + ( $record['result'] ?? array() );
}

/**
 * Run the approved update in WordPress cron as the original approving editor.
 *
 * @param int    $id Original post ID.
 * @param string $hash Hash of the approved review token.
 */
function scheduled( int $id, string $hash ): void {
	$record = job( $id );
	if ( 'scheduled' !== ( $record['state'] ?? null ) || ( $record['review_hash'] ?? null ) !== $hash || ! RestTools\valid_digest( $hash )
		|| ! is_int( $record['time_utc'] ?? null ) || $record['time_utc'] < 1 || $record['time_utc'] > time()
		|| ! is_int( $record['owner'] ?? null ) || $record['owner'] < 1 || ! is_int( $record['copy_id'] ?? null ) || $record['copy_id'] < 1 ) {
		return;
	}
	$actor = get_current_user_id();
	try {
		wp_set_current_user( $record['owner'] );
		$result = atomic(
			array( $id, $record['copy_id'] ),
			static function () use ( $id, $record ) {
				wp_cache_delete( JOB . $id, 'options' );
				$current = job( $id );
				if ( null === $current ) {
					return Yoast\error( 'storage', 'WordPress could not verify the scheduled rewrite.', 503 );
				}
				// A replacement job belongs to its own event, even if the approval hash was retained.
				if ( $current !== $record ) {
					return true;
				}
				if ( get_current_user_id() !== $current['owner'] ) {
					return Yoast\error( 'forbidden', 'The approving account is no longer available.', 403 );
				}
				$allowed = Yoast\authorize( array( 'site_url' => Connector\bound_site() ), array() );
				$pair    = is_wp_error( $allowed ) ? $allowed : pair( $id );
				$plan    = is_wp_error( $pair ) ? $pair : plan( $pair, 'schedule', $current['time_utc'] );
				if ( is_wp_error( $plan ) || ! RestTools\valid_digest( $current['signature'] ?? null ) || ! hash_equals( $current['signature'], $plan['signature'] ) ) {
					$current['state']  = 'paused';
					$current['reason'] = is_wp_error( $plan ) ? $plan->get_error_code() : 'review_changed';
					return save_job( $id, $current ) ? true : Yoast\error( 'storage', 'WordPress could not store the paused rewrite.', 503 );
				}
				$current['state'] = 'published';
				return complete_job( $pair, $plan, $current );
			}
		);
		// The WordPress event may already have been consumed. Leave a visible paused job after a failure.
		if ( is_wp_error( $result ) && RestTools\preview_site_matches( $record ) ) {
			$paused           = $record;
			$paused['state']  = 'paused';
			$paused['reason'] = $result->get_error_code();
			RestTools\replace_saved_preview( JOB . $id, $record, $paused );
		}
	} finally {
		wp_set_current_user( $actor );
	}
}

/**
 * Keep a managed working copy private during ordinary WordPress saves.
 *
 * @param array $data The post columns WordPress is preparing to write.
 * @param array $postarr Identifies the item being saved.
 */
function guard_status( array $data, array $postarr ): array {
	$id = (int) ( $postarr['ID'] ?? 0 );
	if ( $id && ! in_array( $data['post_status'], array( 'draft', 'trash' ), true ) && get_post_meta( $id, MANAGED, true ) ) {
		$data['post_status'] = 'draft';
	}
	return $data;
}

/**
 * Give REST clients a clear error for unsupported publication of a working copy.
 *
 * @param mixed            $prepared Post prepared by the native controller.
 * @param \WP_REST_Request $request The active edit request.
 */
function rest_guard( $prepared, \WP_REST_Request $request ) {
	$id = (int) $request->get_param( 'id' );
	if ( $id && isset( $prepared->post_status ) && 'draft' !== $prepared->post_status && get_post_meta( $id, MANAGED, true ) ) {
		return Yoast\error( 'managed_draft', 'Use the Connector’s reviewed Yoast republish operation for this working draft.' );
	}
	return $prepared;
}

add_filter( 'wp_insert_post_data', __NAMESPACE__ . '\guard_status', 0, 2 );
add_filter( 'wp_insert_post_data', __NAMESPACE__ . '\guard_status', PHP_INT_MAX, 2 );
add_action(
	'rest_api_init',
	static function () {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( 'rest_pre_insert_' . $type, __NAMESPACE__ . '\rest_guard', 10, 2 );
		}
	},
	1
);
add_action( EXPIRE, __NAMESPACE__ . '\expire', 10, 2 );
add_action( DUE, __NAMESPACE__ . '\scheduled', 10, 2 );
