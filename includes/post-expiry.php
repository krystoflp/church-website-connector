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

const PUBLICATION = '_cwc_expiry_publication';
const EVENT       = 'church_connector_expire_post';
const META        = '_cwc_post_expiry';
const HISTORY     = 'cwc_expiry_history';
const ACTIVE      = array( 'pending', 'overdue', 'unscheduled' );
const ACTIONS     = array( 'unpublish', 'categories', 'replace', 'remove', 'add', 'cancel' );

/**
 * Check stored types before rendering or dispatch.
 *
 * @param array $event Saved or proposed schedule.
 */
function valid_record( array $event ): bool {
	try {
		new \DateTimeZone( $event['zone'] );
	} catch ( \Exception ) {
		return false;
	}
	if ( ! in_array( $event['action'], ACTIONS, true ) || 'cancel' === $event['action'] || ! in_array( $event['status'], array( 'pending', 'completed', 'partial', 'failed', 'unverified', 'suspended', 'running' ), true ) ) {
		return false;
	}
	foreach ( array( 'adds', 'removes', 'actual' ) as $list ) {
		if ( isset( $event[ $list ] ) && ( ! is_array( $event[ $list ] ) || array_filter( $event[ $list ], 'is_int' ) !== $event[ $list ] ) ) {
			return false;
		}
	}
	foreach ( array( 'add', 'remove', 'revision', 'finished', 'claimed_at' ) as $field ) {
		if ( isset( $event[ $field ] ) && ! is_int( $event[ $field ] ) ) {
			return false;
		}
	}
	foreach ( array( 'cycle', 'wording', 'actual_names' ) as $field ) {
		if ( isset( $event[ $field ] ) && ! is_string( $event[ $field ] ) ) {
			return false;
		}
	}
	if ( isset( $event['requires'] ) && ( ! is_array( $event['requires'] ) || array_filter( $event['requires'], 'is_string' ) !== $event['requires'] ) ) {
		return false;
	}
	return ! isset( $event['reason'] ) || is_string( $event['reason'] );
}

/**
 * Identify older single schedules without rewriting their saved form.
 *
 * @param array $event Saved or proposed schedule.
 */
function key_of( array $event ): string {
	return $event['schedule_id'] ?? 'legacy';
}

/**
 * Bind cron identity to the selected schedule revision.
 *
 * @param int   $id Post ID.
 * @param array $event Saved or proposed schedule.
 */
function trigger( int $id, array $event ): array {
	return isset( $event['schedule_id'] ) ? array( $id, $event['schedule_id'], $event['revision'] ) : array( $id );
}

/**
 * Preserve the exact bytes of older records and their existing cron arguments.
 *
 * @param int $id Post ID.
 */
function schedules( int $id ): array {
	$items = array();
	foreach ( get_post_meta( $id, META, false ) as $event ) {
		if ( ! is_array( $event ) || ! isset( $event['status'], $event['timestamp'], $event['action'], $event['owner'], $event['site'], $event['zone'], $event['slug'], $event['url'], $event['local'] ) || ! is_int( $event['timestamp'] ) || ! is_int( $event['owner'] ) || ! is_string( $event['action'] ) || ! is_string( $event['status'] ) || ! is_string( $event['local'] ) || ! is_string( $event['zone'] ) || ! is_string( $event['url'] ) || ! is_string( $event['slug'] ) || ! valid_record( $event ) || ( isset( $event['schedule_id'] ) && ( ! is_string( $event['schedule_id'] ) || ! wp_is_uuid( $event['schedule_id'] ) || ! is_int( $event['revision'] ?? null ) ) ) || isset( $items[ key_of( $event ) ] ) ) {
			return array( 'invalid' => array( 'status' => 'invalid' ) );
		}
		$items[ key_of( $event ) ] = $event;
	}
	uasort( $items, static fn( $a, $b )=>$a['timestamp'] <=> $b['timestamp'] );
	return $items;
}

/**
 * The first publication, including legacy schedules, has no marker.
 *
 * @param int $id Post ID.
 */
function cycle( int $id ): string {
	return (string) get_post_meta( $id, PUBLICATION, true ) . (string) get_option( PUBLICATION . '_' . $id, '' );
}

/**
 * Check the publication independently of the stored schedule status.
 *
 * @param int   $id Post ID.
 * @param array $event Schedule.
 */
function same_publication( int $id, array $event ): bool {
	return ( $event['cycle'] ?? '' ) === cycle( $id );
}

/**
 * Distinguish a late job from a missing or delayed trigger.
 *
 * @param int   $id Post ID.
 * @param array $event Saved or proposed schedule.
 */
function describe( int $id, array $event ): array {
	if ( 'running' === $event['status'] && ( $event['claimed_at'] ?? 0 ) + 300 < time() ) {
		$event['status'] = 'unverified';
		$event['reason'] = 'Processing stopped before verification. Check the saved post and categories.';
	}
	if ( 'pending' === $event['status'] ) {
		if ( ! same_publication( $id, $event ) ) {
			$event['status'] = 'suspended';
			$event['reason'] = 'This post left publication. The suspension could not be saved. Check the trigger and review the change again.';
			return $event;
		}
		$next = wp_next_scheduled( EVENT, trigger( $id, $event ) );
		if ( $event['timestamp'] <= time() ) {
			$event['status'] = 'overdue';
		} elseif ( $next !== $event['timestamp'] ) {
			$event['status'] = 'unscheduled';
		}
		if ( $next !== $event['timestamp'] || 'overdue' === $event['status'] ) {
			$event['next_trigger'] = $next;
			$event['reason']       = $next ? 'Next trigger ' . wp_date( 'j M Y H:i:s', $next ) : 'No trigger is queued. Check the post and review a new time.';
		}
	}
	return $event;
}

/**
 * Preserve the single-event response without choosing an ambiguous row.
 *
 * @param int $id Post ID.
 */
function status( int $id ): array {
	$items = schedules( $id );
	if ( ! $items ) {
		return array( 'status' => 'off' );
	}
	if ( count( $items ) > 1 ) {
		return array(
			'status' => 'multiple',
			'count'  => count( $items ),
		);
	}
	return describe( $id, reset( $items ) );
}

/**
 * Read sorted category identifiers.
 *
 * @param int $id Post ID.
 */
function categories( int $id ): array {
	$cats = wp_get_post_categories( $id );
	if ( is_wp_error( $cats ) ) {
		return array();
	}
	sort( $cats );
	return $cats;
}

/**
 * Normalise the legacy scalar fields only after validating their types.
 *
 * @param array  $event Saved or proposed schedule.
 * @param string $field Category operation.
 */
function terms( array $event, string $field ): array {
	return $event[ $field . 's' ] ?? ( isset( $event[ $field ] ) ? array( $event[ $field ] ) : array() );
}

/**
 * Reject empty, missing, repeated or contradictory terms.
 *
 * @param array $event Saved or proposed schedule.
 */
function valid_selection( array $event ): bool {
	$action = $event['action'] ?? '';
	$fields = array_intersect_key( $event, array_flip( array( 'add', 'remove', 'adds', 'removes' ) ) );
	if ( 'unpublish' === $action ) {
		return ! $fields;
	}
	if ( 'categories' === $action ) {
		if ( ! $fields || isset( $fields['add'] ) || isset( $fields['remove'] ) ) {
			return false;
		}
		foreach ( $fields as $ids ) {
			if ( ! is_array( $ids ) || ! array_is_list( $ids ) || ! $ids ) {
				return false;
			}
		}
	} else {
		$required = match ( $action ) {
			'add'=>array( 'add' ), 'remove'=>array( 'remove' ), 'replace'=>array( 'add', 'remove' ), default=>array()};
		if ( ! $required || count( $fields ) !== count( $required ) || array_diff( $required, array_keys( $fields ) ) ) {
			return false;
		}
	}
	$all = array_merge( terms( $event, 'add' ), terms( $event, 'remove' ) );
	foreach ( $all as $term ) {
		if ( ! is_int( $term ) || $term < 1 || ! get_term_by( 'id', $term, 'category' ) ) {
			return false;
		}
	}
	return count( $all ) === count( array_unique( $all ) );
}

/**
 * Apply a selection to the expected membership at this point in time.
 *
 * @param array  $cats Category IDs.
 * @param string $state Publication status or form state.
 * @param array  $event Saved or proposed schedule.
 */
function project( array $cats, string $state, array $event ): array|\WP_Error {
	if ( 'publish' !== $state ) {
		return A\conflict( 'The post must be published at this time. Check earlier withdrawals.' );
	}
	if ( ! valid_selection( $event ) ) {
		return A\conflict( 'Choose distinct existing categories. Do not add and remove the same category.' );
	}
	$add    = terms( $event, 'add' );
	$remove = terms( $event, 'remove' );
	if ( array_intersect( $cats, $add ) ) {
		return A\conflict( 'A destination category is already assigned. Review the remaining removals separately.' );
	}
	if ( array_diff( $remove, $cats ) ) {
		return A\conflict( 'A category to remove is missing. Check earlier changes.' );
	}
	$remaining = array_merge( array_diff( $cats, $remove ), $add );
	if ( ! $remaining ) {
		return A\conflict( 'Choose a replacement for the last category.' );
	}
	sort( $remaining );
	return array(
		'categories' => $cats,
		'remaining'  => $remaining,
		'result'     => 'unpublish' === $event['action'] ? 'draft' : 'publish',
	);
}

/**
 * Require site administration and native editorial capabilities.
 *
 * @param int $id Post ID.
 */
function permitted( int $id ): bool {
	$taxonomy = get_taxonomy( 'category' );
	return 'post' === get_post_type( $id ) && current_user_can( 'manage_options' ) && current_user_can( 'edit_post', $id ) && current_user_can( 'publish_posts' ) && $taxonomy && 'assign_categories' === $taxonomy->cap->assign_terms && current_user_can( 'assign_categories' );
}

/**
 * Recheck actual membership and authority before execution.
 *
 * @param int   $id Post ID.
 * @param array $request Requested action.
 */
function outcome( int $id, array $request ): array|\WP_Error {
	$cats = categories( $id );
	if ( ! $cats || ! permitted( $id ) ) {
		return A\conflict( 'Check the post, categories and scheduling permissions.' );
	}
	$effect = project( $cats, (string) get_post_status( $id ), $request );
	return is_wp_error( $effect ) ? $effect : $effect + array(
		'url'             => get_permalink( $id ),
		'check_permalink' => 'unpublish' === $request['action'] || str_contains( get_option( 'permalink_structure' ), '%category%' ),
	);
}

/**
 * Track earlier steps supplying or freeing the requested categories.
 * A removal of the last original category also relies on its replacement.
 *
 * @param array $rows Chronological timeline.
 * @param array $event Proposed step.
 */
function prerequisites( array $rows, array $event ): array {
	$required = array();
	foreach ( $rows as $key => $row ) {
		if ( $row['timestamp'] >= $event['timestamp'] ) {
			break;
		}
		if ( ! isset( $row['projection'] ) ) {
			continue;
		}
		$added     = terms( $row, 'add' );
		$remaining = $rows[ key_of( $event ) ]['projection']['remaining'];
		if ( array_intersect( $added, terms( $event, 'remove' ) ) || array_intersect( terms( $row, 'remove' ), terms( $event, 'add' ) ) || ( terms( $event, 'remove' ) && ! array_diff( $remaining, $added ) ) ) {
			$required[ $key ] = A\digest( array( $added, terms( $row, 'remove' ) ) );
		}
	}
	return $required;
}

/**
 * Clearing a verified step can only release the dependency it satisfied.
 *
 * @param array $event Later instruction.
 * @param array $completed Completed instruction.
 */
function release_prerequisite( array $event, array $completed ): array {
	$key = key_of( $completed );
	if ( 'pending' === $event['status'] && $completed['timestamp'] < $event['timestamp'] && ( $event['requires'][ $key ] ?? null ) === A\digest( array( terms( $completed, 'add' ), terms( $completed, 'remove' ) ) ) ) {
		unset( $event['requires'][ $key ] );
	}
	return $event;
}

/**
 * A matching category alone does not prove the approved step supplied it.
 *
 * @param array $event Selected schedule.
 * @param array $rows Earlier projections or actual saved records.
 */
function dependency_problem( array $event, array $rows ): string {
	foreach ( $event['requires'] ?? array() as $key => $digest ) {
		$prior = $rows[ $key ] ?? array();
		if ( ! $prior || $prior['timestamp'] >= $event['timestamp'] || ( 'completed' !== $prior['status'] && ! isset( $prior['projection'] ) ) || A\digest( array( terms( $prior, 'add' ), terms( $prior, 'remove' ) ) ) !== $digest ) {
			return 'This change depends on an earlier step that was changed, removed or could not be verified. Check the categories and review this change again.';
		}
	}
	return '';
}

/**
 * Rebuild the projection from the actual post on every read and review.
 *
 * @param int    $id Post ID.
 * @param array  $items Schedules keyed by identity.
 * @param string $proposed ID of an unsaved proposal without a trigger.
 */
function timeline( int $id, array $items, string $proposed = '' ): array {
	$cats  = categories( $id );
	$state = (string) get_post_status( $id );
	$rows  = array();
	if ( isset( $items['invalid'] ) ) {
		return array();
	}
	uasort( $items, static fn( $a, $b )=>$a['timestamp'] <=> $b['timestamp'] );
	foreach ( $items as $key => $item ) {
		$row                = $key === $proposed ? array( 'proposed' => true ) + $item : describe( $id, $item );
		$row['schedule_id'] = $key;
		$row['revision']  ??= 0;
		if ( in_array( $row['status'], ACTIVE, true ) ) {
			$effect  = project( $cats, $state, $item );
			$problem = dependency_problem( $item, $rows );
			if ( is_wp_error( $effect ) ) {
				$row['conflict'] = $effect->get_error_message();
			} elseif ( $problem ) {
				$row['conflict'] = $problem;
			} else {
				$row['projection'] = $effect;
				$cats              = $effect['remaining'];
				$state             = $effect['result'];
			}
		}
		$rows[ $key ] = $row;
	}
	return $rows;
}

/**
 * Return authorised schedule evidence and the current projection.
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
		'current'     => status( $id ),
		'categories'  => categories( $id ),
		'publication' => get_post_status( $id ),
		'timeline'    => array_values( timeline( $id, schedules( $id ) ) ),
		'suggestion'  => apply_filters( 'church_connector_expiry_suggestion', '', $id ),
		'history'     => array_values( array_filter( get_option( HISTORY, array() ), static fn( $item )=>$id === $item['id'] ) ),
	);
}

/**
 * Prepare an immutable review of the proposed timeline.
 *
 * @param int   $id Post ID.
 * @param array $changes Submitted change.
 */
function plan( int $id, array $changes ): array|\WP_Error {
	$action = $changes['action'] ?? '';
	$items  = schedules( $id );
	$key    = $changes['schedule_id'] ?? null;
	if ( ! $id || ! permitted( $id ) || isset( $items['invalid'] ) || ! in_array( $action, ACTIONS, true ) || ! C\is_bound() ) {
		return A\conflict();
	}
	if ( ! $items && 'new' !== $key && null !== $key ) {
		return A\conflict();
	}
	if ( null === $key ) {
		if ( count( $items ) > 1 || ( $items && ! isset( $items['legacy'] ) ) || 'categories' === $action || isset( $changes['revision'] ) ) {
			return A\conflict( 'Select a schedule and revision or use new.' );
		}
		$key = 'legacy';
	} elseif ( ! is_string( $key ) || ( 'new' === $key ? isset( $changes['revision'] ) : ( ! isset( $items[ $key ] ) || ( $changes['revision'] ?? null ) !== ( $items[ $key ]['revision'] ?? 0 ) ) ) ) {
		return A\conflict( 'The schedule changed. Open the timeline again.' );
	}
	$old    = $items[ $key ] ?? array();
	$before = $old ? describe( $id, $old ) : array( 'status' => 'off' );
	$cancel = 'cancel' === $action;
	if ( ( 'completed' === $before['status'] && 'legacy' !== $key && ! $cancel ) || 'running' === $before['status'] || ( $cancel && ! $old ) ) {
		return A\conflict();
	}
	if ( in_array( $before['status'], array( 'partial', 'unverified' ), true ) && ( ! $cancel || true !== ( $changes['reconciled'] ?? false ) ) ) {
		return A\conflict( 'Check the actual post, categories and public result. Clear this record after reconciliation before scheduling again.' );
	}
	$allowed = $cancel ? array( 'reconciled' ) : array( 'local', 'add', 'remove', 'adds', 'removes' );
	if ( array_diff( array_keys( $changes ), array_merge( array( 'action', 'schedule_id', 'revision' ), $allowed ) ) ) {
		return A\conflict();
	}
	unset( $items[ $key ] );
	if ( $cancel && 'completed' === $before['status'] ) {
		foreach ( $items as $index => $item ) {
			$items[ $index ] = release_prerequisite( $item, $old );
		}
	}
	$after = array();
	if ( ! $cancel ) {
		foreach ( $items as $other ) {
			if ( in_array( describe( $id, $other )['status'], array( 'running', 'partial', 'unverified' ), true ) ) {
				return A\conflict( 'Check and reconcile the outstanding result before scheduling another change.' );
			}
		}
		$date = C\PostTools\local_date( $changes['local'] ?? null );
		if ( is_wp_error( $date ) ) {
			return $date;
		}
		if ( $date['timestamp'] <= time() ) {
			return A\conflict( 'Choose a date and time in the future.' );
		}
		if ( 'publish' !== get_post_status( $id ) || ! categories( $id ) ) {
			return A\conflict( 'Publish the post and check its categories first.' );
		}
		foreach ( $items as $other ) {
			if ( 'pending' === $other['status'] && same_publication( $id, $other ) && $date['timestamp'] === $other['timestamp'] ) {
				return A\conflict( 'Another change is scheduled at this time. Choose a different time.' );
			}
		}
		unset( $changes['local'], $changes['schedule_id'], $changes['revision'] );
		$after = $changes + $date + array(
			'cycle'    => cycle( $id ),
			'zone'     => wp_timezone_string(),
			'owner'    => get_current_user_id(),
			'site'     => C\current_identity(),
			'status'   => 'pending',
			'slug'     => get_post_field( 'post_name', $id, 'raw' ),
			'url'      => get_permalink( $id ),
			'revision' => ( $old['revision'] ?? 0 ) + 1,
		);
		if ( 'legacy' !== $key ) {
			$after['schedule_id'] = $key;
		}
		$items[ $key ] = $after;
	}
	$rows = timeline( $id, $items, $cancel ? '' : $key );
	if ( ! $cancel && ! isset( $rows[ $key ]['projection'] ) ) {
		return A\conflict( $rows[ $key ]['conflict'] ?? 'Check the change.' );
	}
	if ( ! $cancel ) {
		$after['requires'] = prerequisites( $rows, $after );
		$after['wording']  = wording( $after );
		$rows[ $key ]      = $after + $rows[ $key ];
	}
	$paths = array();
	foreach ( categories( $id ) as $term ) {
		$paths[ $term ] = names( array( $term ) );
	}
	foreach ( array_merge( array( $old ), array_values( $items ) ) as $item ) {
		foreach ( array_merge( terms( $item, 'add' ), terms( $item, 'remove' ) ) as $term ) {
			$paths[ $term ] ??= names( array( $term ) );
		}
	}
	$plan = array(
		'cycle'          => cycle( $id ),
		'category_paths' => $paths,
		'before'         => $before,
		'after'          => $after,
		'selected'       => $key,
		'actual'         => categories( $id ),
		'publication'    => get_post_status( $id ),
		'timeline'       => array_values( $rows ),
	);
	if ( ! $cancel ) {
		$plan['effect'] = $rows[ $key ]['projection'] + array(
			'url'             => $after['url'],
			'check_permalink' => 'unpublish' === $action || str_contains( get_option( 'permalink_structure' ), '%category%' ),
		);
	}
	return $plan;
}

require_once __DIR__ . '/post-expiry-worker.php';
require_once __DIR__ . '/post-expiry-admin.php';
