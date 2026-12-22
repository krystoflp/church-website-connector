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
	if ( ! in_array( status()['status'], array( 'draft approval', 'comparing' ), true ) || ! isset( $job['session'], $job['body'] )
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
	return remember( $job, 'review required', 'Review the private capture files against the evidence before approving.' ) ? $job['evidence'] : RestTools\error( 'migration_storage', 'Could not save comparison. Resume again.', 409 );
}

/** Require a session-specific WordPress nonce and administrator permission. */
function capture(): void {
	$job = get_transient( key_name() );
	if ( ! isset( $job['session'] ) || 'inactive' === status()['status'] || ! allowed( array( 'site_url' => Connector\bound_site() ) )
		|| ! check_ajax_referer( 'churchweb_compare_' . $job['session'], 'nonce', false ) || ! current( $job ) ) {
		wp_send_json_error( 'Review unavailable. Check permissions and resume.', 403 );
	}
	$raw   = sanitize_text_field( wp_unslash( $_POST['manifest'] ?? '' ) );
	$input = strlen( $raw ) <= 16384 ? json_decode( $raw, true, 6 ) : null;
	if ( ! is_array( $input ) ) {
		wp_send_json_error( 'Invalid capture request.', 400 );
	}
	if ( isset( $input['widths'] ) ) {
		$widths = $input['widths'];
		if ( ! in_array( $job['status'], array( 'draft approval', 'comparing' ), true )
			|| ! is_array( $widths ) || ! array_is_list( $widths ) || count( $widths ) > 32
			|| ! array_all( $widths, static fn( $w ) => is_int( $w ) && $w >= 240 && $w <= 3000 )
			|| array_diff( array( 320, 390, 766, 767, 768, 1023, 1024, 1025, 1440 ), $widths ) ) {
			wp_send_json_error( 'Check the review and required widths.', 409 );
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
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( $result->get_error_message(), 409 );
	}
	wp_send_json_success( $result );
}
add_action( 'wp_ajax_churchweb_compare', __NAMESPACE__ . '\\capture' );
