<?php
/**
 * Single-use, site and owner bound reviews.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\ReviewActions;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\RestTools as R;
defined( 'ABSPATH' ) || exit;

/**
 * Refuse an ambiguous change without exposing its source.
 *
 * @param string $message Public refusal reason.
 */
function conflict( string $message = 'The request is incomplete or the reviewed state changed. Review again.' ): \WP_Error {
	return R\error( 'review_conflict', $message, 409 );
}

/**
 * Preview proposed limits against the next cleanup batch.
 *
 * @param array $changes Requested fields.
 */
function retention( array $changes ): array|\WP_Error {
	global $wpdb;
	$old = C\settings();
	if ( ! $changes || array_diff( array_keys( $changes ), array( 'enabled', 'days', 'minimum' ) ) || ! current_user_can( 'manage_options' ) || ! C\settings_are_bound( $old ) ) {
		return conflict();
	}
	$mapped = array();
	foreach ( $changes as $key => $value ) {
		$mapped[ 'enabled' === $key ? 'revision_retention' : 'revision_' . $key ] = $value;
	}
	$policy = C\RevisionRetention\choices( $mapped, $old );
	if ( is_wp_error( $policy ) ) {
		return $policy;
	}
	if ( isset( $changes['enabled'] ) ) {
		$policy['revision_source'] = 'connector';
	}
	$batch = C\RevisionRetention\preview( $wpdb, $policy, time() );
	if ( null === $batch ) {
		return conflict();
	}
	return array(
		'before'              => C\RevisionRetention\report(),
		'after'               => $policy,
		'eligible_next_batch' => count( $batch['items'] ),
		'state'               => digest( array( $old, $batch['items'] ) ),
	);
}

/**
 * Bind a structured review to its exact values and types.
 *
 * @param mixed $value Review values.
 */
function digest( mixed $value ): string {
	return hash( 'sha256', maybe_serialize( $value ) );
}

/**
 * Compute the proposed change from the current saved state.
 *
 * @param string $type    Selected operation.
 * @param int    $id      WordPress target ID.
 * @param array  $changes Requested fields.
 */
function plan( string $type, int $id, array $changes ): array|\WP_Error {
	if ( ! current_user_can( 'manage_options' ) || ! C\is_bound() ) {
		return conflict();
	}
	return match ( $type ) {
		'retention'=>0 === $id ? retention( $changes ) : conflict(),
		'hook'=>C\ClassicHooks\plan( $id, $changes ),
		'expiry'=>C\PostExpiry\plan( $id, $changes ),
		'transcript'=>C\ListingTranscript\plan( $id, $changes ),
		default=>conflict(),
	};
}

/**
 * Stage one owner-bound review without modifying the target.
 *
 * @param mixed $input Validated ability arguments.
 */
function preview( $input ): array|\WP_Error {
	$check = C\PostTools\check( $input, array( 'target', 'task', 'changes' ) );
	if ( is_wp_error( $check ) ) {
		return $check;
	}
	$id      = $input['target'] ?? null;
	$task    = $input['task'] ?? null;
	$changes = $input['changes'] ?? null;
	if ( ! is_int( $id ) || $id < 0 || ! is_string( $task ) || ! is_array( $changes ) ) {
		return conflict();
	}
	$plan = plan( $task, $id, $changes );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	$saved = R\save_preview(
		array(
			'operation'  => 'review_' . $task,
			'kind'       => $task,
			'id'         => max( 1, $id ),
			'target'     => $id,
			'review'     => digest( $changes ),
			'changes'    => $changes,
			'state_hash' => digest( $plan ),
		)
	);
	return is_wp_error( $saved ) ? $saved : $saved + array(
		'task'     => $task,
		'target'   => $id,
		'site_url' => C\bound_site(),
	) + $plan;
}

/**
 * Rebuild and consume an approved review before writing.
 *
 * @param mixed $input Validated ability arguments.
 */
function apply( $input ): array|\WP_Error {
	$check = C\PostTools\check( $input, array( 'task', 'preview_token', 'approved', 'approve_php', 'approve_publication', 'approve_restore' ) );
	if ( is_wp_error( $check ) ) {
		return $check;
	}
	if ( true !== ( $input['approved'] ?? null ) ) {
		return conflict();
	}
	$saved = R\load_preview( $input['preview_token'] ?? null );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	$task = $saved['kind'];
	if ( ( $input['task'] ?? null ) !== $task ) {
		return conflict();
	}
	$id = $saved['target'] ?? -1;
	if ( ( $saved['operation'] ?? null ) !== 'review_' . $task || $id < 0 || ! hash_equals( $saved['review'], digest( $saved['changes'] ) ) ) {
		return conflict();
	}
	$lock = R\lock_item(
		match ( $task ) {
		'retention'=>'revision_retention',
		'hook'=>'classic_hook',
		default=>'post'},
		'hook' === $task ? 0 : $id
	);
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		$old  = C\settings();
		$plan = plan( $task, $id, $saved['changes'] );
		if ( is_wp_error( $plan ) || ! hash_equals( $saved['state_hash'], digest( $plan ) ) ) {
			return conflict();
		}
		foreach ( array( 'approve_php', 'approve_publication', 'approve_restore' ) as $key ) {
			if ( ! empty( $plan[ $key ] ) && true !== ( $input[ $key ] ?? null ) ) {
				return conflict( 'Missing separate approval for ' . $key );
			}
		}
		if ( ! R\consume_preview( $saved ) ) {
			return conflict();
		}
		$result = match ( $task ) {
			'retention'=>C\save_reviewed_settings( $plan['after'] + $old, $old, C\current_identity() ),
			'hook'=>C\ClassicHooks\commit( $id, $plan ),
			'expiry'=>C\PostExpiry\commit( $id, $plan ),
			'transcript'=>C\ListingTranscript\commit( $id, $plan ),
			default=>conflict(),
		};
		if ( 'retention' === $task && true === $result ) {
			C\RevisionRetention\schedule();
			$result = C\RevisionRetention\report();
			if ( $result['enabled'] !== (bool) $result['next_utc'] || ! C\settings_match( C\settings(), $plan['after'] ) ) {
				$result = conflict();
			}
		}
		R\audit( $saved, is_wp_error( $result ) ? 'failed' : 'updated' );
		return $result;
	} finally {
		R\conditional_delete( $lock[0], $lock[1] );
	}
}
