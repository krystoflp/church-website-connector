<?php
/**
 * Site-bound standing approval for a recurring single-PDF post.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\RoutineNotices;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\PostFiles;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

const OPTION = 'church_connector_notice_reference';

const BOOKKEEPING = array( '_edit_last', '_edit_lock', '_encloseme', '_pingme', '_wp_old_slug', '_dp_original' );

/**
 * Read the editorial settings which determine how the post is edited and listed.
 *
 * @param int $id WordPress post ID.
 */
function design( int $id ): array|\WP_Error {
	wp_cache_delete( $id, 'post_meta' );
	$terms = wp_get_object_terms( $id, get_object_taxonomies( 'post' ), array( 'fields' => 'tt_ids' ) );
	if ( is_wp_error( $terms ) ) {
		return $terms;
	}
	sort( $terms, SORT_NUMERIC );
	$meta = get_post_meta( $id );
	// Core editor and publication bookkeeping and Yoast copy provenance vary between individual posts.
	$meta = array_diff_key( $meta, array_flip( BOOKKEEPING ) );
	unset( $meta['_thumbnail_id'] );
	ksort( $meta );
	return array(
		'theme'        => get_stylesheet(),
		'template'     => get_page_template_slug( $id ),
		'terms'        => $terms,
		'has_featured' => (bool) get_post_thumbnail_id( $id ),
		'meta_hash'    => hash( 'sha256', maybe_serialize( $meta ) ),
	);
}

/**
 * Capture the exact published reference chosen by the administrator.
 *
 * @param int           $id   Published reference post ID.
 * @param \WP_Post|null $post Exact stored row used for this reference.
 */
function reference( int $id, ?\WP_Post &$post = null ): array|\WP_Error {
	$post = RestTools\stored_post( $id );
	if ( ! $post || 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password || ! current_user_can( 'edit_post', $id ) ) {
		return RestTools\error( 'notice_reference', 'Choose a public, published notice you can edit.', 409 );
	}
	$design = design( $id );
	if ( is_wp_error( $design ) ) {
		return $design;
	}
	return array(
		'id'          => $id,
		'site'        => Connector\identity_fingerprint( Connector\current_identity() ),
		'design'      => $design,
		'source_hash' => hash( 'sha256', wp_json_encode( array( $post->post_title, $post->post_content, $post->post_excerpt, get_post_thumbnail_id( $id ) ) ) ),
	);
}

/** Show the optional reference in its own administrator form. */
function render_settings(): void {
	$policy = get_option( OPTION, array() );
	echo '<h2>' . esc_html__( 'Routine weekly notices', 'church-website-connector' ) . '</h2>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="church_connector_notice_reference">';
	wp_nonce_field( 'notice_reference_' . hash( 'sha256', maybe_serialize( array( $policy, Connector\current_identity() ) ) ) );
	echo '<label for="cwc-reference">' . esc_html__( 'Published reference post ID', 'church-website-connector' ) . '</label> ';
	echo '<input id="cwc-reference" type="number" name="reference_id" min="1" step="1" value="' . esc_attr( (string) ( $policy['id'] ?? '' ) ) . '">';
	echo '<p>' . esc_html__( 'Choose a weekly notice whose editing behaviour, PDF and listing placement you have verified. Saving enables standing approval for matching drafts when the current request authorises immediate publication. Clear the field and save to turn this off.', 'church-website-connector' ) . '</p>';
	submit_button( __( 'Save notice reference', 'church-website-connector' ), 'secondary', 'save_notice_reference', false );
	echo '</form>';
}

/** Save the opt-in only from the bound site's administrator form. */
function save_settings(): void {
	if ( ! current_user_can( 'manage_options' ) || ! Connector\is_bound() ) {
		wp_die( 'Open the settings on the bound website as an administrator.', '', array( 'response' => 403 ) );
	}
	$previous = get_option( OPTION, array() );
	check_admin_referer( 'notice_reference_' . hash( 'sha256', maybe_serialize( array( $previous, Connector\current_identity() ) ) ) );
	$value = isset( $_POST['reference_id'] ) && is_string( $_POST['reference_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reference_id'] ) ) : null;
	if ( '' === $value ) {
		$policy = array();
		$saved  = ! $previous || RestTools\conditional_delete( OPTION, $previous );
	} else {
		if ( ! is_string( $value ) || ! ctype_digit( $value ) || (int) $value < 1 ) {
			wp_die( 'Enter a positive reference post ID.', '', array( 'response' => 400 ) );
		}
		$policy = reference( (int) $value );
		if ( is_wp_error( $policy ) ) {
			wp_die( esc_html( $policy->get_error_message() ), '', array( 'response' => 409 ) );
		}
		$policy['approval_id'] = wp_generate_uuid4();
		if ( $previous ) {
			global $wpdb;
			// Compare the administrator's reviewed option, including its unique approval ID.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An atomic comparison prevents a concurrent settings save from overwriting a revocation.
			$saved = 1 === $wpdb->update(
				$wpdb->options,
				array( 'option_value' => maybe_serialize( $policy ) ),
				array(
					'option_name'  => OPTION,
					'option_value' => maybe_serialize( $previous ),
				)
			);
			wp_cache_delete( OPTION, 'options' );
		} else {
			$saved = add_option( OPTION, $policy, '', false );
		}
	}
	if ( ! $saved || get_option( OPTION, array() ) !== $policy ) {
		wp_die( 'The notice reference could not be saved. Check the current setting.', '', array( 'response' => 409 ) );
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=church-website-connector' ) );
	exit;
}

/**
 * Whether a third-party post with the proposed issue title is already public.
 *
 * @param string $title Exact issue title.
 */
function already_published( string $title ): bool {
	$duplicates = get_posts(
		array(
			'title'         => $title,
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'numberposts'   => 1,
			'fields'        => 'ids',
			'cache_results' => false,
		)
	);
	return ! empty( $duplicates );
}

/**
 * Compare the draft with the pinned reference and the original PDF from this request.
 *
 * @param array $state Saved draft and File block details.
 * @param array $input Original PDF, service date and current request timing.
 */
function plan( array $state, array $input ): array|\WP_Error {
	$policy = get_option( OPTION, array() );
	$post   = $state['post'];
	if ( empty( $policy['id'] ) || empty( $policy['approval_id'] ) || reference( $policy['id'], $reference ) !== array_diff_key( $policy, array( 'approval_id' => true ) ) ) {
		return RestTools\error( 'notice_reference', 'Review the published reference and its editing and listing settings in the Connector settings.', 409 );
	}
	if ( 'publish_now' !== ( $input['request_timing'] ?? '' ) || true !== ( $input['design_verified'] ?? false ) ) {
		return RestTools\error( 'notice_hold', 'Keep the draft for review unless the request permits immediate publication and the rendered design and listing rules have been verified.', 409 );
	}
	$plan = PostTools\plan( 'publish', $state, array() );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	$files  = PostFiles\content_files( $reference->post_content );
	$review = $plan['review'];
	if ( is_wp_error( $files ) || 1 !== count( $files['ranges'] ) || ! empty( $files['patterns'] ) || 1 !== count( $review['file_blocks'] ) || ! empty( $review['synced_patterns'] ) ) {
		return RestTools\error( 'notice_file', 'Use a reference and draft with one directly editable PDF File block.', 409 );
	}
	$file = $review['file_blocks'][0];
	$pdf  = $file['media_library_pdf'] ?? array();
	if ( empty( $pdf ) || ( $input['attachment_id'] ?? null ) !== $pdf['attachment_id'] || ( $input['pdf_sha256'] ?? null ) !== $pdf['sha256'] ) {
		return RestTools\error( 'notice_file', 'The saved PDF must match the supplied attachment ID and original file digest.', 409 );
	}
	// Use the printed issue date for the title and PDF label. The saved publication timestamp is independent.
	$printed = $input['service_date'] ?? '';
	$date    = is_string( $printed ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $printed, wp_timezone() ) : false;
	if ( ! $date || $date->format( 'Y-m-d' ) !== $printed || ! preg_match( '/\b\d{1,2}(?:st|nd|rd|th) [A-Z][a-z]+ \d{4}\b/', $reference->post_title, $match ) ) {
		return RestTools\error( 'notice_date', 'Use the printed service date and a reference with a written date such as 6th December 2026.', 409 );
	}
	$old_file = PostFiles\describe( $files['ranges'][0], 1 );
	$new_date = $date->format( 'jS F Y' );
	if ( substr_count( $old_file['label'], $match[0] ) !== 1 || substr_count( $reference->post_title, $match[0] ) !== 1 || $match[0] === $new_date
		|| str_replace( $match[0], $new_date, $reference->post_title ) !== $post->post_title || str_replace( $match[0], $new_date, $old_file['label'] ) !== $file['label']
		|| time() - (int) strtotime( $post->post_date_gmt . ' UTC' ) > 15 * MINUTE_IN_SECONDS ) {
		return RestTools\error( 'notice_date', 'Check the printed date in the title and PDF label and save the current site-local publication time.', 409 );
	}
	$expected = PostFiles\replace( $reference->post_content, $files['ranges'][0], $pdf, $file['label'] );
	if ( is_wp_error( $expected ) || $post->post_content !== $expected || $reference->post_excerpt !== $post->post_excerpt || design( $post->ID ) !== $policy['design'] ) {
		return RestTools\error( 'notice_design', 'The draft differs from the reference in its body, editing settings, taxonomy or template. Inspect both in the editor.', 409 );
	}
	if ( already_published( $post->post_title ) ) {
		return RestTools\error( 'notice_duplicate', 'A published post already has this notice title. Inspect it before continuing.', 409 );
	}
	$slug                               = wp_unique_post_slug( $post->post_name ? $post->post_name : sanitize_title( $post->post_title ), $post->ID, 'publish', 'post', 0 );
	$plan['expected']['post_name']      = $slug;
	$plan['review']['publication_slug'] = $slug;
	$plan['review']['notice_reference'] = $policy;
	$plan['review']['service_date']     = $printed;
	$plan['notice_guard']               = $policy;
	$plan['related_fields']             = $state['related_fields'];
	return $plan;
}

/**
 * Bind the approval, reference row and both posts' editing settings to the actual database update.
 * Capture these before the final design checks so a later edit cannot become their baseline.
 *
 * @param array $policy Approved reference.
 * @param int   $id     Draft ID.
 * @return string Prepared conditions, or an empty string if a dependency cannot be read.
 */
function storage_condition( array $policy, int $id ): string {
	global $wpdb;
	$source = RestTools\stored_post( $policy['id'] );
	if ( ! $source ) {
		return '';
	}
	$fields = RestTools\related_write_condition( $source->ID, 'post' );
	if ( '' === $fields ) {
		return '';
	}
	// Materialise the reference row for MySQL's same-table update restriction.
	$fields .= $wpdb->prepare(
		" AND EXISTS (SELECT 1 FROM (SELECT * FROM %i WHERE ID = %d LIMIT 1) AS notice_ref WHERE post_status = 'publish' AND post_type = 'post' AND post_password = '' AND HEX(post_title) = HEX(%s) AND HEX(post_content) = HEX(%s) AND HEX(post_excerpt) = HEX(%s))",
		$wpdb->posts,
		$source->ID,
		$source->post_title,
		$source->post_content,
		$source->post_excerpt
	);
	$fields .= $wpdb->prepare( ' AND EXISTS (SELECT 1 FROM %i WHERE option_name = %s AND HEX(option_value) = HEX(%s))', $wpdb->options, OPTION, maybe_serialize( $policy ) );
	$keys    = implode( ',', array_fill( 0, count( BOOKKEEPING ), '%s' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One generated placeholder per constant bookkeeping key.
	$where = $wpdb->prepare( "post_id IN (%d,%d) AND meta_key NOT IN ($keys)", $id, $source->ID, ...BOOKKEEPING );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Read fresh rows and bind their exact values across the native write.
	$rows = $wpdb->get_results( "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE $where", ARRAY_A );
	if ( ! is_array( $rows ) || $wpdb->last_error ) {
		return '';
	}
	$fields .= " AND (SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE $where) = " . count( $rows );
	foreach ( $rows as $row ) {
		$fields .= $wpdb->prepare( ' AND EXISTS (SELECT 1 FROM %i WHERE meta_id = %d AND post_id = %d AND HEX(meta_key) = HEX(%s) AND HEX(meta_value) = HEX(%s))', $wpdb->postmeta, $row['meta_id'], $row['post_id'], $row['meta_key'], $row['meta_value'] );
	}
	return $fields;
}

/**
 * Recheck authority and both designs immediately before the conditional WordPress update.
 *
 * @param array $plan Reviewed publication plan.
 * @param int   $id Draft post ID.
 * @param int   $actor Reviewed WordPress user ID.
 */
function still_current( array $plan, int $id, int $actor ): bool {
	$policy = $plan['notice_guard'];
	$type   = get_post_type_object( 'post' );
	wp_cache_delete( OPTION, 'options' );
	return get_current_user_id() === $actor && true === PostTools\permission() && current_user_can( 'edit_post', $id )
		// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- The registered post type supplies the publish capability.
		&& $type && current_user_can( $type->cap->publish_posts ) && get_option( OPTION ) === $policy
		&& reference( $policy['id'] ) === array_diff_key( $policy, array( 'approval_id' => true ) ) && design( $id ) === $policy['design'] && ! already_published( $plan['review']['title'] );
}

add_action( 'admin_post_church_connector_notice_reference', __NAMESPACE__ . '\\save_settings' );
