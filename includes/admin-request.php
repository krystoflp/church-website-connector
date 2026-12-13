<?php
/**
 * Request checks shared by administrator forms and authenticated AJAX.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\AdminRequest;

defined( 'ABSPATH' ) || exit;

/** Match the transport method exactly. Normalising a malformed value could admit a different request. */
function is_post(): bool {
	return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
}

/**
 * Check the form method and field type. The caller must still verify the action nonce.
 *
 * @param bool $has_nonce Whether the expected POST field contains a string.
 */
function require_form( bool $has_nonce ): void {
	if ( ! is_post() ) {
		wp_die( esc_html__( 'Submit the form from the WordPress administration screen.', 'church-website-connector' ), '', array( 'response' => 405 ) );
	}
	if ( ! $has_nonce ) {
		wp_die( esc_html__( 'Reload the form and try again.', 'church-website-connector' ), '', array( 'response' => 403 ) );
	}
}

/**
 * Read a decimal post ID without stripping invalid characters or saturating at PHP_INT_MAX.
 *
 * @param array  $input WordPress form fields.
 * @param string $field Name of the ID field.
 * @return int|null Positive ID, zero for an explicitly cleared field, or null for invalid input.
 */
function post_id( array $input, string $field ): ?int {
	$raw = $input[ $field ] ?? null;
	if ( '' === $raw ) {
		return 0;
	}
	if ( ! is_string( $raw ) || ! ctype_digit( $raw ) ) {
		return null;
	}
	$id = (int) $raw;
	return $id > 0 && ltrim( $raw, '0' ) === (string) $id ? $id : null;
}

/**
 * Only forward an HTTP error status to the WordPress response handler.
 *
 * @param \WP_Error $error Failure returned by the administrator action.
 * @return int A client or server error code, defaulting to 400 for missing or invalid data.
 */
function error_status( \WP_Error $error ): int {
	$data   = $error->get_error_data();
	$status = is_array( $data ) ? ( $data['status'] ?? null ) : null;
	return is_int( $status ) && $status >= 400 && $status <= 599 ? $status : 400;
}
