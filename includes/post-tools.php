<?php
/** Reviewed File block replacement, draft dating and immediate post publication. */
declare(strict_types=1);

namespace ChurchWebsiteConnector\PostTools;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\Editorial;
use ChurchWebsiteConnector\PageBody;
use ChurchWebsiteConnector\PostDetails;
use ChurchWebsiteConnector\PostFiles;
use ChurchWebsiteConnector\RestTools;
use ChurchWebsiteConnector\RoutineNotices;

defined( 'ABSPATH' ) || exit;

function permission( $input = null ): true|\WP_Error {
	$permission = RestTools\permission();
	if ( is_wp_error( $permission ) ) {
		return $permission;
	}
	if ( ! Connector\feature_enabled( 'generatepress_bridge' ) || ! Connector\GeneratePressBridge\environment_ready()
		|| ! method_exists( '\WP_HTML_Tag_Processor', 'set_modifiable_text' ) ) {
		return RestTools\error( 'post_connection', 'Use the compatible GeneratePress connection and WordPress HTML API for the post workflow.', 403 );
	}
	return true;
}

/**
 * Resolve publication rights afresh because a plugin can unregister its type after review.
 *
 * @param string $post_type Native post type name.
 * @return bool Whether the current user can publish this registered type.
 */
function can_publish_type( string $post_type ): bool {
	$type = get_post_type_object( $post_type );
	return $type && current_user_can( $type->cap->publish_posts );
}

/**
 * Read the native edit view and guard the complete relevant stored post state.
 *
 * @param int    $id                  Post or page ID.
 * @param string $kind                Expected post type, either post or page.
 * @param bool   $editorial           Whether the editorial workflow can review a scheduled item.
 * @param bool   $require_file_review Whether a File block scan error blocks this operation. Withdrawal can
 *                                    report the issue and return the item to draft with its original markup.
 * @return array|\WP_Error The stored item and review data, or a read or validation error.
 */
function snapshot( int $id, string $kind = 'post', bool $editorial = false, bool $require_file_review = true ): array|\WP_Error {
	$item = RestTools\read_item( $kind, $id, true, $post );
	if ( is_wp_error( $item ) ) {
		return $item;
	}
	if ( ! $post instanceof \WP_Post || ! in_array( $post->post_status, $editorial ? array( 'draft', 'publish', 'future' ) : array( 'draft', 'publish' ), true ) ) {
		return RestTools\error( 'post_status', 'Choose an editable ordinary post or page with a supported status.', 409 );
	}
	$files = PostFiles\content_files( $post->post_content );
	if ( is_wp_error( $files ) && $require_file_review ) {
		return $files;
	}

	$timezone = wp_timezone_string();
	$review   = array(
		'id'         => $id,
		'kind'       => $kind,
		'title'      => $post->post_title,
		'slug'       => $post->post_name,
		'status'     => $post->post_status,
		'date_local' => '0000-00-00 00:00:00' === $post->post_date_gmt ? null : str_replace( ' ', 'T', $post->post_date ),
		'date_gmt'   => '0000-00-00 00:00:00' === $post->post_date_gmt ? null : str_replace( ' ', 'T', $post->post_date_gmt ) . 'Z',
		'timezone'   => $timezone,
		'categories' => $item['fields']['categories'] ?? array(),
		'state_hash' => hash( 'sha256', $item['state_hash'] . $post->post_date . $timezone ),
	);
	if ( is_wp_error( $files ) ) {
		$review['file_review_issue'] = $files->get_error_message();
		$files                       = array();
	} else {
		$review += PostFiles\describe_content( $files );
	}
	if ( isset( $review['synced_patterns'] ) || isset( $review['pattern_review_issue'] ) ) {
		$review['state_hash'] = hash( 'sha256', $review['state_hash'] . wp_json_encode( $review['synced_patterns'] ?? $review['pattern_review_issue'] ) );
	}
	if ( $editorial && 'future' === $post->post_status ) {
		$event                          = wp_next_scheduled( 'publish_future_post', array( $id ) );
		$review['wp_cron_scheduled_at'] = false === $event ? null : gmdate( 'Y-m-d\TH:i:s\Z', $event );
		$review['state_hash']           = hash( 'sha256', $review['state_hash'] . wp_json_encode( $event ) );
	}
	return array(
		'post'           => $post,
		'review'         => $review,
		'related_fields' => array_intersect_key( $item['fields'], array_flip( array( 'categories', 'tags', 'featured_media' ) ) ),
	) + $files;
}

function get_post_workflow( $input ): array|\WP_Error {
	$checked = check( $input, array( 'id' ) );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	$result = review_post( $input['id'] );
	$policy = get_option( RoutineNotices\OPTION, array() );
	if ( ! is_wp_error( $result ) && ! empty( $policy['id'] ) && Connector\identity_fingerprint( Connector\current_identity() ) === ( $policy['site'] ?? null ) ) {
		$result['routine_notice_reference_id'] = $policy['id'];
	}
	return $result;
}

function review_post( int $id ): array|\WP_Error {
	$state = snapshot( $id );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	return array(
		'site_url' => Connector\bound_site(),
		'post'     => $state['review'],
	);
}

function check( $input, array $keys ): true|\WP_Error {
	$permission = permission();
	if ( is_wp_error( $permission ) ) {
		return $permission;
	}
	$checked = RestTools\check_input( $input, array_merge( array( 'site_url' ), $keys ) );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	if ( in_array( 'id', $keys, true ) && ( ! is_int( $input['id'] ?? null ) || $input['id'] < 1 ) ) {
		return RestTools\error( 'post_id', 'Choose a positive WordPress post ID.' );
	}
	return true;
}

/** Parse a site wall-clock date and reject ambiguous or nonexistent DST times. */
function local_date( mixed $input ): array|\WP_Error {
	$invalid = RestTools\error( 'post_date', 'Use a valid site-local date (YYYY-MM-DD) or time (YYYY-MM-DDTHH:MM:SS). Choose an unambiguous time outside a daylight-saving transition.' );
	if ( ! is_string( $input ) || ! preg_match( '/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}(?:T[0-9]{2}:[0-9]{2}:[0-9]{2})?\z/', $input ) ) {
		return $invalid;
	}
	$local = str_replace( 'T', ' ', strlen( $input ) === 10 ? $input . 'T00:00:00' : $input );
	$zone  = wp_timezone();
	$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $local, $zone );
	if ( ! $date || $date->format( 'Y-m-d H:i:s' ) !== $local ) {
		return $invalid;
	}
	$stamp       = $date->getTimestamp();
	$transitions = $zone->getTransitions( $stamp - DAY_IN_SECONDS, $stamp + DAY_IN_SECONDS );
	// Fixed UTC offsets have no transition table and cannot repeat a local time.
	foreach ( false === $transitions ? array() : $transitions as $transition ) {
		$candidate = $stamp + $date->getOffset() - $transition['offset'];
		if ( $candidate !== $stamp && wp_date( 'Y-m-d H:i:s', $candidate, $zone ) === $local ) {
			return $invalid;
		}
	}
	return array(
		'local'     => $local,
		'gmt'       => gmdate( 'Y-m-d H:i:s', $stamp ),
		'timestamp' => $stamp,
	);
}

function plan( string $operation, array $state, array $input ): array|\WP_Error {
	$post   = $state['post'];
	$review = $state['review'];
	if ( in_array( $operation, PostDetails\OPERATIONS, true ) ) {
		return PostDetails\plan( $operation, $state, $input );
	}
	if ( in_array( $operation, array( 'replace_pdf', 'replace_media' ), true ) ) {
		if ( 'future' === $post->post_status ) {
			$due   = get_post_datetime( $post, 'date', 'gmt' );
			$event = wp_next_scheduled( 'publish_future_post', array( $post->ID ) );
			if ( ! $due || $event !== $due->getTimestamp() || $event < time() + MINUTE_IN_SECONDS ) {
				return RestTools\error( 'post_status', 'Review the scheduled publication before correcting this file.', 409 );
			}
		}
		$number = $input['file_block'] ?? null;
		$id     = $input['attachment_id'] ?? null;
		$label  = $input['label'] ?? null;
		if ( ! is_int( $number ) || ! isset( $state['ranges'][ $number - 1 ] ) || ! is_int( $id ) || $id < 1
			|| ! is_string( $label ) || strlen( $label ) > 300 || '' === sanitize_text_field( $label ) ) {
			return RestTools\error( 'post_pdf_input', 'Choose an enumerated File block, a PDF attachment ID and a descriptive plain-text label up to 300 bytes.' );
		}
		$label = sanitize_text_field( $label );
		$pair  = null;
		if ( 'replace_media' === $operation ) {
			$file   = $state['ranges'][ $number - 1 ];
			$old    = $input['previous_id'] ?? null;
			$digest = $input['replacement_sha256'] ?? null;
			$pair   = is_int( $old ) && $old > 0 && ( $file['attrs']['id'] ?? null ) === $old && is_string( $digest ) ? Connector\Workbook\pair( $old, $id, $digest, true ) : null;
			if ( ! $pair || is_wp_error( PostFiles\publication_targets( $file, $number, $pair['previous']['url'] ) )
				|| ( ! empty( $file['attrs']['displayPreview'] ) && 'application/pdf' !== $pair['replacement']['mime'] ) ) {
				return RestTools\error( 'media_pair', 'Verify the original block ID and links, distinct same-type replacement, digest and signed-out download. No change made.', 409 );
			}
		}
		$pdf = PostFiles\attachment( $id, ! $pair || 'application/pdf' === $pair['replacement']['mime'] );
		if ( is_wp_error( $pdf ) ) {
			return $pdf;
		}
		$content = PostFiles\replace( $post->post_content, $state['ranges'][ $number - 1 ], $pdf, $label );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		if ( $content === $post->post_content ) {
			return RestTools\error( 'unchanged', 'The selected block already has this PDF and label.', 409 );
		}
		$ranges = PostFiles\ranges( $content );
		if ( is_wp_error( $ranges ) || count( $ranges ) !== count( $state['ranges'] ) ) {
			return RestTools\error( 'pdf_block', 'The updated File block could not be verified.' );
		}
		$targets = PostFiles\publication_targets( $ranges[ $number - 1 ], $number, $pdf['url'] );
		if ( is_wp_error( $targets ) ) {
			return RestTools\error( 'pdf_block', 'The replacement still contains a destination that needs review in WordPress.', 409 );
		}
		$review['change'] = array(
			'before'       => $review['file_blocks'][ $number - 1 ],
			'after'        => PostFiles\describe( $ranges[ $number - 1 ], $number ),
			'pdf_sha256'   => $pdf['sha256'],
			'after_status' => $post->post_status,
		);

		$plan = array(
			'review'   => $review,
			'body'     => array( 'content' => $content ),
			'expected' => array( 'post_content' => $content ),
			'pdf'      => $pdf,
		);
		if ( $pair ) {
			unset( $plan['pdf'], $plan['review']['change']['pdf_sha256'] );
			$plan['media_pair']                     = $pair;
			$plan['review']['change']['media_pair'] = $pair;
		}
		if ( isset( $event ) ) {
			$plan['minimum_schedule_timestamp'] = $event;
			$plan['schedule_timestamp']         = $event;
		}
		return $plan;
	}

	if ( in_array( $operation, array( 'publish_page', 'schedule', 'cancel_schedule', 'unpublish', 'restore_revision' ), true ) ) {
		return Editorial\plan( $operation, $state, $input );
	}

	if ( 'draft' !== $post->post_status ) {
		return RestTools\error( 'post_status', 'This operation requires a draft post.', 409 );
	}
	if ( 'set_draft_date' === $operation ) {
		$date = local_date( $input['date_local'] ?? null );
		if ( is_wp_error( $date ) ) {
			return $date;
		}
		if ( $post->post_date === $date['local'] && $post->post_date_gmt === $date['gmt'] ) {
			return RestTools\error( 'unchanged', 'The draft already has this publication date.', 409 );
		}
		$expected         = array(
			'post_date'     => $date['local'],
			'post_date_gmt' => $date['gmt'],
		);
		$review['change'] = array(
			'date_local'   => str_replace( ' ', 'T', $date['local'] ),
			'date_gmt'     => str_replace( ' ', 'T', $date['gmt'] ) . 'Z',
			'after_status' => 'draft',
		);
		return array(
			'review'   => $review,
			'body'     => array( 'date_gmt' => $review['change']['date_gmt'] ),
			'expected' => $expected,
		);
	}

	if ( 'routine_notice' === $operation ) {
		return RoutineNotices\plan( $state, $input );
	}
	if ( 'publish' !== $operation ) {
		return RestTools\error( 'post_operation', 'This post operation is outside the fixed allowlist.' );
	}
	if ( ! can_publish_type( 'post' ) ) {
		return RestTools\error( 'post_publish_permission', 'Your WordPress account cannot publish posts.', 403 );
	}
	if ( '' !== $post->post_password ) {
		return RestTools\error( 'post_visibility', 'Use the WordPress editor to publish password-protected drafts.', 409 );
	}
	$date = local_date( $review['date_local'] );
	if ( is_wp_error( $date ) || $date['gmt'] !== $post->post_date_gmt || $date['timestamp'] > time() ) {
		return RestTools\error( 'post_publish_date', 'Save an explicit current or past publication date on the draft before publishing. Use the separate scheduling workflow for future publication.', 409 );
	}
	$review = review_files( $state, $post, array( 'post_status' => 'publish' ) );
	if ( is_wp_error( $review ) ) {
		return $review;
	}
	$review['change'] = array(
		'after_status'   => 'publish',
		'visibility'     => 'public',
		'publish_timing' => 'immediate',
	);
	return array(
		'review'       => $review,
		'body'         => array( 'status' => 'publish' ),
		'expected'     => array( 'post_status' => 'publish' ),
		'verify_files' => true,
	);
}

/**
 * Project only the public destination. A scheduled event runs outside this approval and cannot recheck a directory.
 *
 * @param \WP_Post $destination Post which will display this content.
 * @param array    $expected    Reviewed native fields for this save.
 */
function document_base( \WP_Post $destination, array $expected ): ?string {
	$post = clone $destination;
	foreach ( $expected as $field => $value ) {
		$post->$field = $value;
	}
	if ( 'publish' !== $post->post_status ) {
		return null;
	}
	$project = 'draft' === $destination->post_status;
	if ( $project && ! isset( $expected['post_name'] ) ) {
		$slug            = $post->post_name ? $post->post_name : sanitize_title( $post->post_title );
		$post->post_name = wp_unique_post_slug( $slug, $post->ID, 'publish', $post->post_type, $post->post_parent );
	}
	$url = (string) get_permalink( $post );
	if ( ! str_starts_with( $url, Connector\bound_site() . '/' ) || str_contains( $url, '#' )
		|| preg_match( '~%(?:2f|5c|25)|%(?![a-f0-9]{2})~i', $url ) || \Uri\WhatWg\Url::parse( $url )?->toAsciiString() !== $url ) {
		return null;
	}
	$id = url_to_postid( $url );
	if ( str_contains( $url, '?' ) ) {
		$plain = home_url( '/' ) . ( 'page' === $post->post_type ? '?page_id=' : '?p=' ) . $post->ID;
		return $url === $plain && $post->ID === $id ? $url : null;
	}
	if ( ! $project || $id ) {
		return $post->ID === $id ? $url : null;
	}
	if ( 'page' === $post->post_type ) {
		return RestTools\public_page_ancestry( $post, $post ) && RestTools\projected_page_route( $url, get_page_uri( $post ), $post->ID ) ? $url : null;
	}
	// A new draft has no published route yet. Require a matching native post rewrite.
	global $wp_rewrite;
	$path = trim( substr( $url, strlen( Connector\bound_site() ) ), '/' );
	foreach ( $wp_rewrite->wp_rewrite_rules() as $rule => $replacement ) {
		if ( preg_match( '#^' . $rule . '#', $path, $matches ) ) {
			parse_str( \WP_MatchesMapRegex::apply( (string) wp_parse_url( $replacement, PHP_URL_QUERY ), $matches ), $vars );
			if ( $wp_rewrite->use_verbose_page_rules && isset( $vars['pagename'] ) && ! get_page_by_path( $vars['pagename'] ) ) {
				continue;
			}
			return ( ( $vars['p'] ?? '' ) === (string) $post->ID || ( '' !== $post->post_name && ( $vars['name'] ?? '' ) === rawurldecode( $post->post_name ) ) ) ? $url : null;
		}
	}
	return null;
}

function review_files( array $state, \WP_Post $destination, array $expected = array() ): array|\WP_Error {
	$review = $state['review'];
	if ( is_wp_error( $state['patterns'] ?? null ) ) {
		return $state['patterns'];
	}
	// Keep existing approval hashes for documents whose targets are independent of the page directory.
	$base     = static function () use ( &$review, $destination, $expected ): ?string {
		if ( ! array_key_exists( 'document_base', $review ) ) {
			$review['document_base'] = document_base( $destination, $expected );
		}
		return $review['document_base'];
	};
	$media    = array();
	$verified = verify_blocks( $review['file_blocks'], $state['ranges'], $media, $base );
	if ( is_wp_error( $verified ) ) {
		return $verified;
	}
	$review['file_blocks'] = $verified;
	foreach ( $review['synced_patterns'] ?? array() as $index => $pattern ) {
		$verified = verify_blocks( $pattern['file_blocks'], $state['patterns'][ $pattern['id'] ]['ranges'], $media, $base );
		if ( is_wp_error( $verified ) ) {
			$message = 'A File block in a synced pattern needs review in the WordPress pattern editor before publication.';
			$private = RestTools\review_response( $verified );
			$details = array(
				'status'     => 409,
				'pattern_id' => $pattern['id'],
			) + RestTools\review_details( $verified );
			return RestTools\review_error( 'church_connector_rest_pattern_file', $message, $message . ' ' . ( $private['message'] ?? $verified->get_error_message() ), $details );
		}
		$review['synced_patterns'][ $index ]['file_blocks'] = $verified;
	}
	return $review;
}

function verify_blocks( array $blocks, array $ranges, array &$media, callable $base ): array|\WP_Error {
	foreach ( $blocks as $index => $file ) {
		$id = $file['attachment_id'];
		if ( ! $id ) {
			if ( PostFiles\needs_directory( $ranges[ $index ] ) ) {
				return RestTools\error( 'file_reference', 'Review the relative File block link in WordPress. It has no identifiable Media Library attachment.', 409 );
			}
			continue;
		}
		if ( ! array_key_exists( $id, $media ) ) {
			wp_cache_delete( $id, 'posts' );
			wp_cache_delete( $id, 'post_meta' );
			$attachment = get_post( $id );
			if ( ! $attachment || 'attachment' !== $attachment->post_type || 'trash' === $attachment->post_status ) {
				return RestTools\error( 'file_reference', sprintf( 'File block %d refers to an unavailable Media Library attachment. Choose the intended file and preview a replacement before publishing.', $file['file_block'] ), 409 );
			}
			$media[ $id ] = 'application/pdf' === $attachment->post_mime_type ? PostFiles\attachment( $id ) : null;
		}
		$is_pdf = null !== $media[ $id ];
		if ( ! $is_pdf && ! PostFiles\needs_directory( $ranges[ $index ] ) ) {
			continue;
		}
		$document = $is_pdf ? $media[ $id ] : ( $media[ 'document_' . $id ] ??= PostFiles\attachment( $id, false ) );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		$targets = PostFiles\publication_targets( $ranges[ $index ], $file['file_block'], $document['url'], $base );
		if ( is_wp_error( $targets ) ) {
			if ( PostFiles\needs_directory( $ranges[ $index ] ) && null === $base() ) {
				return RestTools\error( 'document_base', 'A relative document needs a verified public permalink. For scheduled publication or an uncertain route, use the absolute or site-root Media Library link.', 409 );
			}
			if ( ! $is_pdf ) {
				return RestTools\error( 'document_target', 'Review the relative File block in WordPress. Its destinations must match the Media Library document.', 409 );
			}
			return $targets;
		}
		$blocks[ $index ] = array_replace( $file, $targets );
		$blocks[ $index ][ $is_pdf ? 'media_library_pdf' : 'media_library_document' ] = $document;
	}
	return $blocks;
}

function preview_pdf( $input ): array|\WP_Error {
	return preview( 'replace_pdf', $input, array( 'file_block', 'attachment_id', 'label' ), true );
}

/**
 * Preview one exact File block while preserving the previous upload.
 *
 * @param mixed $input Reviewed post and media identifiers.
 */
function preview_media( $input ): array|\WP_Error {
	return preview( 'replace_media', $input, array( 'file_block', 'previous_id', 'attachment_id', 'replacement_sha256', 'label' ), true );
}

function preview_date( $input ): array|\WP_Error {
	return preview( 'set_draft_date', $input, array( 'date_local' ) );
}

function preview_publish( $input ): array|\WP_Error {
	return preview( 'publish', $input, array() );
}

function preview( string $operation, $input, array $keys, bool $editorial = false ): array|\WP_Error {
	$checked = check( $input, array_merge( array( 'id', 'state_hash' ), $editorial ? array( 'kind' ) : array(), $keys ) );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	$kind = $editorial ? ( $input['kind'] ?? ( in_array( $operation, array( 'replace_pdf', 'replace_media' ), true ) ? 'post' : null ) ) : 'post';
	if ( ! in_array( $kind, array( 'post', 'page' ), true ) ) {
		return RestTools\error( 'target', 'Choose post or page and its exact ID.' );
	}
	$state = snapshot( $input['id'], $kind, $editorial, 'unpublish' !== $operation );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	$hash = $state['review']['state_hash'];
	if ( ! is_string( $input['state_hash'] ?? null ) || ! hash_equals( $hash, $input['state_hash'] ) ) {
		return RestTools\error( 'stale', 'The post changed. Read its workflow details again.', 409 );
	}
	$parameters = array_intersect_key( $input, array_flip( $keys ) );
	return prepare_review( $operation, $state, $parameters );
}

/** Return saved source for short, static wording. Never execute draft blocks or shortcodes to build a review. */
function publication_wording( \WP_Post $post ): array {
	$body    = $post->post_content;
	$excerpt = $post->post_excerpt;
	$review  = array(
		'mode'        => 'wordpress',
		'preview_url' => get_preview_post_link( $post ),
		'edit_url'    => get_edit_post_link( $post->ID, 'raw' ),
	);
	if ( strlen( $excerpt ) > 2000 ) {
		return $review;
	}
	$review['excerpt_source'] = $excerpt;
	if ( strlen( $body ) + strlen( $excerpt ) > 4000 || str_contains( $body . $excerpt, '[' ) ) {
		return $review;
	}
	$blocks = parse_blocks( $body . "\n" . $excerpt );
	while ( $blocks ) {
		$block = array_pop( $blocks );
		if ( ! in_array( $block['blockName'], array( null, 'core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/file' ), true )
			|| ! empty( $block['attrs']['metadata']['bindings'] ) ) {
			return $review;
		}
		array_push( $blocks, ...$block['innerBlocks'] );
	}
	$html = new \WP_HTML_Tag_Processor( $body . "\n" . $excerpt );
	while ( $html->next_tag() ) {
		if ( 'OBJECT' === $html->get_tag() && 'application/pdf' === $html->get_attribute( 'type' ) ) {
			continue;
		}
		if ( ! in_array( $html->get_tag(), array( 'P', 'BR', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'UL', 'OL', 'LI', 'B', 'I', 'STRONG', 'EM', 'A', 'SPAN', 'DIV' ), true ) ) {
			return $review;
		}
	}
	$review['mode']        = 'inline';
	$review['body_source'] = $body;
	return $review;
}

/** Reuse the normal plan and staging path for a fresh preview or a proposed correction. */
function prepare_review( string $operation, array $state, array $parameters, ?array $replaces = null ): array|\WP_Error {
	$plan = plan( $operation, $state, $parameters );
	if ( is_wp_error( $plan ) ) {
		return 'church_connector_rest_pdf_target' === $plan->get_error_code() ? offer_pdf_correction( $plan, $state, $replaces ) : $plan;
	}
	$publication = in_array( $operation, array( 'publish', 'publish_page', 'schedule' ), true );
	$body        = $state['post']->post_content;
	$body_guard  = array();
	$comparison  = null;
	if ( 'set_draft_date' === $operation ) {
		$body_guard['date_review_fields'] = date_review_fields( $state );
	} elseif ( in_array( $operation, array( 'replace_pdf', 'replace_media', ...PostDetails\OPERATIONS ), true ) ) {
		// Bind a content edit to the exact bytes produced by the reviewed serializer.
		$body_guard['replacement_content_hash'] = hash( 'sha256', $plan['body']['content'] );
	}
	if ( $publication ) {
		$body_guard['publication_wording_reviewed'] = true;

		$patterns = wp_list_pluck( $state['review']['synced_patterns'] ?? array(), 'content_hash', 'id' );
		if ( null !== $replaces && ( $replaces['publication_patterns'] ?? array() ) !== $patterns ) {
			return RestTools\error( 'pattern_review', 'A referenced synced pattern changed. Review its current content in WordPress, then prepare a new publication preview.', 409 );
		}
		if ( $patterns ) {
			$body_guard['publication_patterns'] = $patterns;
		}
		$body_guard['publication_body_hash'] = hash( 'sha256', $body );
		if ( strlen( $body ) <= 16000 ) {
			$body_guard['publication_body'] = $body;
		}
		if ( null !== $replaces && ( $replaces['publication_body_hash'] ?? null ) !== $body_guard['publication_body_hash'] ) {
			if ( ! isset( $replaces['publication_body'], $body_guard['publication_body'] ) ) {
				$message = 'The previous body comparison is incomplete. Review the current content in WordPress before requesting a fresh publication preview.';
				return RestTools\review_error(
					'church_connector_rest_publication_body_review',
					$message,
					$message,
					array(
						'status'   => 409,
						'edit_url' => get_edit_post_link( $state['post']->ID, 'raw' ),
					)
				);
			}
			$comparison = array(
				'before' => $replaces['publication_body'],
				'after'  => $body,
			);
		}
	}
	$block_hash = in_array( $operation, array( 'replace_pdf', 'replace_media' ), true ) ? file_block_hash( $state, $parameters['file_block'] ) : null;
	$saved      = RestTools\save_preview(
		array(
			'operation'  => $operation,
			'kind'       => $state['review']['kind'],
			'id'         => $state['review']['id'],
			'state_hash' => $state['review']['state_hash'],
			'changes'    => $parameters,
			'review'     => hash( 'sha256', wp_json_encode( $plan['review'] ) ),
			'block_hash' => $block_hash,
		) + $body_guard,
		$replaces
	);
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	$message = 'Preview only. Review the exact change with the user before applying. A new preview replaces your previous post or metadata preview.';
	if ( 'migrate_legacy_blocks' === $operation && isset( $parameters['editor_receipt'] ) ) {
		$message = 'Review the exact independent draft preview. Apply once within explicit migration authority. Verify the draft and unchanged original.';
	} elseif ( isset( $plan['review']['change']['migration_review']['automatic_pair'] ) ) {
		$message = 'Automatic match. Check the destination, draft and complete live replacement against the migration instruction. Apply once within authority and verify recovery and public output.';
	} elseif ( 'replace_page_body' === $operation ) {
		$message .= ' Applying this preview replaces the complete live page body. Show the destination URL, source draft and body changes before asking for approval.';
		if ( isset( $plan['exception_id'] ) ) {
			$message .= ' Visual comparison unavailable. Show the accepted risks again. Obtain separate explicit publication approval and verify the recovery revision and public result.';
		}
	}
	if ( $publication ) {
		$plan['review']['wording_review'] = publication_wording( $state['post'] );

		$message .= 'inline' === $plan['review']['wording_review']['mode']
			? ' Show the complete saved wording and any saved excerpt in readable form, together with the publication details, before asking for approval.'
			: ' Give the user the signed-in WordPress preview link to check the complete draft, including embedded or shared content. Show any supplied excerpt. Use the editor link to check the saved excerpt or if the preview is unavailable. Ask for approval of that review.';
	}
	if ( 'routine_notice' === $operation ) {
		$message = 'Compare the saved design, rendered draft and listing rules with the reference. Recheck the current request for immediate publication before applying the site’s standing approval.';
	}
	if ( null !== $comparison ) {
		$plan['review']['body_comparison'] = $comparison;
	}
	return array(
		'site_url'  => Connector\bound_site(),
		'operation' => $operation,
		'post'      => $plan['review'],
		'message'   => $message . ( 'unpublish' === $operation || empty( $plan['review']['synced_patterns'] ) ? '' : ' Review the File blocks in each named synced pattern as well as the post’s own File blocks.' ),
	) + $saved;
}

function file_block_hash( array $state, int $number ): ?string {
	$file = $state['ranges'][ $number - 1 ] ?? null;
	if ( ! $file ) {
		return null;
	}
	foreach ( $state['ranges'] as $index => $other ) {
		if ( $index !== $number - 1 && $file['attrs'] === $other['attrs'] && $file['html'] === $other['html'] ) {
			return null;
		}
	}
	return hash( 'sha256', wp_json_encode( array( $file['attrs'], $file['html'] ) ) );
}

function offer_pdf_correction( \WP_Error $error, array $state, ?array $replaces ): \WP_Error {
	$private = RestTools\review_response( $error );
	if ( ! $private ) {
		return $error;
	}
	$data = $private['data'];
	$file = $state['review']['file_blocks'][ $data['file_block'] - 1 ];
	$args = array(
		'file_block'    => $file['file_block'],
		'attachment_id' => $file['attachment_id'],
		'label'         => $file['label'],
	);
	$next = prepare_review( 'replace_pdf', $state, $args, $replaces );
	if ( is_wp_error( $next ) ) {
		$data['edit_url'] = get_edit_post_link( $state['post']->ID, 'raw' );
		return RestTools\review_error( $error->get_error_code(), $error->get_error_message(), $private['message'] . ' Review this block in the WordPress editor. ' . $next->get_error_message(), $data );
	}
	$data['correction_preview'] = $next;
	$message                    = ' Confirm which document is intended. Review the separate correction preview before applying it with apply-post-edit. If the preview is missing or another file is intended, use preview-pdf-replacement with its Media Library ID. Review publication again after correction.';
	return RestTools\review_error( $error->get_error_code(), $error->get_error_message(), $private['message'] . $message, $data );
}

/** Keep fingerprints of reviewable fields so stale-date errors can name changes without retaining draft text. */
function date_review_fields( array $state ): array {
	$post   = $state['post'];
	$review = $state['review'];
	$fields = array(
		'publication date' => array( $post->post_date, $post->post_date_gmt ),
		'status'           => $post->post_status,
		'site timezone'    => $review['timezone'],
		'title'            => $post->post_title,
		'excerpt'          => $post->post_excerpt,
		'post content'     => $post->post_content,
		'categories'       => $review['categories'],
		'File blocks'      => $review['file_blocks'],
	);
	return array_map( static fn( $value ) => hash( 'sha256', wp_json_encode( $value ) ), $fields );
}

function refresh_review( string $operation, array $state, array $saved, string $explanation = '' ): \WP_Error {
	if ( 'routine_notice' === $operation ) {
		RestTools\consume_preview( $saved );
		return RestTools\error( 'stale', 'Repeat the design, file and request checks before preparing another notice preview.', 409 );
	}
	$error = RestTools\error( 'stale', 'The post or its reviewed files changed after preview.', 409 );
	if ( in_array( $operation, PostDetails\OPERATIONS, true ) ) {
		RestTools\consume_preview( $saved );
		if ( 'create_flyer' === $operation ) {
			return RestTools\error( 'stale', 'The page or reviewed poster changed. Read the block list and preview the complete flyer again.', 409 );
		}
		if ( 'edit_flyer_poster' === $operation ) {
			return RestTools\error( 'stale', 'The item or reviewed poster changed. Read the block list and preview a correction to the existing poster again.', 409 );
		}
		return RestTools\error( 'stale', 'The page or post changed. Read its block list again and preview the intended location.', 409 );
	}
	if ( in_array( $operation, array( 'replace_pdf', 'replace_media' ), true ) && ( empty( $saved['block_hash'] ) || file_block_hash( $state, $saved['changes']['file_block'] ) !== $saved['block_hash'] ) ) {
		RestTools\consume_preview( $saved );
		return new \WP_Error( $error->get_error_code(), 'The selected File block changed or moved. Identify the intended block again before preparing a replacement.', array( 'status' => 409 ) );
	}
	if ( 'set_draft_date' === $operation ) {
		$fields      = date_review_fields( $state );
		$previous    = array_intersect_key( $saved['date_review_fields'] ?? array(), $fields );
		$changed     = array_keys( array_diff_assoc( $previous, $fields ) );
		$explanation = $changed ? 'The following changed since approval: ' . implode( ', ', $changed ) . '. The requested date was not saved.' : 'The saved state differs from the earlier date review. The requested date was not saved.';
	}
	return RestTools\refreshed_error( $error, prepare_review( $operation, $state, $saved['changes'], $saved ), $saved, explanation: $explanation );
}

function apply_edit( $input ): array|\WP_Error {
	return apply( $input, 'approved', array( 'replace_pdf', 'replace_media', 'set_draft_date', ...PostDetails\OPERATIONS ) );
}

/**
 * Stage only the notice-specific operation.
 *
 * @param array $input Current draft and request details.
 */
function preview_routine_notice( $input ): array|\WP_Error {
	return preview( 'routine_notice', $input, array( 'service_date', 'attachment_id', 'pdf_sha256', 'design_verified', 'request_timing' ) );
}

/**
 * Serialise matching publications and use the existing owner-bound preview and conditional save.
 *
 * @param array $input Owner-bound token and current authorisation.
 */
function apply_routine_notice( $input ): array|\WP_Error {
	$permission = permission();
	if ( is_wp_error( $permission ) ) {
		return $permission;
	}
	$lock = RestTools\lock_item( 'routine_notice', 1 );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		return apply( $input, 'request_still_authorises_publication', array( 'routine_notice' ) );
	} finally {
		RestTools\conditional_delete( $lock[0], $lock[1] );
	}
}

function apply_publish( $input ): array|\WP_Error {
	return apply( $input, 'confirm_publish', array( 'publish', 'publish_page' ) );
}

function apply( $input, string $approval, array $operations ): array|\WP_Error {
	$checked = check( $input, array( 'preview_token', $approval ) );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	if ( true !== ( $input[ $approval ] ?? null ) ) {
		return RestTools\error( 'approval', 'Get explicit approval for the exact preview before applying.' );
	}
	$saved = RestTools\load_preview( $input['preview_token'] ?? null );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	$operation = $saved['operation'] ?? '';
	if ( ! in_array( $operation, $operations, true ) || ! in_array( $saved['kind'], array( 'post', 'page' ), true )
		|| ( isset( $saved['replacement_content_hash'] ) && ! RestTools\valid_digest( $saved['replacement_content_hash'] ) ) ) {
		return RestTools\error( 'token', 'Use the apply tool for the operation named in the preview.', 409 );
	}
	$id        = $saved['id'];
	$kind      = $saved['kind'];
	$unpublish = 'unpublish' === $operation;
	$editorial = in_array( $operation, array( 'replace_pdf', 'replace_media', 'publish_page', 'schedule', 'cancel_schedule', 'unpublish', 'restore_revision', ...PostDetails\OPERATIONS ), true );
	$lock      = RestTools\lock_item( $kind, $id );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}

	$card_lock = null;
	try {
		if ( 'migrate_legacy_blocks' === $operation || isset( $saved['changes']['migration_review'] ) || isset( $saved['changes']['migration_exception'] ) || 'restore_card_gap' === $operation ) {
			$card_lock = RestTools\lock_item( 'card_review', get_current_user_id() );
			if ( is_wp_error( $card_lock ) ) {
				return $card_lock;
			}
		}
		// Capture related rows before checking the approval, so an edit after that check cannot become the baseline.
		$related_fields    = array();
		$related_condition = in_array( $operation, array( 'set_draft_date', 'unpublish', 'routine_notice', ...PostDetails\OPERATIONS ), true ) ? RestTools\related_write_condition( $id, $kind, $related_fields ) : null;
		if ( '' === $related_condition ) {
			return RestTools\error( 'update_unverified', 'The item’s related fields could not be verified before saving the edit.', 503 );
		}
		$state = snapshot( $id, $kind, $editorial, ! $unpublish );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		if ( ! hash_equals( $saved['state_hash'], $state['review']['state_hash'] ) ) {
			return refresh_review( $operation, $state, $saved );
		}
		if ( null !== $related_condition ) {
			foreach ( $state['related_fields'] as $field => $reviewed ) {
				$stored = $related_fields[ $field ];
				if ( is_array( $reviewed ) && is_array( $stored ) ) {
					sort( $reviewed, SORT_NUMERIC );
					sort( $stored, SORT_NUMERIC );
				}
				if ( $reviewed !== $stored ) {
					return RestTools\error( 'post_guard', 'The reviewed categories, tags or featured image differ from the saved values. Read the item again.', 409 );
				}
			}
		}
		// Pre-upgrade publication previews did not ask the user to review the wording.
		if ( in_array( $operation, array( 'publish', 'publish_page', 'schedule' ), true ) && true !== ( $saved['publication_wording_reviewed'] ?? null ) ) {
			return refresh_review( $operation, $state, $saved );
		}
		$plan = plan( $operation, $state, $saved['changes'] );
		if ( is_wp_error( $plan ) ) {
			return 'church_connector_rest_pdf_target' === $plan->get_error_code() ? offer_pdf_correction( $plan, $state, $saved ) : $plan;
		}
		if ( in_array( $operation, array( 'replace_pdf', 'replace_media', ...PostDetails\OPERATIONS ), true ) && ! hash_equals( $saved['replacement_content_hash'] ?? '', hash( 'sha256', $plan['body']['content'] ) ) ) {
			return refresh_review( $operation, $state, $saved, 'The earlier approval does not cover the exact replacement markup. Review the current block selection.' );
		}
		if ( ! hash_equals( $saved['review'], hash( 'sha256', wp_json_encode( $plan['review'] ) ) ) ) {
			return refresh_review( $operation, $state, $saved );
		}
		if ( ! RestTools\consume_preview( $saved ) ) {
			return RestTools\error( 'token', 'The preview was replaced, discarded or used.', 409 );
		}
		if ( ( $unpublish || isset( $plan['source_page'] ) ) && ( get_current_user_id() !== $saved['owner'] || ! RestTools\preview_site_matches( $saved ) ) ) {
			return RestTools\error( 'site', 'The site or signed-in account changed during approval. Prepare a fresh preview.', 403 );
		}

		if ( isset( $plan['source_page'] ) ) {
			$source_condition = PageBody\source_condition( $plan );
			if ( '' === $source_condition ) {
				return RestTools\error( 'stale', 'The draft settings changed. Review both pages again.', 409 );
			}
			$related_condition .= $source_condition;
			$revision           = PageBody\recovery_revision( $state['post'] );
			if ( is_wp_error( $revision ) ) {
				return $revision;
			}
			$plan['recovery_revision_id'] = $revision;
			$plan['site_identity']        = $saved['site'];
		}
		if ( 'restore_card_gap' === $operation ) {
			$revision = PageBody\recovery_revision( $state['post'] );
			if ( is_wp_error( $revision ) ) {
				return $revision;
			}
			$plan['recovery_revision_id'] = $revision;
		}
		$created = array();
		if ( 'migrate_legacy_blocks' === $operation && ! Connector\CardMigration\mark( $id, $saved['changes'], $created ) ) {
			return RestTools\error( 'migration_guard', 'Cannot retain the approval guard. Review the draft again.', 409 );
		}
		$conditional_write = false;
		try {
			$review = commit( $state['post'], $plan, $editorial, $related_condition, $conditional_write );
			if ( $created && null !== $related_condition && ! $conditional_write && is_wp_error( $review ) ) {
				Connector\CardMigration\refused( $state['post'], $created );
			}
		} catch ( \Throwable $e ) {
			// WordPress callbacks can interrupt either the native save or its read-back.
			$review = RestTools\error( 'post_save', 'WordPress did not complete the save cleanly. Read the post before retrying.', 500 );
		}
		if ( isset( $plan['exception_id'] ) && $conditional_write ) {
			delete_transient( Connector\CardMigration\key_name() );
		}
		if ( $unpublish && $conditional_write && is_wp_error( $review ) ) {
			RestTools\audit( $saved, 'saved_needs_review' );
			return array(
				'site_url'          => Connector\bound_site(),
				'post'              => array(
					'kind' => $kind,
					'id'   => $id,
				),
				'former_public_url' => $plan['unpublish_context']['public_url'],
				'edit_url'          => get_edit_post_link( $id, 'raw' ),
				'saved'             => true,
				'verified'          => false,
				'message'           => 'WordPress wrote the status change but the final state could not be verified. Inspect the saved item before attempting another change.',
			);
		}
		if ( in_array( $operation, array( 'edit_block_field', 'replace_page_body', 'routine_notice' ), true ) && $conditional_write && is_wp_error( $review ) ) {
			RestTools\audit( $saved, 'saved_needs_review' );
			return array(
				'site_url' => Connector\bound_site(),
				'post'     => array(
					'kind' => $kind,
					'id'   => $id,
				),
				'saved'    => true,
				'verified' => false,
				'message'  => 'WordPress wrote the edit but the saved item could not be verified. Read its blocks before any further edit.',
			) + array_intersect_key( $plan, array( 'recovery_revision_id' => true ) );
		}
		if ( 'restore_card_gap' === $operation && $conditional_write && ! is_wp_error( $review ) ) {
			$review = Connector\CardMigration\finish_gap( $plan, $review );
		}
		if ( in_array( $operation, array( 'edit_draft_blocks', 'migrate_legacy_blocks', 'restore_card_gap' ), true ) && $conditional_write ) {
			$verified = ! is_wp_error( $review );
			RestTools\audit( $saved, $verified ? 'verified' : 'saved_needs_review' );
			return array(
				'site_url'    => Connector\bound_site(),
				'post'        => $verified ? $review['post'] : array(
					'kind' => $kind,
					'id'   => $id,
				),
				'saved'       => true,
				'verified'    => $verified,
				'preview_url' => set_url_scheme( get_preview_post_link( $id ), wp_parse_url( Connector\bound_site(), PHP_URL_SCHEME ) ),
				'message'     => $verified ? 'Saved content and metadata verified. Check the rendered draft for the intended result.' : 'WordPress wrote the draft but read-back failed. Inspect the saved draft before another edit.',
			) + array_intersect_key( $plan, array( 'recovery_revision_id' => true ) );
		}
		if ( is_wp_error( $review ) && $conditional_write && isset( $plan['poster'] ) ) {
			// The guarded SQL write succeeded. A failed check after that write must not invite another insertion.
			$poster_changed = 'church_connector_rest_poster_read_back' === $review->get_error_code();
			RestTools\audit( $saved, 'saved_needs_review' );
			return array(
				'site_url'        => Connector\bound_site(),
				'post'            => array(
					'kind' => $kind,
					'id'   => $id,
				),
				'poster_id'       => $plan['poster']['attachment_id'],
				'saved'           => true,
				'verified'        => false,
				'review_required' => $poster_changed ? 'poster' : 'saved_item',
				'message'         => ( $poster_changed ? 'WordPress saved the flyer edit. Its poster changed or could not be verified after the save.' : 'WordPress wrote the flyer edit, but the final saved item could not be verified.' ) . ' Do not repeat the edit. Read the existing flyer with get-details-blocks and inspect its Media Library poster before previewing a correction.',
			);
		}
		RestTools\audit( $saved, is_wp_error( $review ) ? 'error' : 'verified' );
		return $review;
	} finally {
		if ( is_array( $card_lock ) ) {
			RestTools\conditional_delete( $card_lock[0], $card_lock[1] );
		}
		RestTools\conditional_delete( $lock[0], $lock[1] );
	}
}

/**
 * Reopen the actual saved patterns and Media Library files at the native write boundary.
 *
 * @param array    $plan        Approved values.
 * @param string   $content     Proposed or stored body.
 * @param \WP_Post $destination Receiving item.
 * @param array    $expected    Pending native fields, empty for read-back.
 */
function file_dependencies_match( array $plan, string $content, \WP_Post $destination, array $expected = array() ): bool {
	if ( isset( $plan['poster'] ) ) {
		return PostDetails\poster_attachment( $plan['poster']['attachment_id'] ) === $plan['poster'];
	}
	if ( isset( $plan['media_pair'] ) ) {
		$pair = $plan['media_pair'];
		return Connector\Workbook\pair( $pair['previous']['attachment_id'], $pair['replacement']['attachment_id'], $pair['replacement']['sha256'], false ) === $pair;
	}
	if ( isset( $plan['pdf'] ) ) {
		$id = $plan['pdf']['attachment_id'];
		wp_cache_delete( $id, 'posts' );
		wp_cache_delete( $id, 'post_meta' );
		return PostFiles\attachment( $id ) === $plan['pdf'];
	}
	if ( empty( $plan['verify_files'] ) || ( empty( $plan['review']['file_blocks'] ) && empty( $plan['review']['synced_patterns'] ) ) ) {
		return true;
	}
	$files = PostFiles\content_files( $content );
	if ( is_wp_error( $files ) ) {
		return false;
	}
	$current = review_files( array( 'review' => PostFiles\describe_content( $files ) ) + $files, $destination, $expected );
	return ! is_wp_error( $current ) && ( $current['document_base'] ?? null ) === ( $plan['review']['document_base'] ?? null )
		&& $current['file_blocks'] === $plan['review']['file_blocks'] && ( $current['synced_patterns'] ?? array() ) === ( $plan['review']['synced_patterns'] ?? array() );
}

/** Keep native REST validation, permission callbacks, content filtering and save hooks. */
function commit( \WP_Post $post, array $plan, bool $editorial, ?string $related_condition, bool &$conditional_write = false ): array|\WP_Error {
	$id        = $post->ID;
	$protected = array_intersect_key(
		get_object_vars( $post ),
		array_flip( array( 'post_content', 'post_status', 'post_date', 'post_date_gmt', 'post_title', 'post_excerpt', 'post_type', 'post_author', 'post_password', 'post_parent' ) )
	);
	if ( null !== $related_condition ) {
		// Keep the native types for strict read-back, including integer post_parent and menu_order.
		$protected = array_intersect_key( get_object_vars( $post ), RestTools\metadata_columns( $post ) );
	} elseif ( 'draft' === $post->post_status && 'publish' === ( $plan['expected']['post_status'] ?? null ) ) {
		// First publication of a dated draft must also retain its reviewed empty discussion settings.
		foreach ( array( 'comment_status', 'ping_status' ) as $field ) {
			if ( '' === $post->$field ) {
				$protected[ $field ] = '';
			}
		}
	}
	$expected = $plan['expected'] + $protected;
	$path     = RestTools\route( $post->post_type, $id );
	if ( is_wp_error( $path ) ) {
		return $path;
	}
	$request = new \WP_REST_Request( 'POST', $path );
	$request->set_body_params( $plan['body'] );
	$unpublish = $plan['unpublish_context'] ?? null;
	$actor     = get_current_user_id();
	if ( null !== $unpublish || isset( $plan['source_page'] ) || isset( $plan['migration_site'] ) || ! empty( $plan['custom_html'] ) ) {
		$request->set_query_params( array( '_fields' => 'id,status' ) );
	}

	// Preserve the reviewed date through native saves, including undated drafts.
	$native_save = false;
	$prepare     = static function ( $prepared, $incoming ) use ( $request, &$native_save ) {
		if ( $incoming === $request && is_object( $prepared ) && ! is_wp_error( $prepared ) ) {
			$native_save         = true;
			$prepared->edit_date = true;
		}
		return $prepared;
	};
	// WordPress can reserialise block delimiters. Keep the reviewed bytes only
	// when the native result has exactly the same parsed blocks and inner HTML.
	$preserve_blocks = static function ( $data, $post_array ) use ( $id, $expected, $related_condition, $request, &$native_save ) {
		if ( $native_save && (int) ( $post_array['ID'] ?? 0 ) === $id && ( null === $related_condition || RestTools\is_rest_metadata_write( $request ) ) ) {
			$content = wp_unslash( $data['post_content'] );
			if ( $content !== $expected['post_content'] && parse_blocks( $content ) === parse_blocks( $expected['post_content'] ) ) {
				$data['post_content'] = wp_slash( $expected['post_content'] );
			}
		}
		return $data;
	};

	// Core's conditional UPDATE must reach ordinary database filters just once, with its predicates attached.
	$veto_priority = null === $related_condition ? PHP_INT_MAX : PHP_INT_MIN;
	$conflict      = false;
	$blocked       = false;
	$veto          = static function ( $sql ) use ( $id, $post, $expected, $plan, $related_condition, $request, $unpublish, $actor, &$conditional_write, &$blocked, &$conflict ) {
		if ( ! str_starts_with( ltrim( $sql ), 'UPDATE ' ) || ! RestTools\is_post_update_query( $id ) || ( null !== $related_condition && ! RestTools\is_rest_metadata_write( $request ) ) ) {
			return $sql;
		}
		if ( ( ! empty( $plan['custom_html'] ) || isset( $plan['migration_site'] ) ) && ( get_current_user_id() !== $actor || true !== permission()
			|| ( isset( $plan['migration_site'] ) && Connector\current_identity() !== $plan['migration_site'] )
			|| ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'unfiltered_html' ) ) ) {
			$conflict = true;
			$blocked  = true;
			return '';
		}
		if ( isset( $plan['section_guard'] ) ) {
			$guard  = $plan['section_guard'];
			$origin = Connector\SectionMigration\original( $guard );
			if ( is_wp_error( $origin ) || $origin['stamp'] !== $guard['original'] || ( $guard['results'] ?? null ) !== $origin['results'] || Connector\CardMigration\relationship( $guard['page'], $id ) !== $guard['link']
				|| ! Connector\MigrationEditor\available( $post ) || $guard['expires'] <= time() ) {
				$conflict = true;
			}
		}
		if ( isset( $plan['notice_guard'] ) ) {
			$notice_condition = RoutineNotices\storage_condition( $plan['notice_guard'], $id );
			if ( '' === $notice_condition || ! RoutineNotices\still_current( $plan, $id, $actor ) ) {
				$conflict = true;
			} else {
				$related_condition .= $notice_condition;
			}
		}
		if ( $conflict || ! file_dependencies_match( $plan, $expected['post_content'], $post, $expected ) || ( isset( $plan['preserve_event'] ) && wp_next_scheduled( 'publish_future_post', array( $id ) ) !== $plan['preserve_event'] ) ) {
			$conflict = true;
			$blocked  = true;
			return '';
		}
		if ( isset( $plan['exception_id'] ) ) {
			$transfer = $plan['review'];
			unset( $transfer['change']['migration_exception'] );
			if ( is_wp_error( Connector\CardMigration\accepted_exception( $transfer, $plan['exception_id'] ) ) ) {
				$conflict = true;
				$blocked  = true;
				return '';
			}
		}
		if ( isset( $plan['source_page'] ) && ( get_current_user_id() !== $actor || true !== permission() || Connector\current_identity() !== $plan['site_identity']
			|| ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'edit_post', $plan['source_page']->ID ) || ! PageBody\can_publish()
			|| ( isset( $plan['review']['change']['migration_review'] ) && ! Connector\CardMigration\reviewed( $post, $plan['source_page'], $plan['review']['change']['migration_review']['comparison_sha256'], $plan['review']['change']['migration_review']['automatic_pair'] ?? '' ) )
			|| ! PageBody\revision_matches( $plan['recovery_revision_id'], $post ) ) ) {
			$conflict = true;
			$blocked  = true;
			return '';
		}
		if ( null !== $unpublish ) {
			$type       = get_post_type_object( $post->post_type );
			$context    = Editorial\unpublish_context( $post );
			$expiry     = $plan['expiry_event'] ?? null;
			$authorised = null === $expiry ? true === permission() : (
				'post' === $post->post_type && 'draft' === $expected['post_status'] && Connector\is_bound()
				&& $actor === $expiry['owner'] && current_user_can( 'manage_options' ) && Connector\current_identity() === $expiry['site']
				&& Connector\PostExpiry\same_publication( $id, $expiry )
				&& $expiry['slug'] === $post->post_name && wp_timezone_string() === $expiry['zone']
				&& ( Connector\PostExpiry\schedules( $id )[ Connector\PostExpiry\key_of( $expiry ) ] ?? null ) === $expiry
			);
			// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Recheck the publish capability registered for this exact post type immediately before writing.
			if ( get_current_user_id() !== $actor || ! $authorised || ! $type || ! current_user_can( 'edit_post', $id ) || ! current_user_can( $type->cap->publish_posts ) || $context !== $unpublish ) {
				$conflict = true;
				$blocked  = true;
				return '';
			}
		}
		if ( null !== $related_condition ) {
			// The reviewed edit always changes the row. Zero affected rows means something changed after review.
			$columns = RestTools\metadata_columns( $post ) + array_intersect_key(
				get_object_vars( $post ),
				array_flip( array( 'post_modified', 'post_modified_gmt', 'to_ping', 'pinged', 'guid', 'comment_count' ) )
			);
			if ( wp_timezone_string() !== $plan['review']['timezone'] || 1 !== RestTools\conditional_post_update( $sql, $columns, $related_condition ) ) {
				$conflict = true;
				$blocked  = true;
				return '';
			}
			$conditional_write = true;
			return 'SELECT 1';
		}
		return $sql;
	};
	$verify        = static function ( $post_id, $data ) use ( $id, $post, $expected, $plan, $veto, $veto_priority, $related_condition, $request, &$conflict ) {
		if ( $id !== $post_id || ( null !== $related_condition && ! RestTools\is_rest_metadata_write( $request ) ) ) {
			return;
		}
		$stored   = RestTools\stored_post( $id );
		$conflict = ! $stored || get_object_vars( $stored ) !== get_object_vars( $post )
			|| wp_get_post_categories( $id ) !== $plan['review']['categories']
			|| ( isset( $plan['review']['document_base'] ) && ( ! isset( $data['post_name'] )
				|| document_base( $post, array( 'post_name' => $data['post_name'] ) + $expected ) !== $plan['review']['document_base'] ) )
			|| ( isset( $plan['minimum_schedule_timestamp'] ) && $plan['minimum_schedule_timestamp'] < time() + MINUTE_IN_SECONDS );
		foreach ( $expected as $key => $value ) {
			if ( (string) ( $data[ $key ] ?? '' ) !== (string) $value ) {
				$conflict = true;
				break;
			}
		}
		add_filter( 'query', $veto, $veto_priority );
	};

	$prepare_hook = 'rest_pre_insert_' . $post->post_type;
	add_filter( $prepare_hook, $prepare, PHP_INT_MAX, 2 );
	$preserve_discussion = RestTools\draft_discussion_filter( $post, $expected, $request );
	if ( $preserve_discussion ) {
		add_filter( 'wp_insert_post_data', $preserve_discussion, PHP_INT_MIN, 2 );
	}
	add_filter( 'wp_insert_post_data', $preserve_blocks, PHP_INT_MAX, 2 );
	add_action( 'pre_post_update', $verify, PHP_INT_MAX, 2 );
	if ( null !== $unpublish || isset( $plan['recovery_revision_id'] ) ) {
		// Keep the withdrawal history or the pre-transfer recovery revision during this save.
		$keep_revisions = static function ( $revisions, $post_id ) use ( $id, &$conditional_write ) {
			return $conditional_write && $id === $post_id ? array() : $revisions;
		};
		add_filter( 'wp_save_post_revision_revisions_before_deletion', $keep_revisions, PHP_INT_MAX, 2 );
	}
	try {
		$response = RestTools\checked_response( rest_do_request( $request ) );
	} finally {
		if ( isset( $keep_revisions ) ) {
			remove_filter( 'wp_save_post_revision_revisions_before_deletion', $keep_revisions, PHP_INT_MAX );
		}
		remove_filter( $prepare_hook, $prepare, PHP_INT_MAX );
		if ( $preserve_discussion ) {
			remove_filter( 'wp_insert_post_data', $preserve_discussion, PHP_INT_MIN );
		}
		remove_filter( 'wp_insert_post_data', $preserve_blocks, PHP_INT_MAX );
		remove_action( 'pre_post_update', $verify, PHP_INT_MAX );
		remove_filter( 'query', $veto, $veto_priority );
	}
	if ( $conflict ) {
		return $blocked
			? RestTools\error( 'post_guard', 'WordPress would save a different result or the post changed. Check the post and prepare a fresh preview.', 409 )
			: RestTools\error( 'post_read_back', 'A customised save could not be verified. Inspect the stored post before retrying.', 409 );
	}
	if ( is_wp_error( $response ) || $response->get_status() >= 400 ) {
		return RestTools\error( 'post_save', 'WordPress refused or could not complete the save. Read the post before retrying.', is_wp_error( $response ) ? 500 : $response->get_status() );
	}
	if ( null !== $related_condition && ! $conditional_write ) {
		return RestTools\error( 'post_read_back', 'The native conditional edit could not be verified. Inspect the saved item before retrying.', 409 );
	}
	$after = snapshot( $id, $post->post_type, $editorial, null === $unpublish );
	if ( is_wp_error( $after ) ) {
		return $after;
	}
	foreach ( $expected as $key => $value ) {
		if ( $after['post']->$key !== $value ) {
			return RestTools\error( 'post_read_back', 'WordPress saved different values. Read the post before making another change.', 409 );
		}
	}
	if ( ! file_dependencies_match( $plan, $after['post']->post_content, $after['post'] ) ) {
		if ( isset( $plan['poster'] ) ) {
			return RestTools\error( 'poster_read_back', 'The saved poster could not be verified.', 409 );
		}
		return RestTools\error( 'post_read_back', 'A reviewed file or synced pattern changed during the save. Inspect the post and its publication status before retrying.', 409 );
	}
	if ( isset( $plan['recovery_revision_id'] ) && ! PageBody\revision_matches( $plan['recovery_revision_id'], $post ) ) {
		return RestTools\error( 'post_read_back', 'Check the retained recovery revision before any further write.', 409 );
	}
	if ( isset( $plan['source_page'] ) ) {
		$source = snapshot( $plan['source_page']->ID, 'page' );
		$change = $plan['review']['change'];
		if ( is_wp_error( $source ) || $change['source']['state_hash'] !== $source['review']['state_hash']
			|| get_page_template_slug( $source['post'] ) !== $change['source_template']
			|| get_page_template_slug( $id ) !== $change['destination_template'] || get_permalink( $id ) !== $change['public_url']
			|| ! PageBody\revision_matches( $plan['recovery_revision_id'], $post ) ) {
			return RestTools\error( 'post_read_back', 'Inspect both pages and the recovery revision before another edit.', 409 );
		}
	}
	if ( isset( $plan['related_fields'] ) && $after['related_fields'] !== $plan['related_fields'] ) {
		return RestTools\error( 'post_read_back', 'The reviewed categories, tags or featured image changed during saving. Inspect the draft.', 409 );
	}
	if ( null !== $unpublish && Editorial\unpublish_dependencies( $after['post'] ) !== array_diff_key( $unpublish, array( 'public_url' => true ) ) ) {
		return RestTools\error( 'post_read_back', 'A reviewed publication dependency changed during saving. Inspect the item and its public links.', 409 );
	}
	if ( $after['review']['categories'] !== $plan['review']['categories'] ) {
		return RestTools\error( 'post_read_back', 'The post categories changed during the save. Review the post.', 409 );
	}
	if ( array_key_exists( 'schedule_timestamp', $plan ) ) {
		$event = wp_next_scheduled( 'publish_future_post', array( $id ) );
		if ( $event !== $plan['schedule_timestamp'] ) {
			return RestTools\error( 'post_read_back', 'The status was saved but the WordPress publication event could not be verified. Check the post and WP-Cron before retrying.', 409 );
		}
	}
	return array(
		'site_url' => Connector\bound_site(),
		'post'     => $after['review'],
		'verified' => true,
	) + array_intersect_key( $plan, array( 'recovery_revision_id' => true ) ) + ( isset( $source ) ? array( 'source' => $source['review'] ) : array() ) + ( isset( $plan['poster'] ) || isset( $source ) ? array( 'saved' => true ) : array() )
		+ ( null === $unpublish ? array() : array(
			'saved'             => true,
			'former_public_url' => $unpublish['public_url'],
			'edit_url'          => get_edit_post_link( $id, 'raw' ),
		) )
		+ ( 'publish' === $after['post']->post_status ? array( 'permalink' => get_permalink( $id ) ) : array() );
}

function register_abilities(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! Connector\feature_enabled( 'rest_tools' ) || ! Connector\feature_enabled( 'generatepress_bridge' ) ) {
		return;
	}
	$site    = array(
		'site_url' => array(
			'type' => 'string',
			'enum' => array( Connector\bound_site() ),
		),
	);
	$id      = array(
		'type'    => 'integer',
		'minimum' => 1,
	);
	$token   = array(
		'type'    => 'string',
		'pattern' => '^[a-f0-9]{64}$',
	);
	$target  = $site + array( 'id' => $id );
	$state   = $target + array( 'state_hash' => $token );
	$approve = array(
		'type'  => 'boolean',
		'const' => true,
	);
	$apply   = $site + array( 'preview_token' => $token );

	$tools                              = array(
		'get-post-workflow'       => array(
			'Read a post for the reviewed workflow',
			'Read an editable post or draft, its saved site-local date, category IDs, numbered File blocks with stored links, and state_hash. File blocks are numbered from 1 in document order, including inside groups.',
			'get_post_workflow',
			$target,
		),
		'preview-pdf-replacement' => array(
			'Preview a PDF File block replacement',
			'Preview updating one numbered core/file block using a same-site Media Library PDF ID and a descriptive plain-text label. Preserve preview height, other blocks and post status. Use the latest get-post-workflow hash for posts or get-publication-workflow hash for pages and scheduled items.',
			'preview_pdf',
			$state + array(
				'kind'          => array(
					'type' => 'string',
					'enum' => array( 'post', 'page' ),
				),
				'file_block'    => $id,
				'attachment_id' => $id,
				'label'         => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => 300,
				),
			),
		),
		'preview-draft-date'      => array(
			'Preview saving a draft publication date',
			'Preview saving an explicit site-local date YYYY-MM-DD (midnight) or YYYY-MM-DDTHH:MM:SS on a draft. Past dates are allowed. The draft stays a draft. Use the latest get-post-workflow hash for posts or get-publication-workflow hash for pages and scheduled items.',
			'preview_date',
			$state + array(
				'date_local' => array(
					'type'      => 'string',
					'minLength' => 10,
					'maxLength' => 19,
				),
			),
		),
		'apply-post-edit'         => array(
			'Apply a confirmed page body, block, flyer, Details, PDF or draft date edit',
			'Apply only the approved live page body replacement from a draft, saved block field edit (immediately visible on a published item), draft block edit, whole flyer, flyer poster correction, Details block creation, summary edit, PDF or media replacement or draft date preview. This cannot publish or schedule a post. Check verified. When saved is true and verified is false, inspect the saved item and any indicated review_required details before any correction. Do not repeat the edit.',
			'apply_edit',
			$apply + array( 'approved' => $approve ),
		),
		'preview-routine-notice'  => array(
			'Review a routine weekly PDF notice',
			'For a site with a saved notice reference and standing approval, verify the reference, saved draft, rendered design and listing rule. Pass the current request timing, printed service date (YYYY-MM-DD), Media Library ID and SHA-256 of the supplied original.',
			'preview_routine_notice',
			$state + array(
				'service_date'    => array(
					'type'   => 'string',
					'format' => 'date',
				),
				'attachment_id'   => $id,
				'pdf_sha256'      => $token,
				'design_verified' => array( 'type' => 'boolean' ),
				'request_timing'  => array(
					'type' => 'string',
					'enum' => array( 'publish_now', 'hold', 'schedule', 'draft_only' ),
				),
			),
		),
		'apply-routine-notice'    => array(
			'Publish a verified routine notice under standing approval',
			'PUBLISH the exact verified weekly PDF notice. Re-read the current request and confirm its immediate-publication authority still applies. Check the public listing and original PDF afterwards.',
			'apply_routine_notice',
			$apply + array( 'request_still_authorises_publication' => $approve ),
		),
		'preview-draft-publish'   => array(
			'Preview immediate public publication of a draft',
			'Preview publishing one draft immediately using its saved site-local date. Follow wording_review for the complete wording and saved excerpt. Show the site, post ID, title, categories, date and File blocks. Obtain explicit approval for this preview.',
			'preview_publish',
			$state,
		),
		'apply-draft-publish'     => array(
			'Publish the explicitly confirmed draft post or page',
			'PUBLISH: Immediately publish the exact draft post or page after approval of the wording, any saved excerpt, publication date and files shown in its preview. Rechecks current WordPress permissions and reviewed state. Returns the verified published item and permalink.',
			'apply_publish',
			$apply + array( 'confirm_publish' => $approve ),
		),
	);
	$tools['preview-media-replacement'] = array(
		'Preview replacing a superseded download',
		'Preview one numbered core/file block. Supply previous_id and a different same-type attachment_id with its approved replacement_sha256. Verifies the public download. Apply separately with apply-post-edit. This never deletes media.',
		'preview_media',
		$tools['preview-pdf-replacement'][3] + array(
			'previous_id'        => $id,
			'replacement_sha256' => $token,
		),
	);
	foreach ( $tools as $name => $definition ) {
		list( $label, $description, $callback, $properties ) = $definition;
		$readonly = 'get-post-workflow' === $name;
		wp_register_ability(
			'church-connector/' . $name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => 'church-connector',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $properties,
					'required'             => array_values( array_diff( array_keys( $properties ), array( 'kind' ) ) ),
					'additionalProperties' => false,
				),
				'permission_callback' => __NAMESPACE__ . '\\permission',
				'execute_callback'    => __NAMESPACE__ . '\\' . $callback,
				'meta'                => array(
					'show_in_rest' => false,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => $readonly,
						'destructive' => str_starts_with( $name, 'apply-' ),
						'idempotent'  => $readonly,
					),
				),
			)
		);
	}
}

add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_abilities' );
