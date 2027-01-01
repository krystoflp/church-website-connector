<?php
/**
 * Post Expiry schedules and projected category membership.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\PostExpiry;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\ReviewActions as A;
use ChurchWebsiteConnector\RestTools as R;

defined( 'ABSPATH' ) || exit;

/**
 * Store bounded evidence for later reconciliation.
 *
 * @param int    $id Post ID.
 * @param string $result Recorded outcome.
 * @param array  $event Saved or proposed schedule.
 */
function record( int $id, string $result, array $event ): void {
	$actual = categories( $id );
	R\append_audit(
		HISTORY,
		array(
			'id'                => $id,
			'wording'           => $event['wording'] ?? wording( $event ),
			'actual_names'      => names( $actual ),
			'result'            => $result,
			'action'            => $event['action'],
			'time'              => gmdate( 'c' ),
			'due'               => $event['local'],
			'schedule_id'       => key_of( $event ),
			'revision'          => $event['revision'] ?? 0,
			'zone'              => $event['zone'],
			'adds'              => terms( $event, 'add' ),
			'removes'           => terms( $event, 'remove' ),
			'remaining_adds'    => array_values( array_diff( terms( $event, 'add' ), $actual ) ),
			'remaining_removes' => array_values( array_intersect( terms( $event, 'remove' ), $actual ) ),
			'actual'            => $actual,
			'publication'       => get_post_status( $id ),
			'reason'            => $event['reason'] ?? '',
		)
	);
}

/**
 * Compare the selected row only. Other schedules must survive recovery.
 *
 * @param int       $id Post ID.
 * @param string    $key Schedule identifier.
 * @param array     $old Previous state.
 * @param array     $after Requested state.
 * @param int|false $time Previous trigger.
 */
function restore( int $id, string $key, array $old, array $after, int|false $time ): bool {
	$current = schedules( $id )[ $key ] ?? array();
	if ( $current !== $old ) {
		if ( $current !== $after ) {
			return false;
		}
		if ( ! $after ) {
			add_post_meta( $id, META, wp_slash( $old ) );
		} elseif ( ! $old ) {
			delete_post_meta( $id, META, wp_slash( $after ) );
		} else {
			update_post_meta( $id, META, wp_slash( $old ), $after );
		}
	}
	if ( ( schedules( $id )[ $key ] ?? array() ) !== $old ) {
		return false;
	}
	$args = trigger( $id, $old ? $old : $after );
	if ( $after ) {
		$new = trigger( $id, $after );
		if ( ( $new !== $args || $after['timestamp'] !== $time ) && wp_get_scheduled_event( EVENT, $new, $after['timestamp'] ) ) {
			if ( ! wp_unschedule_event( $after['timestamp'], EVENT, $new ) ) {
				return false;
			}
		}
	}
	if ( $time && ! wp_next_scheduled( EVENT, $args ) ) {
		wp_schedule_single_event( $time, EVENT, $args );
	}
	return wp_next_scheduled( EVENT, $args ) === $time;
}

/**
 * Apply the reviewed change while holding the post lease.
 *
 * @param int   $id Post ID.
 * @param array $plan Reviewed change.
 */
function commit( int $id, array $plan ): array|\WP_Error {
	$key   = $plan['selected'];
	$items = schedules( $id );
	$old   = $items[ $key ] ?? array();
	if ( cycle( $id ) !== $plan['cycle'] || isset( $items['invalid'] ) || ( $old ? describe( $id, $old ) : array( 'status' => 'off' ) ) !== $plan['before'] || ! permitted( $id ) || ! C\is_bound() || categories( $id ) !== $plan['actual'] || get_post_status( $id ) !== $plan['publication'] ) {
		return A\conflict();
	}
	$after = $plan['after'];
	if ( 'new' === $key ) {
		$key                  = wp_generate_uuid4();
		$after['schedule_id'] = $key;
	}
	// Preserve proof of successful prerequisites when their record is cleared.
	if ( ! $after && 'completed' === $old['status'] ) {
		foreach ( $items as $item ) {
			$updated = release_prerequisite( $item, $old );
			if ( $updated === $item ) {
				continue;
			}
			if ( ! update_post_meta( $id, META, wp_slash( $updated ), $item ) || ( schedules( $id )[ key_of( $item ) ] ?? null ) !== $updated ) {
				return A\conflict( 'Could not preserve a later change. Review the timeline before clearing this record.' );
			}
		}
	}
	$args = trigger( $id, $old ? $old : $after );
	$time = wp_next_scheduled( EVENT, $args );
	$ok   = false !== wp_clear_scheduled_hook( EVENT, $args ) && ! wp_next_scheduled( EVENT, $args );
	if ( $ok && ! $after ) {
		$ok = delete_post_meta( $id, META, wp_slash( $old ) ) && ! isset( schedules( $id )[ $key ] ) && ! wp_get_scheduled_event( EVENT, $args );
	} elseif ( $ok ) {
		$ok = wp_schedule_single_event( $after['timestamp'], EVENT, trigger( $id, $after ) );
		if ( $ok ) {
			if ( ! $old ) {
				add_post_meta( $id, META, wp_slash( $after ) );
			} else {
				update_post_meta( $id, META, wp_slash( $after ), $old );
			}
			$ok = ( schedules( $id )[ $key ] ?? null ) === $after && describe( $id, $after ) === $after && 'publish' === get_post_status( $id );
		}
	}
	if ( ! $ok ) {
		if ( ! restore( $id, $key, $old, $after, $time ) ) {
			record( $id, 'unverified', $after ? $after : $old );
			return A\conflict( 'Schedule recovery incomplete. Inspect the post and its event before retrying.' );
		}
		return A\conflict( 'The change failed. The previous schedule was preserved.' );
	}
	$result = $after ? 'scheduled' : ( in_array( $plan['before']['status'], ACTIVE, true ) ? 'cancelled' : 'cleared' );
	record( $id, $result, $after ? $after : $old );
	return $after ? $after : array( 'removed' => $key ) + status( $id );
}

/**
 * Use the same guarded native withdrawal as editorial edits, with cron authority.
 *
 * @param int   $id      Post ID.
 * @param array $running Claimed event.
 */
function withdraw( int $id, array $running ): bool {
	$state = C\PostTools\snapshot( $id, 'post', true, false );
	if ( is_wp_error( $state ) ) {
		return false;
	}
	$plan      = C\PostTools\plan( 'unpublish', $state, array() );
	$condition = R\related_write_condition( $id, 'post' );
	if ( is_wp_error( $plan ) || '' === $condition || $plan['unpublish_context']['public_url'] !== $running['url'] ) {
		return false;
	}
	$plan['expiry_event'] = $running;
	return ! is_wp_error( C\PostTools\commit( $state['post'], $plan, true, $condition ) );
}

/**
 * Mirror native term hooks, but require a surviving category in the DELETE itself.
 *
 * @param \wpdb $storage Native term and post tables.
 * @param int   $id Post ID.
 * @param int   $term Category ID.
 * @param array $keep Required remaining categories.
 * @param array $running Claimed change.
 */
function remove_guarded( \wpdb $storage, int $id, int $term, array $keep, array $running ): bool {

	$target = get_term_by( 'id', $term, 'category' );
	if ( ! $target || ! $keep ) {
		return false;
	}
	$tt = array( (int) $target->term_taxonomy_id );
	do_action( 'delete_term_relationships', $id, $tt, 'category' );
	clean_post_cache( $id );
	if ( ! same_publication( $id, $running ) || ! permitted( $id ) || 'publish' !== get_post_status( $id ) || ! C\is_bound() || C\current_identity() !== $running['site'] || ( get_current_user_id() !== $running['owner'] ) || ( schedules( $id )[ key_of( $running ) ] ?? null ) !== $running || array_diff( $keep, categories( $id ) ) ) {
		return false;
	}
	// One joined delete prevents a competing removal between the final check and the write.

	$deleted = $storage->query(
		$storage->prepare(
			"DELETE d FROM {$storage->term_relationships} d
 JOIN {$storage->posts} p ON p.ID=d.object_id AND p.post_status='publish' AND p.post_type='post'
 JOIN (SELECT k.object_id FROM {$storage->term_relationships} k
 JOIN {$storage->term_taxonomy} t ON t.term_taxonomy_id=k.term_taxonomy_id AND t.taxonomy='category'
 WHERE k.object_id=%d AND FIND_IN_SET(t.term_id,%s)
 GROUP BY k.object_id HAVING COUNT(DISTINCT t.term_id)=%d FOR UPDATE) survivors ON survivors.object_id=d.object_id
 WHERE d.object_id=%d AND d.term_taxonomy_id=%d",
			$id,
			implode( ',', $keep ),
			count( $keep ),
			$id,
			$tt[0]
		)
	);
	wp_cache_delete( $id, 'category_relationships' );
	wp_cache_set_terms_last_changed();
	if ( 1 !== $deleted ) {
		return false;
	}
	do_action( 'deleted_term_relationships', $id, $tt, 'category' );
	wp_update_term_count( $tt, 'category' );
	return true;
}

/**
 * Verify additions before attempting guarded removals.
 *
 * @param int   $id Post ID.
 * @param array $event Saved or proposed schedule.
 * @param array $effect Expected result.
 */
function change_categories( int $id, array $event, array $effect ): bool {
	global $wpdb;
	foreach ( terms( $event, 'add' ) as $term ) {
		if ( ! same_publication( $id, $event ) || ! permitted( $id ) || 'publish' !== get_post_status( $id ) || ! C\is_bound() || get_current_user_id() !== $event['owner'] ) {
			return false;
		}
		$added = wp_add_object_terms( $id, $term, 'category' );
		if ( is_wp_error( $added ) || ! $added ) {
			return false;
		}
		clean_object_term_cache( $id, 'post' );
		if ( ! in_array( $term, categories( $id ), true ) ) {
			return false;
		}
	}
	foreach ( terms( $event, 'remove' ) as $term ) {
		if ( ! remove_guarded( $wpdb, $id, $term, array_unique( array_merge( terms( $event, 'add' ), $effect['remaining'] ) ), $event ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Carry forward only the URL change observed in a verified transition.
 *
 * @param int    $id Post ID.
 * @param array  $event Saved or proposed schedule.
 * @param string $url Verified address.
 */
function advance_url( int $id, array $event, string $url ): void {
	if ( ! $url || $event['url'] === $url || get_post_field( 'post_name', $id, 'raw' ) !== $event['slug'] || ! str_contains( get_option( 'permalink_structure' ), '%category%' ) ) {
		return;
	}
	foreach ( schedules( $id ) as $later ) {
		if ( 'pending' === $later['status'] && $later['timestamp'] > $event['timestamp'] && $later['url'] === $event['url'] && $later['slug'] === $event['slug'] && $later['site'] === $event['site'] ) {
			update_post_meta( $id, META, wp_slash( array( 'url' => $url ) + $later ), $later );
		}
	}
}

/**
 * Find current listing pages without fetching their full content into memory.
 *
 * @param \wpdb $storage Native posts table.
 */
function listing_ids( \wpdb $storage ): array {
	return $storage->get_col( "SELECT ID FROM {$storage->posts} WHERE post_type='page' AND post_status='publish' AND (post_content LIKE '%<!-- wp:query %' OR post_content LIKE '%<!-- wp:generateblocks/query%' OR post_content LIKE '%<!-- wp:latest-posts%')" );
}

/**
 * Invalidate affected pages and archives even after an interrupted change.
 *
 * @param int   $id Post ID.
 * @param array $event Saved or proposed schedule.
 * @param array $cats Category IDs.
 */
function refresh( int $id, array $event, array $cats ): void {
	if ( function_exists( 'rocket_clean_home' ) ) {
		rocket_clean_home();
	}
	if ( function_exists( 'rocket_clean_files' ) ) {
		$urls = array( $event['url'] );
		if ( 'publish' === get_post_status( $id ) ) {
			$urls[] = get_permalink( $id );
		}
		$blog = (int) get_option( 'page_for_posts' );
		if ( $blog ) {
			$urls[] = get_permalink( $blog );
		}
		// Core and GenerateBlocks query loops can show the post outside its archives.
		global $wpdb;

		$listings = listing_ids( $wpdb );
		foreach ( $listings as $page_id ) {
			$urls[] = get_permalink( (int) $page_id );
		}
		foreach ( array_unique( $cats ) as $term ) {
			foreach ( array_merge( array( $term ), get_ancestors( $term, 'category' ) ) as $parent ) {
				$link = get_category_link( $parent );
				if ( $link ) {
					$urls[] = $link;
				}
			}
		}
		$urls = array_filter( $urls, static fn( $link )=>is_string( $link ) && wp_parse_url( $link, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) && untrailingslashit( (string) wp_parse_url( $link, PHP_URL_PATH ) ) !== untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) );
		if ( $urls ) {
			rocket_clean_files( array_values( array_unique( $urls ) ) );
		}
	}
	if ( function_exists( 'rocket_clean_post' ) ) {
		rocket_clean_post( $id );
	}
}

/**
 * Verify completion separately from the content write.
 *
 * @param int    $id Post ID.
 * @param array  $running Claimed change.
 * @param string $result Recorded outcome.
 * @param string $reason Explanation for the editor.
 */
function finish( int $id, array $running, string $result, string $reason ): void {
	$terminal                 = array(
		'status'      => $result,
		'reason'      => $reason,
		'finished'    => time(),
		'actual'      => categories( $id ),
		'publication' => get_post_status( $id ),
	) + $running;
	$terminal['actual_names'] = names( $terminal['actual'] );
	update_post_meta( $id, META, wp_slash( $terminal ), $running );
	wp_cache_delete( $id, 'post_meta' );
	$stored = schedules( $id )[ key_of( $running ) ] ?? null;
	if ( $stored !== $terminal ) {
		$result             = 'unverified';
		$terminal['status'] = $result;
		$terminal['reason'] = 'Could not verify the saved outcome. Inspect the post before recovery.';
		if ( $stored === $running ) {
			update_post_meta( $id, META, wp_slash( $terminal ), $running );
		}
	}
	record( $id, $result, $terminal );
}

/**
 * Requeue only work that has not been claimed.
 *
 * @param int   $id Post ID.
 * @param array $event Saved or proposed schedule.
 */
function retry( int $id, array $event ): void {
	$args = trigger( $id, $event );
	if ( ! wp_next_scheduled( EVENT, $args ) && ( ! wp_schedule_single_event( time() + 300, EVENT, $args ) || ! wp_get_scheduled_event( EVENT, $args ) ) ) {
		record( $id, 'unscheduled', array( 'reason' => 'Could not queue a retry. Check the scheduler and review a new time.' ) + $event );
	}
}

/**
 * Claim one change and verify the stored result.
 *
 * @param int   $id Post ID.
 * @param array $event Saved or proposed schedule.
 */
function execute_due( int $id, array $event ): void {
	$key = key_of( $event );
	wp_set_current_user( $event['owner'] );
	$problem = dependency_problem( $event, schedules( $id ) );
	$effect  = $problem ? A\conflict( $problem ) : outcome( $id, $event );
	$running = array(
		'status'     => 'running',
		'claimed_at' => time(),
	) + $event;
	if ( ! update_post_meta( $id, META, wp_slash( $running ), $event ) ) {
		if ( ( schedules( $id )[ $key ] ?? null ) === $event ) {
			retry( $id, $event );
		}
		return;
	}
	$result       = 'failed';
	$reason       = 'Check the saved post and scheduling permissions.';
	$started      = false;
	$verified_url = '';
	try {
		if ( is_wp_error( $effect ) ) {
			$result = $problem ? 'suspended' : 'failed';
			$reason = $effect->get_error_message();
			return;
		}
		if ( ! same_publication( $id, $event ) || ! C\is_bound() || C\current_identity() !== $event['site'] || wp_timezone_string() !== $event['zone'] || $effect['url'] !== $event['url'] || get_post_field( 'post_name', $id, 'raw' ) !== $event['slug'] ) {
			$reason = 'The website, address or time zone changed. Review the post before rescheduling.';
			return;
		}
		if ( ( schedules( $id )[ $key ] ?? null ) !== $running || outcome( $id, $event ) !== $effect ) {
			return;
		}
		$started = true;
		$ok      = 'unpublish' === $event['action'] ? withdraw( $id, $running ) : change_categories( $id, $running, $effect );
		clean_post_cache( $id );
		if ( $ok && get_post_status( $id ) === $effect['result'] && categories( $id ) === $effect['remaining'] ) {
			$result = 'completed';
			$reason = '';
			if ( 'publish' === $effect['result'] ) {
				$verified_url = (string) get_permalink( $id );
			}
		}
	} catch ( \Throwable ) {
		$reason = 'A callback interrupted the change. Check the saved post.';
	} finally {
		if ( $started && ! is_wp_error( $effect ) ) {
			try {
				clean_post_cache( $id );
				$actual = categories( $id );
				if ( 'completed' !== $result && ( $actual !== $effect['categories'] || 'publish' !== get_post_status( $id ) ) ) {
					$result = $actual === $effect['remaining'] && get_post_status( $id ) === $effect['result'] ? 'unverified' : 'partial';
					$reason = 'The post changed during processing. Compare the saved result with the request before clearing this record.';
				}
				refresh( $id, $event, array_merge( $actual, $effect['categories'], $effect['remaining'] ) );
				clean_post_cache( $id );
				if ( 'completed' === $result && ( get_post_status( $id ) !== $effect['result'] || categories( $id ) !== $effect['remaining'] || ( 'publish' === $effect['result'] && ( ! same_publication( $id, $event ) || ! $verified_url || get_permalink( $id ) !== $verified_url ) ) ) ) {
					$result = 'unverified';
					$reason = 'The post changed during the final checks. Verify its status, address and categories before continuing.';
				}
			} catch ( \Throwable ) {
				$result = 'unverified';
				$reason = 'Verification or cache refresh was interrupted. Check the post and public listings.';
			}
		}
		finish( $id, $running, $result, $reason );
		if ( $verified_url && 'completed' === $result && 'completed' === ( schedules( $id )[ $key ]['status'] ?? null ) ) {
			advance_url( $id, $event, $verified_url );
		}
	}
}

/**
 * A live callback may wake earlier due changes, never a replacement callback.
 *
 * @param int    $id Post ID.
 * @param string $key Schedule identifier.
 * @param int    $revision Schedule revision.
 */
function run( int $id, string $key = 'legacy', int $revision = 0 ): void {
	$lock     = R\lock_item( 'post', $id );
	$previous = get_current_user_id();
	try {
		clean_post_cache( $id );
		$event = schedules( $id )[ $key ] ?? null;
		if ( ! $event || 'pending' !== $event['status'] || ! same_publication( $id, $event ) || $event['timestamp'] > time() || ( 'legacy' !== $key && $event['revision'] !== $revision ) ) {
			return;
		}
		if ( is_wp_error( $lock ) ) {
			retry( $id, $event );
			return;
		}
		foreach ( array_keys( schedules( $id ) ) as $candidate ) {
			$next = schedules( $id )[ $candidate ] ?? null;
			if ( ! $next || 'pending' !== $next['status'] || ! same_publication( $id, $next ) || $next['timestamp'] > $event['timestamp'] ) {
				continue;
			}
			execute_due( $id, $next );
			$saved = schedules( $id )[ $candidate ] ?? null;
			if ( ! $saved || 'pending' === $saved['status'] ) {
				if ( $candidate !== $key ) {
					retry( $id, $event );
				}
				break;
			}
			wp_clear_scheduled_hook( EVENT, trigger( $id, $next ) );
		}
	} finally {
		wp_set_current_user( $previous );
		if ( ! is_wp_error( $lock ) ) {
			R\conditional_delete( $lock[0], $lock[1] );
		}
	}
}
add_action( EVENT, __NAMESPACE__ . '\\run', 10, 3 );

/**
 * Require fresh approval after the post leaves publication.
 *
 * @param string   $destination New publication status.
 * @param string   $old Previous state.
 * @param \WP_Post $post Affected post.
 */
function suspend( string $destination, string $old, \WP_Post $post ): void {
	if ( 'post' !== $post->post_type || 'publish' !== $old || 'publish' === $destination ) {
		return;
	}
	// Invalidate even reviews that have not yet created a schedule.
	$marker = wp_generate_uuid4();
	update_post_meta( $post->ID, PUBLICATION, $marker );
	if ( get_post_meta( $post->ID, PUBLICATION, true ) !== $marker ) {
		// Keep the invalidation independent of failed post metadata writes.
		update_option( PUBLICATION . '_' . $post->ID, $marker, false );
	}
	foreach ( schedules( $post->ID ) as $event ) {
		if ( 'pending' !== $event['status'] ) {
			continue;
		}
		$paused = array(
			'status' => 'suspended',
			'reason' => 'This post left publication. Review the change after republication.',
		) + $event;
		$args   = trigger( $post->ID, $event );
		update_post_meta( $post->ID, META, wp_slash( $paused ), $event );
		wp_clear_scheduled_hook( EVENT, $args );
		$saved = schedules( $post->ID )[ key_of( $event ) ] ?? null;
		$ok    = $paused === $saved && ! wp_next_scheduled( EVENT, $args );
		if ( ! $ok ) {
			$paused['reason'] = 'Suspension could not be verified. Inspect the trigger and review the post after republication.';
		}
		record( $post->ID, $ok ? 'suspended' : 'unverified', $paused );
	}
}
add_action( 'transition_post_status', __NAMESPACE__ . '\\suspend', 10, 3 );

add_action(
	'deleted_post',
	static function ( $id, $post ) {
		if ( 'post' === $post->post_type ) {
			delete_option( PUBLICATION . '_' . $id );
		}
	},
	10,
	2
);
