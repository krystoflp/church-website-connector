<?php
/**
 * One optional scheduled editorial action per post.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\PostExpiry;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\ReviewActions as A;
use ChurchWebsiteConnector\RestTools as R;
defined( 'ABSPATH' ) || exit;
const EVENT   = 'church_connector_expire_post';
const META    = '_cwc_post_expiry';
const HISTORY = 'cwc_expiry_history';
const ACTIONS = array( 'unpublish', 'replace', 'remove', 'add', 'cancel' );

/**
 * Distinguish an overdue event from an absent cron entry.
 *
 * @param int $id WordPress target ID.
 */
function status( int $id ): array {
	$record = get_post_meta( $id, META, true );
	if ( ! $record ) {
		return array( 'status' => 'off' );
	}
	if ( ! is_array( $record ) || ! isset( $record['status'], $record['timestamp'], $record['action'], $record['owner'], $record['site'], $record['zone'], $record['slug'], $record['url'] ) ) {
		return array( 'status' => 'invalid' );
	}
	if ( 'running' === $record['status'] && ( $record['claimed_at'] ?? 0 ) + 5 * MINUTE_IN_SECONDS < time() ) {
		$record['status'] = 'unverified';
	}
	if ( 'pending' === $record['status'] ) {
		$next = wp_next_scheduled( EVENT, array( $id ) );
		if ( $record['timestamp'] <= time() ) {
			$record['status'] = 'overdue';
		} elseif ( $next !== $record['timestamp'] ) {
			$record['status'] = 'unscheduled';
		}
	}
	return $record;
}

/**
 * Return bounded evidence to an authorised administrator.
 *
 * @param mixed $input Validated ability arguments.
 */
function inspect( $input ): array|\WP_Error {
	$check = C\PostTools\check( $input, array( 'id' ) );
	if ( is_wp_error( $check ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $input['id'] ) || 'post' !== get_post_type( $input['id'] ) ) {
		return A\conflict();
	}
	$id = $input['id'];
	return array(
		'current'    => status( $id ),
		'suggestion' => apply_filters( 'church_connector_expiry_suggestion', '', $id ),
		'history'    => array_values( array_filter( get_option( HISTORY, array() ), static fn( $item )=>$id === $item['id'] ) ),
	);
}

/**
 * Recalculate category membership without dropping unrelated terms.
 *
 * @param int   $id      WordPress target ID.
 * @param array $request Requested expiry action.
 */
function outcome( int $id, array $request ): array|\WP_Error {
	$post     = get_post( $id );
	$action   = $request['action'] ?? '';
	$taxonomy = get_taxonomy( 'category' );
	if ( ! $post || 'post' !== $post->post_type || 'publish' !== $post->post_status || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'publish_posts' ) || ! $taxonomy || 'assign_categories' !== $taxonomy->cap->assign_terms || ! current_user_can( 'assign_categories' ) ) {
		return A\conflict();
	}
	$cats = wp_get_post_categories( $id );
	if ( is_wp_error( $cats ) || ! $cats ) {
		return A\conflict();
	}
	sort( $cats );
	$remaining = $cats;
	if ( in_array( $action, array( 'remove', 'replace' ), true ) ) {
		if ( ! in_array( $request['remove'] ?? null, $cats, true ) ) {
			return A\conflict();
		}
		$remaining = array_diff( $remaining, array( $request['remove'] ) );
	}
	if ( in_array( $action, array( 'add', 'replace' ), true ) ) {
		$add = $request['add'] ?? 0;
		if ( ! $add || in_array( $add, $cats, true ) || ! get_term_by( 'id', $add, 'category' ) ) {
			return A\conflict();
		}
		$remaining[] = $add;
	}
	if ( ! $remaining ) {
		return A\conflict( 'Choose a replacement for the last category.' );
	}
	sort( $remaining );
	return array(
		'categories'      => $cats,
		'remaining'       => $remaining,
		'result'          => 'unpublish' === $action ? 'draft' : 'publish',
		'url'             => get_permalink( $post ),
		'check_permalink' => 'unpublish' === $action || str_contains( get_option( 'permalink_structure' ), '%category%' ),
	);
}

/**
 * Compute the proposed change from the current saved state.
 *
 * @param int   $id      WordPress target ID.
 * @param array $changes Requested fields.
 */
function plan( int $id, array $changes ): array|\WP_Error {
	$action = $changes['action'] ?? '';
	if ( ! $id || 'post' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) || ! in_array( $action, ACTIONS, true ) || count( get_post_meta( $id, META, false ) ) > 1 ) {
		return A\conflict();
	}
	$before = status( $id );
	if ( 'cancel' === $action ) {
		return count( $changes ) === 1 && 'off' !== $before['status'] ? array(
			'before' => $before,
			'after'  => array(),
		) : A\conflict();
	}
	$allowed = match ( $action ) {
		'add'=>array( 'add' ), 'remove'=>array( 'remove' ), 'replace'=>array( 'remove', 'add' ), default=>array()};
	if ( array_diff( array_keys( $changes ), array( 'action', 'local' ), $allowed ) ) {
		return A\conflict();
	}
	$date   = C\PostTools\local_date( $changes['local'] ?? null );
	$result = outcome( $id, $changes );
	if ( is_wp_error( $date ) || $date['timestamp'] <= time() || is_wp_error( $result ) ) {
		return A\conflict( 'Choose an unambiguous future local time and valid category change on a published post.' );
	}
	unset( $changes['local'] );
	$after = $changes + $date + array(
		'zone'   => wp_timezone_string(),
		'owner'  => get_current_user_id(),
		'site'   => C\current_identity(),
		'status' => 'pending',
		'slug'   => get_post_field( 'post_name', $id, 'raw' ),
		'url'    => $result['url'],
	);
	return array(
		'before' => $before,
		'after'  => $after,
		'effect' => $result,
	);
}

/**
 * Add a bounded entry to the expiry history.
 *
 * @param int    $id     WordPress target ID.
 * @param string $result Recorded outcome.
 * @param array  $event  Saved schedule.
 */
function record( int $id, string $result, array $event ): void {
	R\append_audit(
		HISTORY,
		array(
			'id'     => $id,
			'result' => $result,
			'action' => $event['action'] ?? 'cancel',
			'time'   => gmdate( 'c' ),
			'due'    => $event['local'] ?? '',
		)
	);
}

/**
 * Restore only our attempted change. Never replace an intervening schedule.
 *
 * @param int       $id     Post ID.
 * @param mixed     $old    Previous metadata.
 * @param array     $after  Requested schedule, empty on cancellation.
 * @param int|false $time   Actual trigger before the edit.
 */
function reconcile( int $id, mixed $old, array $after, int|false $time ): bool {
	$args    = array( $id );
	$current = get_post_meta( $id, META, true );
	if ( $current !== $old ) {
		if ( ( $after ? $after : '' ) !== $current ) {
			return false;
		}
		if ( ! $after ) {
			add_post_meta( $id, META, wp_slash( $old ), true );
		} elseif ( '' === $old ) {
			delete_post_meta( $id, META, wp_slash( $after ) );
		} else {
			update_post_meta( $id, META, wp_slash( $old ), $after );
		}
	}
	if ( get_post_meta( $id, META, true ) !== $old ) {
		return false;
	}
	if ( $after && $after['timestamp'] !== $time && wp_get_scheduled_event( EVENT, $args, $after['timestamp'] ) ) {
		wp_unschedule_event( $after['timestamp'], EVENT, $args );
	}
	if ( $time && ! wp_next_scheduled( EVENT, $args ) ) {
		wp_schedule_single_event( $time, EVENT, $args );
	}
	return wp_next_scheduled( EVENT, $args ) === $time && ( ! $after || $after['timestamp'] === $time || ! wp_get_scheduled_event( EVENT, $args, $after['timestamp'] ) );
}

/**
 * Apply the reviewed operation under the item lease and verify storage.
 *
 * @param int   $id   WordPress target ID.
 * @param array $plan Rebuilt review.
 */
function commit( int $id, array $plan ): array|\WP_Error {
	if ( status( $id ) !== $plan['before'] ) {
		return A\conflict();
	}
	$args  = array( $id );
	$after = $plan['after'];
	$old   = get_post_meta( $id, META, true );
	$time  = wp_next_scheduled( EVENT, $args );
	$ok    = false !== wp_clear_scheduled_hook( EVENT, $args ) && ! wp_next_scheduled( EVENT, $args );
	if ( $ok && ! $after ) {
		$ok = delete_post_meta( $id, META, wp_slash( $old ) ) && ! metadata_exists( 'post', $id, META ) && ! wp_get_scheduled_event( EVENT, $args );
	} elseif ( $ok ) {
		$ok = wp_schedule_single_event( $after['timestamp'], EVENT, $args );
		if ( $ok ) {
			if ( '' === $old ) {
				add_post_meta( $id, META, wp_slash( $after ), true );
			} else {
				update_post_meta( $id, META, wp_slash( $after ), $old );
			}
			$ok = status( $id ) === $after && array( $after ) === get_post_meta( $id, META, false );
		}
	}
	if ( ! $ok ) {
		if ( ! reconcile( $id, $old, $after, $time ) ) {
			record( $id, 'unverified', $after ? $after : (array) $old );
			return A\conflict( 'Schedule recovery incomplete. Inspect the post and its event before retrying.' );
		}
		return A\conflict( 'The change failed. The previous schedule was preserved.' );
	}
	record( $id, $after ? 'scheduled' : 'cancelled', $after ? $after : (array) $old );
	return status( $id );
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
 * Require the replacement to be attached before dropping an existing term.
 *
 * @param int   $id     Post ID.
 * @param array $event  Claimed change.
 */
function change_categories( int $id, array $event ): bool {
	if ( isset( $event['add'] ) ) {
		$added = wp_add_object_terms( $id, $event['add'], 'category' );
		if ( is_wp_error( $added ) || ! $added ) {
			return false;
		}
	}
	clean_object_term_cache( $id, 'post' );
	$current = wp_get_post_categories( $id );
	if ( ! is_array( $current ) || ( isset( $event['add'] ) && ! in_array( $event['add'], $current, true ) ) ) {
		return false;
	}
	return ! isset( $event['remove'] ) || ( count( $current ) > 1 && in_array( $event['remove'], $current, true ) && true === wp_remove_object_terms( $id, $event['remove'], 'category' ) );
}

/**
 * Verify the final record independently. Never replay a claimed action.
 *
 * @param int   $id      Post ID.
 * @param array $running Claimed event.
 * @param bool  $ok      Verified operation and cache callbacks.
 */
function finish( int $id, array $running, bool $ok ): void {
	$result   = $ok ? 'completed' : 'failed';
	$terminal = array( 'status' => $result ) + $running;
	update_post_meta( $id, META, wp_slash( $terminal ), $running );
	wp_cache_delete( $id, 'post_meta' );
	if ( get_post_meta( $id, META, false ) !== array( $terminal ) ) {
		$result = 'unverified';
		if ( get_post_meta( $id, META, false ) === array( $running ) ) {
			update_post_meta( $id, META, wp_slash( array( 'status' => $result ) + $running ), $running );
		}
	}
	record( $id, $result, $running );
}

/**
 * Claim the event once and recheck the original administrator and post.
 *
 * @param int $id WordPress target ID.
 */
function run( int $id ): void {
	$lock = R\lock_item( 'post', $id );
	if ( is_wp_error( $lock ) ) {
		if ( ! wp_next_scheduled( EVENT, array( $id ) ) ) {
			wp_schedule_single_event( time() + 300, EVENT, array( $id ) );
		}
		return;
	}
	$previous = get_current_user_id();
	try {
		clean_post_cache( $id );
		$event = get_post_meta( $id, META, true );
		if ( 'pending' !== ( $event['status'] ?? '' ) || 'overdue' !== status( $id )['status'] || ! in_array( $event['action'], array( 'remove', 'replace', 'add', 'unpublish' ), true ) || count( get_post_meta( $id, META, false ) ) !== 1 ) {
			return;
		}
		wp_set_current_user( $event['owner'] );
		$effect  = outcome( $id, $event );
		$ok      = C\is_bound() && C\current_identity() === $event['site'] && current_user_can( 'manage_options' ) && ! is_wp_error( $effect ) && wp_timezone_string() === $event['zone'] && $effect['url'] === $event['url'] && get_post_field( 'post_name', $id, 'raw' ) === $event['slug'];
		$running = array(
			'status'     => 'running',
			'claimed_at' => time(),
		) + $event;
		if ( ! update_post_meta( $id, META, wp_slash( $running ), $event ) ) {
			if ( get_post_meta( $id, META, false ) === array( $event ) && ! wp_next_scheduled( EVENT, array( $id ) ) ) {
				wp_schedule_single_event( time() + 300, EVENT, array( $id ) );
			}
			return;
		}
		$verified = false;
		try {
			if ( ! $ok || get_post_meta( $id, META, false ) !== array( $running ) || outcome( $id, $event ) !== $effect ) {
				return;
			}
			$ok = 'unpublish' === $event['action'] ? withdraw( $id, $running ) : change_categories( $id, $event );
			clean_post_cache( $id );
			$actual = wp_get_post_categories( $id );
			if ( is_array( $actual ) ) {
				sort( $actual );
			}
			$ok = $ok && get_post_status( $id ) === $effect['result'] && $actual === $effect['remaining'];
			if ( function_exists( 'rocket_clean_files' ) ) {
				$urls = array( $effect['url'], home_url( '/' ) );
				foreach ( array_unique( array_merge( $effect['categories'], $effect['remaining'] ) ) as $category ) {
					$link = get_category_link( $category );
					if ( $link ) {
						$urls[] = $link;
					}
				}
				rocket_clean_files( $urls );
			}
			if ( function_exists( 'rocket_clean_post' ) ) {
				rocket_clean_post( $id );
			}
			$verified = $ok;
		} finally {
			finish( $id, $running, $verified );
		}
	} finally {
		wp_set_current_user( $previous );
		R\conditional_delete( $lock[0], $lock[1] );
	}
}
add_action( EVENT, __NAMESPACE__ . '\\run' );

/**
 * Describe the current expiry choice in the post list.
 *
 * @param int $id WordPress target ID.
 */
function label( int $id ): string {
	$item = status( $id );
	return implode( ' ', array_intersect_key( $item, array_flip( array( 'status', 'action', 'local', 'zone' ) ) ) );
}
add_filter( 'manage_post_posts_columns', static fn( $columns )=>$columns + array( 'cwc_expiry' => 'Post Expiry' ) );
add_action(
	'manage_post_posts_custom_column',
	static function ( $column, $id ) {
		if ( 'cwc_expiry' === $column ) {
			echo esc_html( label( $id ) );
		}
	},
	10,
	2
);

/**
 * Link the post editor to the review form.
 *
 * @param int $id WordPress target ID.
 */
function link( int $id ): void {
	echo '<a href="' . esc_url(
		add_query_arg(
			array(
				'page' => 'cwc-expiry',
				'post' => $id,
			),
			admin_url( 'admin.php' )
		)
	) . '">' . esc_html( label( $id ) . ' — Review expiry' ) . '</a>';
}
add_action(
	'add_meta_boxes_post',
	static function () {
		if ( current_user_can( 'manage_options' ) ) {
			add_meta_box(
				'cwc-expiry',
				'Post Expiry',
				static function ( $post ) {
					link( $post->ID );
				},
				'post',
				'side'
			);
		}
	}
);
add_action(
	'admin_menu',
	static function () {
		add_submenu_page( 'church-website-connector', 'Post Expiry', 'Post Expiry', 'manage_options', 'cwc-expiry', __NAMESPACE__ . '\\page' );
	},
	50
);

/**
 * List only the next fifty matching records for the administrator.
 *
 * @param \wpdb $storage Native database connection.
 * @param int   $page    One-based page number.
 */
function scheduled_posts( \wpdb $storage, int $page ): array {
	return $storage->get_results( $storage->prepare( "SELECT DISTINCT p.ID,p.post_title FROM {$storage->posts} p JOIN {$storage->postmeta} m ON m.post_id=p.ID WHERE m.meta_key=%s AND p.post_type='post' AND p.post_status IN ('publish','draft') ORDER BY p.ID DESC LIMIT 50 OFFSET %d", META, 50 * ( $page - 1 ) ) );
}

/** Display scheduled posts or review a single expiry change. */
function page(): void {
	if ( ! C\is_bound() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	echo '<div class="wrap"><h1>Post Expiry</h1>';
	$id = absint( $_GET['post'] ?? 0 );
	if ( ! $id ) {
		global $wpdb;
		$page  = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$items = scheduled_posts( $wpdb, $page );
		foreach ( $items as $post ) {
			echo '<p>' . esc_html( $post->post_title ) . ' ';
			link( $post->ID );
			echo '</p>';
		}
		if ( count( $items ) === 50 ) {
			echo '<a href="' . esc_url( add_query_arg( 'paged', $page + 1 ) ) . '">Next posts</a>';
		}
		echo '<p>For failed or unverified actions, inspect the post and its categories first. Cancel the record if the action already took effect. Otherwise review a new schedule.</p><h2>Recent activity</h2>';
		foreach ( get_option( HISTORY, array() ) as $row ) {
			echo '<p>' . esc_html( implode( ' ', $row ) ) . '</p>';
		}
		echo '</div>';
		return;
	}
	if ( ! current_user_can( 'edit_post', $id ) || 'post' !== get_post_type( $id ) ) {
		return;
	}
	echo '<h2>' . esc_html( get_the_title( $id ) ) . '</h2><p>' . esc_html( label( $id ) ) . '</p>';
	echo '<form method="post">';
	wp_nonce_field( 'cwc_expiry_' . $id );
	if ( isset( $_POST['choice'] ) ) {
		check_admin_referer( 'cwc_expiry_' . $id );
		$changes = array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['choice'] ) );
		foreach ( array( 'add', 'remove' ) as $field ) {
			if ( empty( $changes[ $field ] ) ) {
				unset( $changes[ $field ] );
			} else {
				$changes[ $field ] = absint( $changes[ $field ] );
			}
		}
		if ( empty( $changes['local'] ) ) {
			unset( $changes['local'] );
		} elseif ( strlen( $changes['local'] ) === 16 ) {
			$changes['local'] .= ':00';
		}
		$plan = plan( $id, $changes );
		if ( is_wp_error( $plan ) ) {
			echo '<p>' . esc_html( $plan->get_error_message() ) . '</p>';
		} elseif ( isset( $_POST['confirm'] ) ) {
			check_admin_referer( A\digest( $plan ), 'confirm' );
			$lock = R\lock_item( 'post', $id );
			if ( is_wp_error( $lock ) ) {
				return;
			}
			try {
				$result = commit( $id, $plan );
			} finally {
				R\conditional_delete( $lock[0], $lock[1] );
			}
			echo '<p>' . esc_html( is_wp_error( $result ) ? $result->get_error_message() : label( $id ) ) . '</p>';
		} else {
			echo '<pre>' . esc_html( wp_json_encode( $plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . '</pre>';
			wp_nonce_field( A\digest( $plan ), 'confirm', false );
			foreach ( $changes as $key => $value ) {
				echo '<input type="hidden" name="choice[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '">';
			}
			submit_button( 'Confirm change' );
			echo '</form></div>';
			return;
		}
	}
	echo '<p>' . esc_html( apply_filters( 'church_connector_expiry_suggestion', '', $id ) ) . '</p><label>Action <select name="choice[action]">';
	foreach ( ACTIONS as $action ) {
		echo '<option>' . esc_html( $action ) . '</option>';
	}
	echo '</select></label><p><label>End time in ' . esc_html( wp_timezone_string() ) . ' <input type="datetime-local" name="choice[local]"></label></p>';
	foreach ( array( 'remove', 'add' ) as $name ) {
		echo '<p><label>' . esc_html( ucfirst( $name ) ) . ' category ';
		wp_dropdown_categories(
			array(
				'name'            => 'choice[' . $name . ']',
				'show_option_all' => 'None',
				'hide_empty'      => false,
			)
		);
		echo '</label></p>';
	}
	submit_button( 'Preview change' );
	echo '</form></div>';
}
