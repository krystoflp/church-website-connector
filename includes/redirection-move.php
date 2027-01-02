<?php
/**
 * Coordinate a leaf page move with its reviewed permanent redirect.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\RedirectionTools;

defined( 'ABSPATH' ) || exit;

/**
 * Compare all stored page fields except the reviewed slug and automatic timestamps.
 *
 * @param \WP_Post $page Current page.
 */
function editorial_hash( \WP_Post $page ): string {
	$fields = get_object_vars( $page );
	unset( $fields['post_name'], $fields['post_modified'], $fields['post_modified_gmt'], $fields['filter'] );
	return hash( 'sha256', wp_json_encode( $fields ) );
}

/**
 * Reject core routes, taxonomy bases and public post type archives.
 *
 * @param string $url Proposed local address.
 */
function reserved_destination( string $url ): bool {
	global $wp_rewrite;
	$relative = strtolower( trim( substr( $url, strlen( home_url( '/' ) ) ), '/' ) );
	$bases    = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', rest_get_url_prefix(), $wp_rewrite->author_base, $wp_rewrite->search_base, $wp_rewrite->pagination_base, 'feed', 'embed' );
	foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
		if ( ! empty( $taxonomy->rewrite['slug'] ) ) {
			$bases[] = $taxonomy->rewrite['slug'];
		}
	}
	foreach ( get_post_types( array( 'public' => true ), 'names' ) as $type ) {
		$archive = get_post_type_archive_link( $type );
		if ( $archive && untrailingslashit( $archive ) === untrailingslashit( $url ) ) {
			return true;
		}
	}
	foreach ( $bases as $base ) {
		if ( $base && str_starts_with( $relative . '/', strtolower( trim( $base, '/' ) ) . '/' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Read only the two derived public URLs. Never make HTTP requests under database locks.
 *
 * @param array $move Reviewed pair of standard local permalinks.
 */
function public_preflight( array $move ): true|\WP_Error {
	foreach ( array(
		'before' => 200,
		'after'  => 404,
	) as $key => $expected ) {
		$url   = $move[ $key ];
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['query'] ) || ! \ChurchWebsiteConnector\UsedCss\public_cache_url( $url, $parts ) ) {
			return error( 'address', 'Both page addresses must be on the bound public HTTPS site.', 409 );
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'redirection'         => 0,
				'timeout'             => 5,
				'limit_response_size' => 65536,
				'cookies'             => array(),
				'headers'             => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== $expected ||
			wp_remote_retrieve_header( $response, 'location' ) ||
			( 'before' === $key && ( ! str_starts_with( strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) ), 'text/html' )
				|| '' === trim( wp_remote_retrieve_body( $response ) ) || str_contains( wp_remote_retrieve_body( $response ), 'post-password-form' ) ) ) ) {
			return error( 'public_check', 'Cannot confirm availability. Check both addresses signed out without following redirects. The current page must return public HTML at 200 and the proposed address must return 404.', 409 );
		}
	}
	return true;
}

/**
 * Report possible extra hops without changing unrelated rules.
 *
 * @param string $source Current page path.
 */
function incoming_rules( string $source ): array|\WP_Error {
	$rules = safety_rules( 1 );
	if ( is_wp_error( $rules ) ) {
		return $rules;
	}
	$ids = array();
	foreach ( $rules as $rule ) {
		$target = local_request( $rule['fields']['target'] );
		if ( $rule['active'] && is_string( $target ) && 0 === strcasecmp( untrailingslashit( explode( '?', $target, 2 )[0] ), untrailingslashit( $source ) ) ) {
			$ids[] = $rule['id'];
		}
	}
	return $ids;
}

/**
 * Resolve both addresses and refuse a potential match, even if conditional.
 *
 * @param int    $id   Published page.
 * @param string $slug Proposed slug.
 */
function move_plan( int $id, string $slug ): array|\WP_Error {
	global $wpdb;
	$page = get_post( $id );
	if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || $page->post_password ||
		! current_user_can( 'edit_post', $id ) || ! current_user_can( 'publish_pages' ) ||
		in_array( $id, array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ), (int) get_option( 'wp_page_for_privacy_policy' ) ), true ) ) {
		return error( 'page', 'Choose a published public page you may edit, excluding special site pages.', 403 );
	}
	$children = get_posts(
		array(
			'post_type'      => 'page',
			'post_parent'    => $id,
			'post_status'    => array_values( get_post_stati() ),
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'cache_results'  => false,
		)
	);
	if ( $wpdb->last_error ) {
		return error( 'children', 'Could not check child pages.', 409 );
	}
	$old = get_permalink( $page );
	if ( $children || ! $old || ! get_option( 'permalink_structure' ) || ! str_starts_with( $old, home_url( '/' ) ) ||
		! preg_match( '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D', $slug ) || strlen( $slug ) > 150 || $page->post_name === $slug ||
		wp_unique_post_slug( $slug, $id, 'publish', 'page', $page->post_parent ) !== $slug ) {
		return error( 'slug', 'Use a new available lower-case slug and a page without child pages or custom permalink rules.', 409 );
	}
	$source = wp_parse_url( $old, PHP_URL_PATH );
	if ( ! is_string( $source ) || basename( $source ) !== $page->post_name || home_url( '/' . user_trailingslashit( get_page_uri( $page ), 'page' ) ) !== $old ) {
		return error( 'permalink', 'This page does not use a standard local permalink.', 409 );
	}
	$target = substr( untrailingslashit( $source ), 0, -strlen( $page->post_name ) ) . user_trailingslashit( $slug, 'page' );
	$new    = substr( $old, 0, -strlen( $source ) ) . $target;
	if ( reserved_destination( $new ) || url_to_postid( $new ) || url_to_postid( $old ) !== $id ) {
		return error( 'occupied', 'Check the current page and destination. WordPress could not confirm a free address.', 409 );
	}
	foreach ( array( $source, $target ) as $path ) {
		$matches = native_action( 'match-url', array( 'url' => $path ) );
		if ( is_wp_error( $matches ) || 0 !== $matches['total'] ) {
			return error( 'match', 'A redirect may intercept the old or new address. Check conditional and regular expression rules manually.', 409 );
		}
	}
	$incoming = incoming_rules( $source );
	if ( is_wp_error( $incoming ) ) {
		return $incoming;
	}
	return array(
		'editorial_hash'    => editorial_hash( $page ),
		'incoming_rule_ids' => $incoming,
		'page_id'           => $id,
		'new_slug'          => $slug,
		'before'            => $old,
		'after'             => $new,
		'source'            => $source,
		'target'            => $target,
		'revision'          => hash( 'sha256', wp_json_encode( $page->to_array() ) ),
	);
}

/**
 * Build one review for the page and its redirect.
 *
 * @param mixed $input Bound site, page ID, slug and group.
 */
function preview_move( $input ) {
	$checked = check( $input, array( 'site_url', 'page_id', 'new_slug', 'group_id' ) );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	if ( ! positive_id( $input['page_id'] ?? null ) || ! positive_id( $input['group_id'] ?? null ) || ! is_string( $input['new_slug'] ?? null ) ) {
		return error( 'input', 'Supply a page ID, new slug and WordPress group ID.' );
	}
	$move = move_plan( $input['page_id'], $input['new_slug'] );
	if ( is_wp_error( $move ) ) {
		return $move;
	}
	$public = public_preflight( $move );
	if ( is_wp_error( $public ) ) {
		return $public;
	}
	$changes = array(
		'source'                => $move['source'],
		'target'                => $move['target'],
		'group_id'              => $input['group_id'],
		'http_code'             => 301,
		'query_parameters'      => 'ignore',
		'ignore_trailing_slash' => true,
	);
	return preview(
		array(
			'site_url'  => $input['site_url'],
			'operation' => 'create',
			'changes'   => $changes,
		),
		null,
		$move
	);
}

/**
 * Lock and re-read before writing either object.
 *
 * @param array $move Reviewed addresses and revision.
 */
function lock_move( array $move ): bool {
	$id = $move['page_id'];
	if ( ! lock_reviewed_row( $id, true ) ) {
		return false;
	}
	clean_post_cache( $id );
	return move_plan( $id, $move['new_slug'] ) === $move;
}

/**
 * Verify the page and both matching results.
 *
 * @param array $move Reviewed page and addresses.
 * @param int   $rule Newly created rule ID.
 */
function move_verified( array $move, int $rule ): bool {
	clean_post_cache( $move['page_id'] );
	$page = get_post( $move['page_id'] );
	$old  = native_action( 'match-url', array( 'url' => $move['source'] ) );
	$new  = native_action( 'match-url', array( 'url' => $move['target'] ) );
	return $page && '' === $page->post_password && hash_equals( $move['editorial_hash'], editorial_hash( $page ) ) && 'publish' === $page->post_status && $page->post_name === $move['new_slug'] &&
		get_permalink( $page ) === $move['after'] && url_to_postid( $move['after'] ) === $page->ID &&
		is_array( $old ) && 1 === $old['total'] && ( $old['items'][0]['id'] ?? null ) === $rule &&
		is_array( $new ) && 0 === $new['total'];
}

/**
 * Save the reviewed slug with the native page hooks.
 *
 * @param array $move Reviewed page and addresses.
 * @param int   $rule Newly created rule ID.
 */
function move_page( array $move, int $rule ): bool {
	// Suppress only this exact automatic permalink event while saving our reviewed pair.
	$monitor = static fn( $changed, $before, $after ) => $before === $move['source'] && $after === $move['target'] ? false : $changed;
	add_filter( 'redirection_permalink_changed', $monitor, PHP_INT_MAX, 3 );
	try {
		$result = wp_update_post(
			array(
				'ID'        => $move['page_id'],
				'post_name' => $move['new_slug'],
			),
			true
		);
		return $result === $move['page_id'] && move_verified( $move, $rule );
	} finally {
		remove_filter( 'redirection_permalink_changed', $monitor, PHP_INT_MAX );
	}
}
