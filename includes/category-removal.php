<?php
/**
 * Owner-bound one-shot removal of a single category relationship.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\RestTools;

use ChurchWebsiteConnector as Connector;

defined( 'ABSPATH' ) || exit;

const CATEGORY_EVENT  = 'church_connector_category_removal';
const CATEGORY_REVIEW = 'church_connector_category_review_';
const CATEGORY_EXPIRY = 'church_connector_category_expiry';

/**
 * Snapshot the post and every assigned category.
 *
 * @param int $id Post ID.
 * @param int $category Term to remove.
 * @param int $at UTC timestamp.
 */
function category_plan( int $id, int $category, int $at ): array|\WP_Error {
	$item     = read_item( 'post', $id );
	$taxonomy = get_taxonomy( 'category' );
	if ( is_wp_error( $item ) || 'publish' !== $item['status'] || ! $taxonomy || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'assign_term', $category ) || ! current_user_can( 'publish_posts' ) ) {
		return error( 'permission', 'Choose a published post you may edit, publish and categorise.', 403 );
	}
	$categories = $item['fields']['categories'] ?? array();
	if ( count( $categories ) < 2 || ! in_array( $category, $categories, true ) ) {
		return error( 'category', 'Remove one assigned category and retain at least one other category.' );
	}
	$terms = array();
	foreach ( $categories as $term_id ) {
		$term = get_term( $term_id, 'category' );
		if ( ! $term instanceof \WP_Term ) {
			return error( 'category', 'A category is unavailable.', 409 );
		}
		$terms[ $term_id ] = array(
			'id'     => $term_id,
			'name'   => $term->name,
			'slug'   => $term->slug,
			'parent' => $term->parent,
		);
	}
	$remove = $terms[ $category ];
	unset( $terms[ $category ] );
	$post = get_post( $id );
	return array(
		'id'         => $id,
		'title'      => $item['fields']['title'],
		'state_hash' => $item['state_hash'],
		'remove'     => $remove,
		'retain'     => array_values( $terms ),
		'at'         => $at,
		'local'      => wp_date( DATE_ATOM, $at ),
		'timezone'   => wp_timezone_string(),
		'dates'      => array( $post->post_date, $post->post_date_gmt ),
		'status'     => 'publish',
	);
}

/**
 * Review and manage a single pending event per post.
 *
 * @param array $input Bound request.
 */
function category_removal( $input ): array|\WP_Error {
	$ok = check_input( $input, array( 'site_url', 'operation', 'id', 'category_id', 'at', 'preview_token', 'approved', 'schedule_id' ) );
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	$id = $input['id'] ?? 0;
	if ( ! is_int( $id ) || $id < 1 || ! current_user_can( 'edit_post', $id ) ) {
		return error( 'permission', 'Choose a post you can edit.', 403 );
	}
	$name   = CATEGORY_EVENT . '_' . $id;
	$job    = get_option( $name );
	$op     = $input['operation'] ?? '';
	$viewer = get_current_user_id();
	if ( 'status' === $op || 'cancel' === $op ) {
		if ( ! is_array( $job ) || ! preview_site_matches( $job ) || ( $viewer !== $job['owner'] && ! current_user_can( 'manage_options' ) ) ) {
			return error( 'schedule', 'No accessible schedule for this post.', 404 );
		}
		if ( 'cancel' === $op ) {
			if ( 'scheduled' !== $job['result'] || true !== ( $input['approved'] ?? false ) || ( $input['schedule_id'] ?? '' ) !== $job['schedule_id'] || ! replace_saved_preview( $name, $job, array( 'result' => 'cancelled' ) + $job ) ) {
				return error( 'schedule', 'Check the schedule ID, approval and current status before cancelling.', 409 );
			}
			wp_clear_scheduled_hook( CATEGORY_EVENT, array( $id, $job['schedule_id'] ) );
			$job['result'] = 'cancelled';
		}
		return array_intersect_key( $job, array_flip( array( 'schedule_id', 'plan', 'result', 'verification' ) ) );
	}
	if ( is_array( $job ) && in_array( $job['result'], array( 'scheduled', 'running' ), true ) ) {
		return error( 'schedule', 'Inspect the existing schedule first.', 409 );
	}
	if ( 'preview' === $op ) {
		$at       = $input['at'] ?? 0;
		$category = $input['category_id'] ?? 0;
		if ( ! is_int( $at ) || $at <= time() || ! is_int( $category ) || $category < 1 ) {
			return error( 'schedule', 'Supply a category ID and future Unix timestamp.' );
		}
		$plan = category_plan( $id, $category, $at );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$preview = stage_review(
			array(
				'plan'       => $plan,
				'changes'    => array( 'remove' => $category ),
				'state_hash' => $plan['state_hash'],
			),
			null,
			CATEGORY_REVIEW,
			CATEGORY_EXPIRY,
			TTL,
			'category'
		);
		return is_wp_error( $preview ) ? $preview : $preview + array( 'plan' => $plan );
	}
	$saved = get_option( CATEGORY_REVIEW . $viewer );
	$token = $input['preview_token'] ?? '';
	if ( 'apply' !== $op || true !== ( $input['approved'] ?? false ) || ! is_string( $token ) || ! valid_review( $saved, $token ) || ! preview_site_matches( $saved ) || $saved['expires'] <= time() || $saved['plan']['at'] <= time() || category_plan( $id, $saved['changes']['remove'], $saved['plan']['at'] ) !== $saved['plan'] || ! retire_preview( $saved, CATEGORY_REVIEW, CATEGORY_EXPIRY ) ) {
		return error( 'schedule', 'Review the current post and approve a fresh schedule.', 409 );
	}
	$key = wp_generate_uuid4();
	unset( $saved['token_hash'], $saved['expires'] );
	$next = array(
		'schedule_id' => $key,
		'result'      => 'scheduled',
	) + $saved;
	if ( ! ( is_array( $job ) ? replace_saved_preview( $name, $job, $next ) : add_option( $name, $next, '', false ) ) ) {
		return error( 'schedule', 'The schedule changed. Check status.', 409 );
	}
	if ( ! wp_schedule_single_event( $saved['plan']['at'], CATEGORY_EVENT, array( $id, $key ) ) ) {
		replace_saved_preview( $name, $next, array( 'result' => 'failed' ) + $next );
		return error( 'schedule', 'WordPress could not schedule this removal.', 503 );
	}
	return array(
		'schedule_id' => $key,
		'result'      => 'scheduled',
		'plan'        => $next['plan'],
	);
}

/**
 * Claim the exact reviewed event before touching the relationship.
 *
 * @param int    $id Post ID.
 * @param string $key Unique event ID.
 */
function run_category_removal( int $id, string $key ): void {
	$name = CATEGORY_EVENT . '_' . $id;
	$job  = get_option( $name );
	if ( ! is_array( $job ) || 'scheduled' !== $job['result'] || $key !== $job['schedule_id'] || time() < $job['plan']['at'] ) {
		return;
	}
	$running = array( 'result' => 'running' ) + $job;
	if ( ! replace_saved_preview( $name, $job, $running ) ) {
		return;
	}
	$previous     = get_current_user_id();
	$result       = 'blocked';
	$verification = array( 'public_listings' => 'unverified' );
	$lock         = null;
	try {
		wp_set_current_user( $job['owner'] );
		if ( ! preview_site_matches( $job ) || true !== permission() || get_current_user_id() !== $job['owner'] ) {
			return;
		}
		$lock     = lock_item( 'post', $id );
		$plan     = $job['plan'];
		$category = $plan['remove']['id'];
		if ( is_wp_error( $lock ) || category_plan( $id, $category, $plan['at'] ) !== $plan ) {
			return;
		}
		$result = 'inspect';
		if ( true !== wp_remove_object_terms( $id, array( $category ), 'category' ) ) {
			return;
		}
		clean_post_cache( $id );
		$after    = get_post( $id );
		$actual   = wp_get_post_categories( $id );
		$expected = array_column( $plan['retain'], 'id' );
		sort( $expected );
		if ( ! is_array( $actual ) || ! $after ) {
			return;
		}
		sort( $actual );
		if ( $expected !== $actual || 'publish' !== $after->post_status || array( $after->post_date, $after->post_date_gmt ) !== $plan['dates'] ) {
			return;
		}
		$result = 'removed';
		foreach ( array_merge( array( $category ), $expected ) as $term ) {
			$verification['category_posts'][ $term ] = get_posts(
				array(
					'category__in' => array( $term ),
					'fields'       => 'ids',
					'numberposts'  => 10,
					'post_status'  => 'publish',
				)
			);
		}
		foreach ( array( get_permalink( $id ), get_category_link( $category ) ) as $url ) {
			$verification['cache_cleared'][] = is_string( $url ) && ! is_wp_error(
				Connector\PageCache\clear(
					array(
						'site_url' => Connector\bound_site(),
						'url'      => $url,
					)
				)
			);
		}
	} catch ( \Throwable ) {
		$result = 'inspect';
	} finally {
		if ( is_array( $lock ) ) {
			conditional_delete( $lock[0], $lock[1] );
		}
		wp_set_current_user( $previous );
		replace_saved_preview( $name, $running, compact( 'result', 'verification' ) + $running );
	}
}

add_action( CATEGORY_EVENT, __NAMESPACE__ . '\run_category_removal', 10, 2 );
add_action(
	CATEGORY_EXPIRY,
	static function ( $owner, $hash ) {
		$name  = CATEGORY_REVIEW . $owner;
		$saved = get_option( $name );
		if ( is_array( $saved ) && $saved['token_hash'] === $hash && $saved['expires'] <= time() ) {
			conditional_delete( $name, $saved );
		}
	},
	10,
	2
);
