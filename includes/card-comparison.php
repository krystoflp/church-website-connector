<?php
/**
 * Operator evidence and ordinary copy checks.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\CardMigration;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\RestTools;
use Yoast\WP\Duplicate_Post\Permissions_Helper;

defined( 'ABSPATH' ) || exit;

const SIDES      = array( 'original', 'draft', 'both' );
const DIRECTIVES = array( 'object-src', 'script-src-elem', 'script-src-attr', 'script-src', 'style-src-elem', 'style-src-attr', 'style-src', 'img-src', 'font-src', 'connect-src', 'frame-src', 'worker-src', 'default-src', 'other', 'none' );
const REASONS    = array( 'external-origin', 'embedded-pdf-blocked', 'google-analytics-blocked', 'local-mapping', 'unsupported-local', 'missing-local', 'unavailable-local', 'inline', 'generated', 'restricted', 'script-error', 'page-unavailable', 'page-request', 'page-status', 'page-type', 'page-protection', 'page-preview', 'page-policy', 'page-signed-in', 'page-markup', 'page-embed', 'recording-mismatch', 'recording-layout', 'runner', 'interaction', 'paused', 'differences', 'state-changed' );

/**
 * Keep an unresolved difference across administrators and session expiry.
 *
 * @param array $job Saved pair with original dependency stamp and draft digest.
 */
function difference_key( array $job ): string {
	return 'church_connector_card_difference_' . hash( 'sha256', wp_json_encode( array( $job['site'], $job['page'], $job['draft'], $job['prior_stamp'] ?? $job['original'], $job['body'] ) ) );
}

/**
 * Accept a verified match only against the hold observed at grant time.
 *
 * @param array  $job Current comparison.
 * @param string $message Review instructions.
 */
function remember_match( array $job, string $message ): bool {
	$key  = difference_key( $job );
	$hold = RestTools\option_bytes( $key );
	if ( false === $hold || ( $job['difference'] ?? null ) !== $hold ) {
		return false;
	}
	unset( $job['difference'], $job['diagnostics'] );
	return remember( $job, 'review required', $message ) && ( null === $hold || RestTools\conditional_delete( $key, $hold ) );
}

/**
 * Close only the named attempt. Never persist a client message, URI or proof.
 *
 * @param array $job Current locked review.
 * @param array $input Session-bound report.
 */
function incomplete( array $job, array $input ): array|\WP_Error {
	$rows = $input['diagnostics'] ?? null;
	if ( 'comparing' !== $job['status'] || ! isset( $job['pair_id'], $job['render'] ) || ! empty( $job['operator'] )
		|| ( $input['draft_id'] ?? null ) !== $job['draft'] || ( $input['pair_id'] ?? null ) !== $job['pair_id']
		|| ! is_array( $rows ) || ! array_is_list( $rows ) || ! $rows || count( $rows ) > 12
		|| array_diff( array_keys( $input ), array( 'site_url', 'id', 'operation', 'session', 'draft_id', 'pair_id', 'diagnostics' ) ) ) {
		return RestTools\error( 'migration_attempt', 'Check the current page pair and comparison attempt.', 409 );
	}
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || 3 !== count( $row ) || ! in_array( $row['side'] ?? null, SIDES, true )
			|| ! in_array( $row['directive'] ?? null, DIRECTIVES, true ) || ! in_array( $row['category'] ?? null, REASONS, true )
			|| ( 'embedded-pdf-blocked' === $row['category'] && ( ! isset( $job['sections'] ) || 'object-src' !== $row['directive'] || 'both' === $row['side'] ) )
			|| ( 'google-analytics-blocked' === $row['category'] && ( 'script-src-elem' !== $row['directive'] || 'both' === $row['side'] ) ) ) {
			return RestTools\error( 'migration_diagnostic', 'Use the supported comparison categories only.' );
		}
	}
	if ( in_array( 'differences', array_column( $rows, 'category' ), true ) ) {
		// A fresh value prevents an older parallel match clearing a later finding.
		$name = difference_key( $job );
		$hold = bin2hex( random_bytes( 16 ) );
		update_option( $name, $hold, false );
		if ( RestTools\option_bytes( $name ) !== $hold ) {
			return RestTools\error( 'migration_storage', 'Could not confirm the difference record. Keep this pair on hold and repeat the comparison.', 409 );
		}
	}
	$key = $job['render'];
	unset( $job['render'], $job['pair_id'], $job['comparison'], $job['evidence'] );
	$job['diagnostics'] = $rows;
	$message            = sprintf( '%s, %s, %s. Check the private report and resume after correction. No approval recorded.', $rows[0]['side'], $rows[0]['directive'], $rows[0]['category'] );
	if ( in_array( 'google-analytics-blocked', array_column( $rows, 'category' ), true ) ) {
		$message .= ' Google Analytics was blocked. Any captures are supplementary and cannot confirm the full page.';
	}
	if ( in_array( 'recording-layout', array_column( $rows, 'category' ), true ) ) {
		$message .= ' Supplementary layout only. Player rendering, playback and keyboard access remain unverified. No transfer approval.';
	}
	if ( ! remember( $job, 'incomplete', $message ) ) {
		return RestTools\error( 'migration_storage', 'Check the native comparison status before resuming.', 409 );
	}
	delete_transient( $key );
	return status();
}

/**
 * Validate both directions of a saved copy without changing Yoast metadata.
 *
 * @param int $page Published page.
 * @param int $draft Saved conversion.
 */
function relationship( int $page, int $draft ): string|\WP_Error {
	foreach ( array( $page, $draft ) as $id ) {
		foreach ( array( '_dp_is_rewrite_republish_copy', '_dp_has_rewrite_republish_copy', Connector\YoastRepublish\MANAGED ) as $key ) {
			if ( metadata_exists( 'post', $id, $key ) ) {
				return RestTools\error( 'migration_rewrite', 'A rewrite relationship exists. Review it in Yoast and choose an ordinary draft. Do not unlink.', 409 );
			}
		}
		if ( in_array( Connector\YoastRepublish\job( $id )['state'] ?? '', array( 'draft', 'scheduled', 'paused' ), true ) ) {
			return RestTools\error( 'migration_schedule', 'Review the outstanding rewrite schedule before comparing.', 409 );
		}
	}
	$parents = get_post_meta( $draft, '_dp_original', false );
	if ( ! $parents ) {
		return 'independent';
	}
	if ( array( (string) $page ) !== $parents || metadata_exists( 'post', $page, '_dp_original' ) ) {
		return RestTools\error( 'migration_relationship', 'Draft original is different or ambiguous. Select the ordinary copy of the published page.', 409 );
	}
	$provider = Connector\DuplicatePost\status();
	if ( 'ready' !== $provider['state'] || array_diff( array( 'is_rewrite_and_republish_copy', 'get_rewrite_and_republish_copy_id' ), get_class_methods( Permissions_Helper::class ) ) ) {
		return RestTools\error( 'migration_provider', 'Cannot verify Yoast Duplicate Post copy. ' . $provider['message'] . ' Restore compatible Yoast support before comparison.', 409 );
	}
	$helper = new Permissions_Helper();
	$copy   = get_post( $draft );
	$parent = $copy ? duplicate_post_get_original( $draft ) : null;
	if ( ! $parent instanceof \WP_Post || $parent->ID !== $page || $helper->is_rewrite_and_republish_copy( $copy )
		|| $helper->get_rewrite_and_republish_copy_id( $parent ) ) {
		return RestTools\error( 'migration_ambiguous', 'Yoast cannot confirm this ordinary copy. Check the original and rewrite records.', 409 );
	}
	return 'ordinary';
}

/**
 * Keep failures separate from any existing review.
 *
 * @param \WP_Error $error Reason.
 * @param array     $input Request.
 */
function report_failure( \WP_Error $error, array $input ): void {
	$row = array(
		'page'    => $input['id'],
		'draft'   => $input['draft_id'] ?? 0,
		'code'    => $error->get_error_code(),
		'message' => $error->get_error_message(),
	);
	set_transient( key_name() . '_error', $row, 900 );
}

/** Offer capture only to the administrator who owns the current review. */
function operator_notice(): void {
	$error = get_transient( key_name() . '_error' );
	if ( $error ) {
		echo '<p role="alert">' . esc_html( sprintf( 'Page %d, draft %d — %s. %s', $error['page'], $error['draft'], $error['code'], $error['message'] ) ) . '</p>';
	}
	$job = get_transient( key_name() );
	if ( ! in_array( status()['status'], array( 'draft approval', 'comparing' ), true ) || ! isset( $job['session'], $job['body'] ) || isset( $job['pair_id'] ) || isset( $job['sections'] )
		|| ! allowed( array( 'site_url' => Connector\bound_site() ) ) || ! current( $job ) ) {
		return;
	}
	wp_enqueue_script( 'churchweb-compare', plugins_url( '../assets/card-comparison.js', __FILE__ ), array(), Connector\VERSION, true );
	echo '<div id="churchweb-compare" data-nonce="' . esc_attr( wp_create_nonce( 'churchweb_compare_' . $job['session'] ) ) . '"><button type="button" class="button">Compare migration</button></div>';
}

/**
 * Validate a bounded manifest. Raw images and page text stay with the operator.
 *
 * @param array $job Active review.
 * @param array $input Submitted proof and capture records.
 */
function record_pair( array $job, array $input ): array|\WP_Error {
	$rows = $input['rows'] ?? null;
	if ( 'comparing' !== $job['status'] || empty( $job['operator'] ) || ! current( $job ) || get_transient( $job['render'] )
		|| ! is_string( $input['proof'] ?? null ) || ! hash_equals( hash_hmac( 'sha256', $job['render'], wp_salt() ), $input['proof'] )
		|| true !== ( $input['checked'] ?? false ) || ! is_array( $rows ) || array_keys( $rows ) !== $job['operator'] ) {
		return RestTools\error( 'migration_capture', 'Incomplete or stale comparison. Repeat both captures and manual checks.', 409 );
	}
	foreach ( $rows as $width => $row ) {
		if ( ! is_array( $row ) || array_keys( $row ) !== array( 'original', 'draft', 'section', 'measurements' )
			|| ! array_all( $row, static fn( $hash ) => is_string( $hash ) && preg_match( '/^[0-9a-f]{64}$/D', $hash ) )
			|| $row['original'] !== $row['draft'] ) {
			return RestTools\error( 'migration_difference', 'Paired pixels or measurements incomplete. Review differences and repeat.', 409 );
		}
	}
	$record            = array(
		'page'     => $job['page'],
		'draft'    => $job['draft'],
		'body'     => $job['body'],
		'original' => $job['original'],
		'rows'     => $rows,
		'checked'  => true,
		'expires'  => $job['expires'],
	);
	$job['comparison'] = hash( 'sha256', (string) wp_json_encode( $record ) );
	$job['evidence']   = $record + array( 'comparison_sha256' => $job['comparison'] );
	return remember_match( $job, 'Review the private capture files against the evidence before approving.' ) ? $job['evidence'] : RestTools\error( 'migration_storage', 'Could not save comparison. Resume again.', 409 );
}

/** Require a session-specific WordPress nonce and administrator permission. */
function capture(): void {
	if ( ! allowed( array( 'site_url' => Connector\bound_site() ) ) ) {
		wp_send_json_error( 'Review unavailable. Check permissions and resume.', 403 );
	}
	$lock = RestTools\lock_item( 'card_review', get_current_user_id() );
	if ( is_wp_error( $lock ) ) {
		wp_send_json_error( 'Review busy.', 409 );
	}
	try {
		$result = operator_request();
	} finally {
		RestTools\conditional_delete( $lock[0], $lock[1] );
	}
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( $result->get_error_message(), $result->get_error_data()['status'] ?? 409 );
	}
	wp_send_json_success( $result );
}

/**
 * Read the session after claiming the lock. Release it before sending JSON.
 */
function operator_request(): array|\WP_Error {
	$job = get_transient( key_name() );
	if ( ! isset( $job['session'] ) || isset( $job['pair_id'] ) || isset( $job['sections'] ) || 'inactive' === status()['status']
		|| ! check_ajax_referer( 'churchweb_compare_' . $job['session'], 'nonce', false ) || ! current( $job ) ) {
		return RestTools\error( 'migration_capture', 'Review unavailable. Check permissions and resume.', 403 );
	}
	$raw   = sanitize_text_field( wp_unslash( $_POST['manifest'] ?? '' ) );
	$input = strlen( $raw ) <= 16384 ? json_decode( $raw, true, 6 ) : null;
	if ( ! is_array( $input ) ) {
		return RestTools\error( 'migration_manifest', 'Invalid capture request.', 400 );
	}
	if ( isset( $input['widths'] ) ) {
		$widths = $input['widths'];
		if ( ! in_array( $job['status'], array( 'draft approval', 'comparing' ), true )
			|| ! is_array( $widths ) || ! array_is_list( $widths ) || count( $widths ) > 32
			|| ! array_all( $widths, static fn( $w ) => is_int( $w ) && $w >= 240 && $w <= 3000 )
			|| array_diff( array( 320, 390, 766, 767, 768, 1023, 1024, 1025, 1440 ), $widths ) ) {
			return RestTools\error( 'migration_widths', 'Check the review and required widths.', 409 );
		}
		sort( $widths );
		$job['operator'] = array_values( array_unique( $widths ) );
		$result          = render_grant( $job );
		if ( ! is_wp_error( $result ) ) {
			$result['section'] = $job['section'];
		}
	} else {
		$result = record_pair( $job, $input );
	}
	return $result;
}
add_action( 'wp_ajax_churchweb_compare', __NAMESPACE__ . '\\capture' );

/**
 * Check the exact revision and retained manual decision again at transfer.
 *
 * @param array    $job Saved review.
 * @param \WP_Post $page Original page.
 */
function approved_removal( array $job, \WP_Post $page ): bool {
	$decision = $job['accepted_removal'] ?? array();
	return ! empty( $decision['revision_id'] ) && Connector\PageBody\revision_matches( $decision['revision_id'], $page )
		&& get_option( 'churchweb_removal_' . $job['comparison'] ) === $decision
		&& get_current_user_id() === $decision['actor'] && $decision['pair_id'] === $job['pair_id']
		&& $decision['receipt'] === $job['receipt'] && $decision['saved_hash'] === $job['saved_hash'];
}

/**
 * Record a trusted administrator's complete aligned comparison. Never an automatic match.
 *
 * @param array $job Current protected render.
 * @param array $input Exact reviewed evidence.
 */
function accept_removal( array $job, array $input ): array|\WP_Error {
	$error  = RestTools\error( 'migration_difference', 'Review the exact empty headings, displacement, complete evidence and matching recovery revision. Keep unresolved differences on hold.', 409 );
	$checks = $input['checks'] ?? array();
	$widths = $input['widths'] ?? array();
	$page   = get_post( $job['page'] );
	if ( 'comparing' !== $job['status'] || ! isset( $job['sections'], $job['receipt'], $job['render'], $job['pair_id'], $job['saved_hash'] )
		|| ! empty( $job['operator'] ) || ! $page || ! current( $job ) || get_transient( $job['render'] )
		|| ! hash_equals( hash_hmac( 'sha256', $job['render'], wp_salt() ), $input['render_proof'] ?? '' )
		|| ( $input['pair_id'] ?? null ) !== $job['pair_id'] || ( $input['draft_id'] ?? null ) !== $job['draft']
		|| ! RestTools\valid_digest( $input['comparison_sha256'] ?? null ) || ! is_int( $input['revision_id'] ?? null )
		|| ! Connector\PageBody\revision_matches( $input['revision_id'], $page )
		|| empty( $job['remove'] ) || $job['remove'] !== $job['sections'] || ( $input['remove'] ?? null ) !== $job['remove']
		|| ! in_array( $input['shift'] ?? null, array( -20, 0 ), true ) || true !== ( $input['approved'] ?? null ) || true !== ( $input['editor_verified'] ?? null )
		|| true !== ( $input['aligned'] ?? null ) || ! empty( $input['diagnostics'] ) || isset( $input['matched'] ) || isset( $input['accept_risks'] )
		|| ! is_array( $checks ) || count( $checks ) !== count( CHECK_RISKS ) || array_diff_key( CHECK_RISKS, $checks ) || array_diff( $checks, array( 'passed' ) )
		|| ! is_array( $widths ) || ! array_is_list( $widths ) || count( $widths ) !== count( array_unique( $widths ) )
		|| array_diff( array( 1440, 1026, 1025, 1024, 1023, 770, 769, 768, 767, 766, 601, 600, 599, 390, 320 ), $widths ) ) {
		return $error;
	}
	$origin = Connector\SectionMigration\original( $job );
	if ( is_wp_error( $origin ) ) {
		return $error;
	}
	$body = $page->post_content;
	foreach ( array_reverse( $origin['rows'] ) as $row ) {
		if ( 'headline' !== $row['section']['assessment']['family'] || 'empty' !== $row['section']['assessment']['route'] ) {
			return $error;
		}
		$body = substr_replace( $body, '', $row['start'], $row['end'] - $row['start'] );
	}
	if ( 0 === $input['shift'] ) {
		$repair = heading_space( $job, $origin );
		if ( ! $repair || $repair['prior'] !== $body ) {
			return $error;
		}
		$body = $repair['content'];
	}
	if ( hash( 'sha256', $body ) !== $job['body'] || ( $job['difference'] ?? null ) !== RestTools\option_bytes( difference_key( $job ) ) ) {
		return $error;
	}
	$decision                = array_intersect_key( $job, array_flip( array( 'site', 'page', 'draft', 'actor', 'receipt', 'pair_id', 'original', 'before', 'body', 'saved_hash', 'results', 'remove' ) ) )
		+ array_intersect_key( $input, array_flip( array( 'revision_id', 'shift', 'widths', 'checks', 'comparison_sha256' ) ) );
	$decision['time']        = time();
	$job['accepted_removal'] = $decision;
	$job['comparison']       = hash( 'sha256', wp_json_encode( $decision ) );
	if ( ! add_option( 'churchweb_removal_' . $job['comparison'], $decision, '', false ) || ! approved_removal( $job, $page ) ) {
		return $error;
	}
	$hold = $job['difference'];
	unset( $job['difference'], $job['render'] );
	return remember( $job, 'awaiting approval', 'Manual removal decision recorded. Require separate publication authority and a fresh transfer preview.' )
		&& ( null === $hold || RestTools\conditional_delete( difference_key( $job ), $hold ) ) ? status() : $error;
}
