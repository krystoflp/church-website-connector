<?php
/**
 * Reviewed poster transcripts in the main GeneratePress loop.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\ListingTranscript;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\ReviewActions as A;
defined( 'ABSPATH' ) || exit;
const KEY = '_cwc_listing_transcript';

/**
 * Extract one reviewed Details body and fingerprint the associated image.
 *
 * @param int    $id      WordPress target ID.
 * @param string $summary Exact summary text.
 */
function source( int $id, string $summary ): ?array {
	$post = get_post( $id );
	if ( ! $post || 'publish' !== $post->post_status || 'post' !== $post->post_type || '' !== $post->post_password || ! $summary || ! function_exists( 'generate_show_excerpt' ) || 'generatepress' !== get_template() ) {
		return null;
	}
	// A public loop can run before WordPress initialises its abilities registry.
	require_once __DIR__ . '/post-files.php';
	require_once __DIR__ . '/post-details.php';
	$image = get_post_thumbnail_id( $id );
	$path  = $image ? C\PostFiles\reviewable_upload( $image ) : false;
	if ( ! $path || ! wp_attachment_is_image( $image ) || 'inherit' !== get_post_field( 'post_status', $image, 'raw' ) || ! wp_get_image_mime( $path ) ) {
		return null;
	}
	$digest = hash_file( 'sha256', $path );
	$blocks = C\PostDetails\locations( $post->post_content );
	if ( ! $digest || is_wp_error( $blocks ) ) {
		return null;
	}
	$match = null;
	foreach ( $blocks as $block ) {
		if ( 'core/details' !== $block['name'] || C\PostDetails\summary_text( $post->post_content, $block )?->get_modifiable_text() !== $summary ) {
			continue;
		}
		$html = substr( $post->post_content, $block['inner'], $block['end'] - $block['inner'] );
		if ( $match || ! preg_match( '~</summary\s*>(.+)</details\s*>~is', $html, $parts ) || C\PostDetails\contains_shortcode( $parts[1] ) ) {
			return null;
		}
		$body = wp_kses(
			$parts[1],
			array(
				'p'      => array(),
				'br'     => array(),
				'strong' => array(),
				'em'     => array(),
				'ul'     => array(),
				'ol'     => array(),
				'li'     => array(),
				'a'      => array( 'href' => true ),
			)
		);
		if ( ! trim( wp_strip_all_tags( $body ) ) || strlen( $body ) > 32768 ) {
			return null;
		}
		$match = array(
			'image'     => $image,
			'signature' => A\digest( array( $image, $digest, wp_get_attachment_url( $image ), $html ) ),
			'html'      => '<details class="wp-block-details"><summary>' . esc_html( $summary ) . '</summary>' . $body . '</details>',
		);
	}
	return $match;
}

/**
 * Compute the proposed change from the current saved state.
 *
 * @param int   $id      WordPress target ID.
 * @param array $changes Requested fields.
 */
function plan( int $id, array $changes ): array|\WP_Error {
	if ( ! $id || ! current_user_can( 'edit_post', $id ) || 'post' !== get_post_type( $id ) || array_diff( array_keys( $changes ), array( 'category', 'search', 'summary' ) ) || count( get_post_meta( $id, KEY, false ) ) > 1 ) {
		return A\conflict();
	}
	$before = get_post_meta( $id, KEY, true );
	if ( ! is_bool( $changes['category'] ?? null ) || ! is_bool( $changes['search'] ?? null ) ) {
		return A\conflict( 'Specify both category and search. Set both to false to remove the transcript.' );
	}
	if ( ! $changes['category'] && ! $changes['search'] ) {
		return $before ? array(
			'before' => $before,
			'after'  => array(),
		) : A\conflict();
	}
	$source = source( $id, $changes['summary'] ?? '' );
	if ( ! $source ) {
		return A\conflict( 'Choose exactly one existing Details summary and a valid featured poster.' );
	}
	$categories = wp_get_post_categories( $id );
	if ( is_wp_error( $categories ) ) {
		return A\conflict();
	}
	$near = get_posts(
		array(
			'category__in' => $categories,
			'post__not_in' => array( $id ),
			'fields'       => 'ids',
			'numberposts'  => 5,
		)
	);
	return array(
		'before'        => $before,
		'after'         => $changes + array( 'signature' => $source['signature'] ),
		'preview'       => $source,
		'post'          => get_permalink( $id ),
		'categories'    => $categories,
		'related_posts' => $near,
	);
}

/**
 * Apply the reviewed operation under the item lease and verify storage.
 *
 * @param int   $id   WordPress target ID.
 * @param array $plan Rebuilt review.
 */
function commit( int $id, array $plan ): array|\WP_Error {
	$old = $plan['before'];
	$new = $plan['after'];
	if ( ! $new ) {
		$ok = delete_post_meta( $id, KEY, $old );
	} elseif ( ! $old ) {
		$ok = add_post_meta( $id, KEY, wp_slash( $new ), true );
	} else {
		$ok = update_post_meta( $id, KEY, wp_slash( $new ), $old );
	}
	clean_post_cache( $id );
	return $ok && get_post_meta( $id, KEY, true ) === ( $new ? $new : '' ) ? array(
		'id'    => $id,
		'saved' => $new,
	) : A\conflict();
}

/** Limit output to the main category or search loop. */
function eligible(): bool {
	return ! is_admin() && ! is_feed() && ! wp_is_json_request() && is_main_query() && in_the_loop() && ( is_category() || is_search() ) && get_the_ID() === ( $GLOBALS['wp_query']->post->ID ?? 0 ) && C\is_bound();
}

/**
 * Append a closed transcript only after the linked image is present.
 *
 * @param string $output Linked poster markup.
 */
function image( string $output ): string {
	if ( ! eligible() || ! function_exists( 'generate_show_excerpt' ) || ! str_contains( $output, '<img' ) || ! str_contains( $output, 'href="' . esc_url( get_permalink() ) . '"' ) || ! generate_show_excerpt() ) {
		return $output;
	}
	$id       = get_the_ID();
	$settings = get_post_meta( $id, KEY, true );
	if ( ! is_array( $settings ) || ! is_string( $settings['summary'] ?? null ) || ! is_string( $settings['signature'] ?? null ) || empty( $settings[ is_search() ? 'search' : 'category' ] ) ) {
		return $output;
	}
	$item = source( $id, $settings['summary'] );
	if ( ! $item || $item['signature'] !== $settings['signature'] ) {
		return $output;
	}
	if ( ( $GLOBALS['cwc_listing_replaced'] ?? 0 ) === $id ) {
		return $output;
	}
	$GLOBALS['cwc_listing_replaced'] = $id;
	return $output . $item['html'];
}

/**
 * Suppress the summary once for the card just rendered.
 *
 * @param string $html Original summary.
 */
function excerpt( string $html ): string {
	if ( ! eligible() || get_the_ID() !== ( $GLOBALS['cwc_listing_replaced'] ?? 0 ) ) {
		return $html;
	}
	unset( $GLOBALS['cwc_listing_replaced'] );
	return '';
}
add_filter( 'generate_featured_image_output', __NAMESPACE__ . '\\image', PHP_INT_MAX );
add_filter( 'the_excerpt', __NAMESPACE__ . '\\excerpt', PHP_INT_MAX );
