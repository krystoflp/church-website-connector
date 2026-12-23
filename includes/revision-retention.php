<?php
/**
 * Daily revision retention for ordinary pages and posts.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\RevisionRetention;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

const HOOK   = 'church_connector_revision_cleanup';
const RESULT = 'church_connector_revision_run';
const SCAN   = 100;
const BATCH  = 25;

/**
 * Preserve choices for older callers. Never silently shorten a malformed policy.
 *
 * @param array $flags    Submitted choices.
 * @param array $previous Existing settings.
 */
function choices( array $flags, array $previous ): array|\WP_Error {
	$values  = $flags + $previous + array(
		'revision_retention' => true,
		'revision_days'      => 32,
		'revision_minimum'   => 25,
	);
	$enabled = $values['revision_retention'];
	$days    = $values['revision_days'];
	$minimum = $values['revision_minimum'];
	if ( ! is_bool( $enabled ) || ! valid_limits( $days, $minimum ) ) {
		return new \WP_Error( 'church_connector_retention', __( 'Enter whole numbers from 1 to 3650 days and 1 to 1000 revisions.', 'church-website-connector' ), array( 'status' => 400 ) );
	}
	return array(
		'revision_migrated'  => true,
		'revision_source'    => isset( $flags['revision_retention'] ) && ( $previous['revision_retention'] ?? true ) !== $enabled ? 'administrator' : ( $previous['revision_source'] ?? 'default' ),
		'revision_retention' => $enabled,
		'revision_days'      => $days,
		'revision_minimum'   => $minimum,
	);
}

/**
 * Require positive, bounded integers both on save and before use.
 *
 * @param mixed $days    Age in days.
 * @param mixed $minimum Revisions per parent.
 */
function valid_limits( mixed $days, mixed $minimum ): bool {
	return is_int( $days ) && $days >= 1 && $days <= 3650 && is_int( $minimum ) && $minimum >= 1 && $minimum <= 1000;
}

/** Missing, malformed, copied and disabled configurations all stay inactive. */
function active(): bool {
	$saved = Connector\settings();
	return true === ( $saved['revision_retention'] ?? false )
		&& valid_limits( $saved['revision_days'] ?? null, $saved['revision_minimum'] ?? null )
		&& Connector\settings_are_bound( $saved );
}

/**
 * Core applies these type-specific filters after its constant and general filter.
 *
 * @param mixed $limit Incoming core or plugin limit.
 */
function save_limit( mixed $limit ): mixed {
	return active() ? -1 : $limit;
}

/** Cancel all copies, including after deactivation. */
function unschedule(): void {
	wp_clear_scheduled_hook( HOOK );
}

/** Reconcile on settings writes, activation and administrator visits. */
function schedule(): void {
	if ( active() ) {
		$events = array_filter( _get_cron_array(), static fn( $hooks )=>isset( $hooks[ HOOK ] ) );
		if ( count( $events ) > 1 || ( $events && 'daily' !== wp_get_schedule( HOOK ) ) ) {
			unschedule();
		}
		if ( ! wp_next_scheduled( HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', HOOK );
		}
	} elseif ( wp_next_scheduled( HOOK ) ) {
		unschedule();
	}
}

/**
 * Read the Nth newest ordinary revision directly, bypassing stale object caches.
 *
 * @phpstan-impure
 *
 * @param \wpdb $storage   WordPress database for this pass.
 * @param int   $parent_id Page or post ID.
 * @param int   $minimum   Number of newest revisions protected.
 */
function boundary( \wpdb $storage, int $parent_id, int $minimum ): ?object {
	return $storage->get_row(
		$storage->prepare(
			"SELECT ID, post_date_gmt FROM {$storage->posts}
			WHERE post_parent = %d AND post_type = 'revision' AND post_status = 'inherit'
			AND post_name NOT LIKE %s AND post_date_gmt > '0000-00-00 00:00:00'
			ORDER BY post_date_gmt DESC, ID DESC LIMIT 1 OFFSET %d",
			$parent_id,
			'%autosave%',
			$minimum - 1
		)
	);
}

/**
 * Equal timestamps use the higher ID as the newer revision.
 *
 * @param object      $row   Revision from storage.
 * @param object|null $floor Nth newest ordinary revision, if present.
 */
function outside_minimum( object $row, ?object $floor ): bool {
	return $floor && array( $row->post_date_gmt, (int) $row->ID ) < array( $floor->post_date_gmt, (int) $floor->ID );
}

/**
 * Inspect one bounded slice. The ID cursor advances even across protected history.
 *
 * @param \wpdb $storage Database used for both history reads.
 * @param array $policy  Validated options.
 * @param int   $now     Fixed UTC instant for this pass.
 */
function preview( \wpdb $storage, array $policy, int $now ): ?array {
	$last   = get_option( RESULT, array() );
	$cursor = ( $last['policy'] ?? null ) === $policy ? (int) ( $last['cursor'] ?? 0 ) : 0;
	$cutoff = gmdate( 'Y-m-d H:i:s', $now - $policy['revision_days'] * DAY_IN_SECONDS );
	$rows   = $storage->get_results(
		$storage->prepare(
			"SELECT r.ID, r.post_parent, r.post_date_gmt FROM {$storage->posts} r
			INNER JOIN {$storage->posts} p ON p.ID = r.post_parent
			WHERE r.ID > %d AND r.post_type = 'revision' AND r.post_status = 'inherit'
			AND r.post_date_gmt > '0000-00-00 00:00:00' AND r.post_date_gmt < %s
			AND r.post_name NOT LIKE %s AND p.post_type IN ('post','page')
			ORDER BY r.ID ASC LIMIT %d",
			$cursor,
			$cutoff,
			'%autosave%',
			SCAN + 1
		)
	);
	if ( $storage->last_error || ! is_array( $rows ) ) {
		return null;
	}
	$floors = array();
	$items  = array();
	$cursor = 0;
	foreach ( $rows as $index => $row ) {
		if ( SCAN === $index || BATCH === count( $items ) ) {
			$cursor = (int) $rows[ $index - 1 ]->ID;
			break;
		}
		$parent_id = (int) $row->post_parent;
		if ( ! array_key_exists( $parent_id, $floors ) ) {
			$floors[ $parent_id ] = boundary( $storage, $parent_id, $policy['revision_minimum'] );
			if ( $storage->last_error ) {
				return null;
			}
		}
		if ( outside_minimum( $row, $floors[ $parent_id ] ) ) {
			$items[ (int) $row->ID ] = $parent_id;
		}
	}
	return compact( 'items', 'cursor', 'cutoff' );
}

/**
 * Require the original policy, binding and unexpired exclusive lease in storage.
 *
 * @param array $saved Reviewed settings at the start of this run.
 * @param array $lock  Unique Connector lease.
 * @phpstan-impure
 */
function current_run( array $saved, array $lock ): bool {
	return active() && Connector\settings() === $saved && RestTools\option_bytes( Connector\SETTINGS ) === maybe_serialize( $saved )
		&& RestTools\option_bytes( $lock[0] ) === $lock[1] && time() < json_decode( $lock[1], true )['expires'];
}

/**
 * Check both rules again at the native deletion boundary, after earlier filters.
 *
 * @param int    $id        Candidate revision.
 * @param int    $parent_id Expected page or post.
 * @param string $cutoff    Exclusive UTC threshold.
 * @param array  $saved     Original settings.
 * @param array  $lock      Run lease.
 */
function remove_revision( int $id, int $parent_id, string $cutoff, array $saved, array $lock ): bool {
	$guard = static function ( $decision, $post ) use ( $id, $parent_id, $cutoff, $saved, $lock ) {
		if ( $id !== $post->ID && 'revision' === $post->post_type && $id === $post->post_parent ) {
			// Core recursively deletes revisions of a deleted record. Never cascade into malformed children.
			return false;
		}
		if ( null !== $decision || $id !== $post->ID ) {
			return $decision;
		}
		global $wpdb;
		$row   = RestTools\stored_post( $id );
		$owner = RestTools\stored_post( $parent_id );
		if ( ! $row || ! $owner || ! in_array( $owner->post_type, array( 'post', 'page' ), true )
			|| 'revision' !== $row->post_type || 'inherit' !== $row->post_status || $parent_id !== $row->post_parent
			|| str_contains( strtolower( $row->post_name ), 'autosave' ) || wp_is_post_autosave( $post )
			|| $row->post_date_gmt <= '0000-00-00 00:00:00' || $row->post_date_gmt >= $cutoff
			|| ! outside_minimum( $row, boundary( $wpdb, $parent_id, $saved['revision_minimum'] ) )
			|| $wpdb->last_error || ! current_run( $saved, $lock ) ) {
			return false;
		}
		return null;
	};
	add_filter( 'pre_delete_post', $guard, PHP_INT_MAX, 2 );
	try {
		global $wpdb;
		return (bool) wp_delete_post_revision( $id ) && ! RestTools\stored_post( $id ) && ! $wpdb->last_error;
	} finally {
		remove_filter( 'pre_delete_post', $guard, PHP_INT_MAX );
	}
}

/** Only scheduled work deletes revisions. Administrative previews never reach here. */
function cleanup(): void {
	global $wpdb;
	if ( ! active() ) {
		return;
	}
	$lock = RestTools\lock_item( 'revision_retention', 0 );
	if ( is_wp_error( $lock ) ) {
		return;
	}
	try {
		$saved  = Connector\settings();
		$policy = choices( $saved, array() );
		$now    = time();
		if ( is_wp_error( $policy ) || ! current_run( $saved, $lock ) ) {
			return;
		}
		$plan = preview( $wpdb, $policy, $now );
		if ( null === $plan ) {
			return;
		}
		$deleted = 0;
		foreach ( $plan['items'] as $id => $parent_id ) {
			if ( ! current_run( $saved, $lock ) ) {
				return;
			}
			if ( remove_revision( $id, $parent_id, $plan['cutoff'], $saved, $lock ) ) {
				++$deleted;
			}
		}
		if ( current_run( $saved, $lock ) ) {
			$cursor = $plan['cursor'];
			update_option( RESULT, compact( 'now', 'deleted', 'cursor', 'policy' ), false );
		}
	} finally {
		RestTools\conditional_delete( $lock[0], $lock[1] );
	}
}

/** Part of the administrator's existing reviewed settings form. */
function render(): void {
	global $wpdb;
	$saved   = Connector\settings();
	$policy  = choices( $saved, array() );
	$invalid = is_wp_error( $policy );
	if ( is_wp_error( $policy ) ) {
		echo '<p>' . esc_html( $policy->get_error_message() ) . ' ' . esc_html__( 'Cleanup is paused. Correct the limits and explicitly select cleanup to enable it.', 'church-website-connector' ) . '</p>';
		$policy = array(
			'revision_retention' => false,
			'revision_days'      => valid_limits( $saved['revision_days'] ?? null, 1 ) ? $saved['revision_days'] : '',
			'revision_minimum'   => valid_limits( 1, $saved['revision_minimum'] ?? null ) ? $saved['revision_minimum'] : '',
		);
	}
	echo '<fieldset id="cwc-retention"><legend><strong>' . esc_html__( 'Revision retention', 'church-website-connector' ) . '</strong></legend>';
	echo '<p><label><input type="checkbox" name="revision_retention" value="1"' . checked( $policy['revision_retention'], true, false ) . '> ' . esc_html__( 'Manage page and post revisions and permanently delete eligible history daily', 'church-website-connector' ) . '</label></p>';
	echo '<p><label>' . esc_html__( 'Days to keep all revisions', 'church-website-connector' ) . ' <input type="number" required min="1" max="3650" name="revision_days" value="' . esc_attr( $policy['revision_days'] ) . '"></label></p>';
	echo '<p><label>' . esc_html__( 'Minimum ordinary revisions per page or post', 'church-website-connector' ) . ' <input type="number" required min="1" max="1000" name="revision_minimum" value="' . esc_attr( $policy['revision_minimum'] ) . '"></label></p>';
	if ( $invalid ) {
		echo '</fieldset>';
		return;
	}
	$count = $policy['revision_minimum'];
	$days  = $policy['revision_days'];
	echo '<p>' . esc_html( sprintf( 'For each page or post, cleanup keeps the newest %d %s, however old %s. It also keeps every revision from the last %d %s.', $count, 1 === $count ? 'revision' : 'revisions', 1 === $count ? 'it is' : 'they are', $days, 1 === $days ? 'day' : 'days' ) ) . '</p>';
	echo '<p>' . esc_html__( 'While enabled, this overrides fixed WordPress revision limits on save. Turning it off restores those limits on the next edit. Only revisions older than the age limit and outside the minimum can be deleted. Autosaves never count and are left alone. Independent cleaners such as WP Rocket can erase protected revisions. Check their settings separately.', 'church-website-connector' ) . '</p>';
	$last = get_option( RESULT, array() );
	if ( is_int( $last['now'] ?? null ) && is_int( $last['deleted'] ?? null ) ) {
		/* translators: 1: UTC timestamp, 2: number of revisions deleted. */
		echo '<p>' . esc_html( sprintf( __( 'Last completed cleanup at %1$s UTC. Number of revisions deleted was %2$d.', 'church-website-connector' ), gmdate( 'Y-m-d H:i:s', $last['now'] ), $last['deleted'] ) ) . '</p>';
	} else {
		echo '<p>' . esc_html__( 'No completed cleanup yet.', 'church-website-connector' ) . '</p>';
	}
	if ( $policy['revision_retention'] && ! active() ) {
		echo '<p>' . esc_html__( 'Retention paused. Review and save the website address and settings.', 'church-website-connector' ) . '</p>';
	} elseif ( active() && ! wp_next_scheduled( HOOK ) ) {
		echo '<p>' . esc_html__( 'Daily cleanup is not scheduled. Check WP-Cron and save the settings again.', 'church-website-connector' ) . '</p>';
	}
	if ( Connector\is_bound() ) {
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=church-website-connector&revision_preview=' . wp_create_nonce( HOOK ) . '#cwc-retention' ) ) . '">' . esc_html__( 'Preview the next batch using saved limits (read only, available while off)', 'church-website-connector' ) . '</a></p>';
		if ( isset( $_GET['revision_preview'] ) && is_string( $_GET['revision_preview'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['revision_preview'] ) ), HOOK ) ) {
			$plan = preview( $wpdb, $policy, time() );
			if ( null === $plan ) {
				echo '<p>' . esc_html__( 'Preview unavailable. Check the database connection.', 'church-website-connector' ) . '</p>';
			} else {
				/* translators: 1: revision count, 2: parent count, 3: UTC cutoff. */
				echo '<p>' . esc_html( sprintf( __( 'The next batch contains %1$d eligible revisions across %2$d pages or posts, all older than %3$s UTC. Each daily pass checks up to 100 old revisions and deletes at most 25.', 'church-website-connector' ), count( $plan['items'] ), count( array_unique( $plan['items'] ) ), $plan['cutoff'] ) ) . '</p>';
			}
		}
	}
	echo '</fieldset>';
}

add_filter( 'wp_post_revisions_to_keep', __NAMESPACE__ . '\\save_limit', PHP_INT_MAX );
add_filter( 'wp_page_revisions_to_keep', __NAMESPACE__ . '\\save_limit', PHP_INT_MAX );
add_action( 'add_option_' . Connector\SETTINGS, __NAMESPACE__ . '\\schedule' );
add_action( 'update_option_' . Connector\SETTINGS, __NAMESPACE__ . '\\schedule' );
add_action( 'admin_init', __NAMESPACE__ . '\\schedule' );
add_action( HOOK, __NAMESPACE__ . '\\cleanup' );

/** Apply the one-time legacy policy only to a validated binding. */
function migrate(): void {
	$old = Connector\settings();
	if ( isset( $old['revision_migrated'] ) || ! Connector\settings_are_bound( $old ) ) {
		return;
	}
	$policy = choices( array(), $old );
	if ( is_wp_error( $policy ) ) {
		return;
	}
	if ( ! isset( $old['revision_source'] ) ) {
		$policy['revision_retention'] = true;
		if ( 21 === $policy['revision_days'] && empty( $old['revision_days_explicit'] ) ) {
			$policy['revision_days'] = 32;
		}
	}
	Connector\save_reviewed_settings( $policy + $old, $old, Connector\current_identity() );
}
add_action( 'init', __NAMESPACE__ . '\\migrate', 1 );

/** Return effective limits and timing for authenticated project checks. */
function report(): array {
	$s    = Connector\settings();
	$next = wp_next_scheduled( HOOK );
	return array(
		'enabled'   => active(),
		'source'    => $s['revision_source'] ?? 'pending',
		'days'      => $s['revision_days'] ?? null,
		'minimum'   => $s['revision_minimum'] ?? null,
		'frequency' => 'daily',
		'next_utc'  => $next ? gmdate( 'c', $next ) : null,
		'reason'    => ! active() ? ( false === ( $s['revision_retention'] ?? null ) ? 'disabled' : 'invalid or unbound' ) : ( ! $next ? 'unscheduled' : '' ),
	);
}
