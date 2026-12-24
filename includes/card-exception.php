<?php
/**
 * An administrator may accept unavailable visual evidence for one saved card transfer.
 * Keep that decision separate from comparison evidence and publication authority.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\CardMigration;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\PageBody;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

const CHECK_RISKS = array(
	'appearance'    => 'Spacing, images or surrounding content may differ across screen sizes.',
	'behaviour'     => 'Keyboard activation, hover or the clickable area may fail.',
	'accessibility' => 'Link names, focus, contrast or reflow may be inadequate.',
	'destinations'  => 'Visitors may reach an unavailable or unintended page.',
);
const OUTCOMES    = array( 'passed', 'failed', 'unavailable' );

/**
 * Recheck dependencies, permission, markers, state and the public address.
 *
 * @param array $job Current review.
 * @param array $review Fresh transfer, including both saved bodies.
 */
function exception_context( array $job, array $review ): array|\WP_Error {
	if ( ! empty( $job['remove'] ) || null !== RestTools\option_bytes( difference_key( $job ) ) ) {
		return RestTools\error( 'migration_exception_difference', 'Resolve known differences with a full matching comparison before continuing.', 409 );
	}
	$change = $review['change'];
	$marker = get_post_meta( $job['draft'], '_churchweb_card_review', true );
	if ( ! allowed( array( 'site_url' => Connector\bound_site() ) ) || ! PageBody\can_publish()
		|| Connector\current_identity() !== $job['site'] || get_current_user_id() !== $job['actor'] || $job['expires'] <= time()
		|| $job['page'] !== $review['id'] || $job['draft'] !== $change['source']['id']
		|| ! is_ssl() || ! str_starts_with( (string) $change['public_url'], home_url( '/' ) )
		|| ( isset( $job['receipt'] ) ? ( $marker['receipt'] ?? null ) !== $job['receipt'] : metadata_exists( 'post', $job['draft'], '_churchweb_card_review' ) )
		|| ! current( $job ) ) {
		return RestTools\error( 'migration_exception_state', 'Read both pages and recheck the administrator, relationship and dependencies.', 409 );
	}
	$risks = array();
	foreach ( CHECK_RISKS as $name => $risk ) {
		if ( 'passed' !== $job['checks'][ $name ] ) {
			$risks[ $name ] = $risk;
		}
	}
	if ( in_array( 'embedded-pdf-blocked', array_column( $job['diagnostics'] ?? array(), 'category' ), true ) ) {
		$risks['document'] = 'Embedded PDF rendering was unavailable. Verify the document and download separately.';
	}
	if ( in_array( 'google-analytics-blocked', array_column( $job['diagnostics'] ?? array(), 'category' ), true ) ) {
		$risks['analytics'] = 'Google Analytics was blocked. The captures cannot verify its effects or tracking behaviour.';
	}
	return array(
		'site_url'      => Connector\bound_site(),
		'administrator' => $job['actor'],
		'section'       => $job['section'],
		'relationship'  => $job['link'] ?? 'independent',
		'expires'       => $job['expires'],
		'verified'      => array( 'Saved pair and dynamic sources', 'Copy relationship', 'Edit and publication permissions', 'Revision support and transfer size' ),
		'editor'        => 'Saved conversion verified by the reviewer.',
		'checks'        => $job['checks'],
		'diagnostics'   => $job['diagnostics'] ?? array(),
		'risks'         => $risks,
		'recovery'      => 'Require an exact recovery revision before saving. Check both pages and fresh and cached public output afterwards.',
		'transfer'      => $review,
	);
}

/**
 * Bind the risk assessment to this blog, dependencies, environment and exact change.
 *
 * @param array $job Current review.
 * @param array $context Fresh assessment.
 */
function exception_binding( array $job, array $context ): string {
	return hash( 'sha256', wp_json_encode( array( get_current_blog_id(), $job['site'], $job['original'], $job['body'], $context ) ) );
}

/**
 * Require both writes, even after an interrupted request or failed rollback.
 *
 * @param array $job Saved decision.
 */
function decision_recorded( array $job ): bool {
	$bytes  = RestTools\option_bytes( RestTools\AUDIT );
	$rows   = is_string( $bytes ) ? maybe_unserialize( $bytes ) : null;
	$digest = hash( 'sha256', $job['decision_id'] );
	return is_array( $rows ) && array_any(
		$rows,
		static fn( $row ) => 'accept_card_exception' === ( $row['operation'] ?? null ) && 'completed' === ( $row['result'] ?? null )
			&& ( $row['decision_hash'] ?? null ) === $digest && ( $row['binding'] ?? null ) === $job['binding']
	);
}

/**
 * Offer a choice without a transfer token. Only a separate request may accept it.
 *
 * @param array $job Locked, session-bound saved pair.
 * @param array $input Assessment or explicit risk decision.
 */
function exception_operation( array $job, array $input ): array|\WP_Error {
	$offer = 'assess_exception' === $input['operation'];
	$keys  = $offer ? array( 'checks', 'editor_verified' ) : array( 'decision_id', 'approved', 'accept_risks', 'recovery' );
	if ( array_diff( array_keys( $input ), array( 'site_url', 'id', 'operation', 'session', 'draft_id', 'state_hash', 'draft_hash' ), $keys )
		|| ( $input['draft_id'] ?? null ) !== $job['draft'] || ! isset( $job['actor'], $job['body'], $input['draft_hash'] )
		|| isset( $job['comparison'] ) ) {
		return RestTools\error( 'migration_exception_pair', 'Select the exact saved conversion, current hashes and one review route.', 409 );
	}
	if ( $offer ) {
		$checks = $input['checks'] ?? null;
		if ( ! in_array( $job['status'], array( 'draft approval', 'incomplete', 'exception proposed' ), true )
			|| true !== ( $input['editor_verified'] ?? null ) || ! is_array( $checks )
			|| array_diff_key( CHECK_RISKS, $checks ) || array_diff_key( $checks, CHECK_RISKS )
			|| ! array_all( $checks, static fn( $value ) => in_array( $value, OUTCOMES, true ) )
			|| 'unavailable' !== $checks['appearance'] || in_array( 'differences', array_column( $job['diagnostics'] ?? array(), 'category' ), true ) ) {
			return RestTools\error( 'migration_exception_checks', 'Verify the saved conversion, report each check and use this route only for unavailable visual evidence.', 409 );
		}
		$job['checks'] = $checks;
	} elseif ( 'exception proposed' !== $job['status'] || ( $input['decision_id'] ?? null ) !== $job['decision_id']
		|| true !== ( $input['approved'] ?? null ) || true !== ( $input['accept_risks'] ?? null ) || true !== ( $input['recovery'] ?? null ) ) {
		return RestTools\error( 'migration_exception_approval', 'Review the assessment, confirm recovery and explicitly accept the outstanding risks for this transfer.', 409 );
	}

	$state = PostTools\snapshot( $job['page'], 'page', true );
	if ( is_wp_error( $state ) || ( $input['state_hash'] ?? null ) !== $state['review']['state_hash'] ) {
		return RestTools\error( 'migration_exception_page', 'Read the published page again before reviewing.', 409 );
	}
	$plan = PageBody\inspect_transfer(
		$state,
		array(
			'source_id'         => $job['draft'],
			'source_state_hash' => $input['draft_hash'],
		)
	);
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	$context = exception_context( $job, $plan['review'] );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	$binding = exception_binding( $job, $context );
	if ( $offer ) {
		$job['decision_id'] = bin2hex( random_bytes( 32 ) );
		$job['binding']     = $binding;
		$message            = 'Show the exact body replacement, checks and risks. Keep the hold and resume comparison, or explicitly accept the uncertainty for a separate transfer preview. No publication approval.';
		return remember( $job, 'exception proposed', $message ) ? $context + array(
			'decision_id' => $job['decision_id'],
			'message'     => $message,
		) : RestTools\error( 'migration_exception_storage', 'Could not save the assessment.', 409 );
	}
	if ( $binding !== $job['binding'] ) {
		return RestTools\error( 'migration_exception_changed', 'The assessment changed. Reassess and review the risks again.', 409 );
	}
	$row                 = array(
		'time_utc'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'user_id'       => get_current_user_id(),
		'kind'          => 'page',
		'id'            => $job['page'],
		'draft'         => $job['draft'],
		'site'          => Connector\identity_fingerprint( $job['site'] ),
		'page_hash'     => $input['state_hash'],
		'draft_hash'    => $input['draft_hash'],
		'binding'       => $binding,
		'decision_hash' => hash( 'sha256', $job['decision_id'] ),
		'checks'        => $job['checks'],
		'diagnostics'   => $context['diagnostics'],
		'operation'     => 'accept_card_exception',
		'result'        => 'completed',
	);
	$accepted            = $job;
	$accepted['status']  = 'exception accepted';
	$accepted['message'] = 'Risk decision only. Preview the exact transfer and obtain separate publication approval.';
	if ( ! remember( $accepted, $accepted['status'], $accepted['message'] ) || get_transient( key_name() ) !== $accepted ) {
		return RestTools\error( 'migration_exception_storage', 'Could not verify the saved decision. No completion recorded.', 409 );
	}
	if ( ! RestTools\append_audit( RestTools\AUDIT, $row ) ) {
		remember( $job, $job['status'], $job['message'] );
		return RestTools\error( 'migration_exception_storage', 'Check the decision record before continuing. No transfer preview issued.', 409 );
	}
	$result = status();
	return 'exception accepted' === $result['status'] ? $result + array( 'migration_exception' => $job['decision_id'] )
		: RestTools\error( 'migration_exception_storage', 'Recheck the saved decision and activity record before continuing.', 409 );
}

/**
 * Rebuild the reviewed decision at preview, apply and the final write boundary.
 *
 * @param array  $review Fresh page transfer review.
 * @param string $id Opaque decision reference, never evidence of comparison.
 */
function accepted_exception( array $review, string $id ): array|\WP_Error {
	$job   = get_transient( key_name() );
	$error = RestTools\error( 'migration_exception_stale', 'No matching current risk decision. Review the exact transfer and its checks again.', 409 );
	if ( 'exception accepted' !== ( $job['status'] ?? null ) || $id !== $job['decision_id'] || ! decision_recorded( $job ) ) {
		return $error;
	}
	$context = exception_context( $job, $review );
	if ( is_wp_error( $context ) || exception_binding( $job, $context ) !== $job['binding'] ) {
		return $error;
	}
	unset( $context['transfer'] );
	return $context + array( 'risks_accepted' => true );
}
