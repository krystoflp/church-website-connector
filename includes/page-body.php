<?php
/**
 * Replace a published page's saved body from a reviewed draft on the bound site.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\PageBody;

use ChurchWebsiteConnector\CardMigration;
use ChurchWebsiteConnector\LegacyBlocks;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

/**
 * Stage a body-only change through the shared editorial preview workflow.
 *
 * @param array $input Bound site, page IDs and reviewed state hashes.
 * @return array|\WP_Error The staged review or a refusal.
 */
function preview( $input ): array|\WP_Error {
	return PostTools\preview( 'replace_page_body', $input, array( 'source_id', 'source_state_hash', 'migration_review', 'migration_exception' ), true );
}

/**
 * Whether this account can publish using the site's registered page capability.
 *
 * @return bool Whether the account can approve changes to the public page body.
 */
function can_publish(): bool {
	$type = get_post_type_object( 'page' );
	// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Use the capability registered for this site's page type.
	return $type && current_user_can( $type->cap->publish_posts );
}

/**
 * Read both saved bodies and validate what the current user can publish.
 *
 * @param array $state Published destination snapshot.
 * @param array $input Draft ID and state hash.
 * @return array|\WP_Error The exact content update and its dependencies, or a refusal.
 */
function plan( array $state, array $input ): array|\WP_Error {
	$plan = inspect_transfer( $state, $input );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	$page      = $state['post'];
	$draft     = $plan['source_page'];
	$migration = LegacyBlocks\needs_review( $page->post_content, $draft->post_content ) || get_post_meta( $draft->ID, '_churchweb_card_review', true );
	if ( ! $migration && isset( $input['migration_review']['automatic_pair'] ) ) {
		return RestTools\error( 'migration_pair', 'Automatic transfer requires a current migration.', 409 );
	}
	if ( array_key_exists( 'migration_exception', $input ) ) {
		if ( ! $migration || array_key_exists( 'migration_review', $input ) || ! RestTools\valid_digest( $input['migration_exception'] ) ) {
			return RestTools\error( 'migration_route', 'Choose one migration review route for this transfer.', 409 );
		}
		$accepted = CardMigration\accepted_exception( $plan['review'], $input['migration_exception'] );
		if ( is_wp_error( $accepted ) ) {
			return $accepted;
		}
		$plan['review']['change']['migration_exception'] = $accepted;
		$plan['exception_id']                            = $input['migration_exception'];
	} elseif ( $migration ) {
		$checks = $input['migration_review'] ?? null;
		if ( ! is_array( $checks ) || ! is_string( $checks['comparison_sha256'] ?? null )
			|| ( isset( $checks['automatic_pair'] ) && ! RestTools\valid_digest( $checks['automatic_pair'] ) )
			|| ! CardMigration\reviewed( $page, $draft, $checks['comparison_sha256'], $checks['automatic_pair'] ?? '' )
			|| ! preg_match( '/\A[a-f0-9]{64}\z/', $checks['comparison_sha256'] ) || ( isset( $checks['automatic_pair'] ) ? 6 : 5 ) !== count( $checks )
			|| true !== ( $checks['appearance'] ?? null ) || true !== ( $checks['behaviour'] ?? null )
			|| true !== ( $checks['accessibility'] ?? null ) || true !== ( $checks['recovery'] ?? null ) ) {
			return RestTools\error( 'migration_review', 'Removing legacy GenerateBlocks requires the evidence digest and a completed visual, functional, accessibility and recovery review.', 409 );
		}
		$plan['review']['change']['migration_review'] = $checks;
	}
	return $plan;
}

/**
 * Read the exact transfer for assessment. Only plan() can authorise staging.
 *
 * @param array $state Published destination snapshot.
 * @param array $input Draft ID and state hash.
 */
function inspect_transfer( array $state, array $input ): array|\WP_Error {
	$page = $state['post'];
	$id   = $input['source_id'] ?? null;
	if ( 'page' !== $page->post_type || 'publish' !== $page->post_status || '' !== $page->post_password
		|| ! is_int( $id ) || $id < 1 || $id === $page->ID ) {
		return RestTools\error( 'page_body_target', 'Choose a public published page and a separate draft page on this site.', 409 );
	}
	if ( ! can_publish() ) {
		return RestTools\error( 'page_body_permission', 'Publishing the replacement body requires permission to publish pages.', 403 );
	}
	$source = PostTools\snapshot( $id, 'page' );
	if ( is_wp_error( $source ) ) {
		return $source;
	}
	$draft = $source['post'];
	if ( 'draft' !== $draft->post_status || '' !== $draft->post_password || '' === trim( $draft->post_content ) ) {
		return RestTools\error( 'page_body_source', 'Choose a nonempty saved draft page without password protection.', 409 );
	}
	if ( ! is_string( $input['source_state_hash'] ?? null ) || ! hash_equals( $source['review']['state_hash'], $input['source_state_hash'] ) ) {
		return RestTools\error( 'stale', 'The draft changed. Read both pages and prepare a new preview.', 409 );
	}
	if ( $page->post_content === $draft->post_content ) {
		return RestTools\error( 'unchanged', 'These pages already have the same saved body.', 409 );
	}
	if ( strlen( $page->post_content ) + strlen( $draft->post_content ) > 64000 || ! wp_revisions_enabled( $page ) ) {
		return RestTools\error( 'page_body_review', 'Page revisions must be enabled and the two bodies must fit the 64,000-byte revision comparison.', 409 );
	}
	$files = PostTools\review_files( $source, $page, array( 'post_content' => $draft->post_content ) );
	if ( is_wp_error( $files ) ) {
		// A draft file correction belongs to the source page, which has its own approval.
		return RestTools\error( 'page_body_files', 'A file or synced pattern in the draft needs review. Correct the source draft and preview the transfer again.', 409 );
	}
	$review = $state['review'];
	unset( $review['synced_patterns'], $review['pattern_review_issue'] );
	$review           = array_replace( $review, array_intersect_key( $files, array_flip( array( 'file_blocks', 'synced_patterns', 'document_base' ) ) ) );
	$review['change'] = array(
		'public_url'            => get_permalink( $page ),
		'changes_live_page'     => true,
		'source'                => $source['review'],
		'source_featured_media' => $source['related_fields']['featured_media'] ?? 0,
		'source_template'       => get_page_template_slug( $draft ),
		'destination_template'  => get_page_template_slug( $page ),
		'before'                => $page->post_content,
		'after'                 => $draft->post_content,
	);
	return array(
		'review'         => $review,
		'body'           => array( 'content' => $draft->post_content ),
		'expected'       => array( 'post_content' => $draft->post_content ),
		'related_fields' => $state['related_fields'],
		'verify_files'   => true,
		'source_page'    => $draft,
	);
}

/**
 * Require a recoverable pre-edit revision, including for previously imported pages.
 *
 * @param \WP_Post $page Reviewed destination.
 * @return int|\WP_Error The recovery revision ID or a refusal.
 */
function recovery_revision( \WP_Post $page ): int|\WP_Error {
	if ( wp_revisions_enabled( $page ) ) {
		wp_save_post_revision( $page->ID );
		$revisions = wp_get_post_revisions(
			$page->ID,
			array(
				'posts_per_page' => 1,
				'name'           => $page->ID . '-revision-v1',
			)
		);
		$revision  = array_first( $revisions );
		if ( $revision && revision_matches( $revision->ID, $page ) ) {
			return $revision->ID;
		}
	}
	return RestTools\error( 'page_body_revision', 'WordPress could not retain an exact recovery revision. Read the published page again.', 409 );
}

/**
 * Check all the fields the normal revision restore would copy.
 *
 * @param int      $id   Recovery revision ID.
 * @param \WP_Post $page Original destination.
 * @return bool Whether the revision can restore the reviewed page.
 */
function revision_matches( int $id, \WP_Post $page ): bool {
	$revision = wp_get_post_revision( $id );
	return $revision && $page->ID === $revision->post_parent && ! wp_is_post_autosave( $id )
		&& $page->post_title === $revision->post_title && $page->post_excerpt === $revision->post_excerpt && $page->post_content === $revision->post_content;
}

/**
 * Include the draft row and both template choices in the destination's conditional UPDATE.
 * LIMIT materialises the same-table read on MySQL.
 *
 * @param array $plan Approved transfer.
 * @return string Prepared conditions, or an empty string on conflict.
 */
function source_condition( array $plan ): string {
	global $wpdb;
	$source = $plan['source_page'];
	$fields = array();
	$guard  = RestTools\related_write_condition( $source->ID, 'page', $fields );
	if ( '' === $guard || $fields['featured_media'] !== $plan['review']['change']['source_featured_media'] ) {
		return '';
	}
	foreach ( array(
		$source->ID           => 'source_template',
		$plan['review']['id'] => 'destination_template',
	) as $id => $key ) {
		$template = $plan['review']['change'][ $key ];
		$where    = $wpdb->prepare( "FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_page_template'", $id );
		$guard   .= '' === $template
			? " AND NOT EXISTS (SELECT 1 $where AND meta_value NOT IN ('', 'default'))"
			: " AND EXISTS (SELECT 1 $where" . $wpdb->prepare( ' AND HEX(meta_value) = HEX(%s))', $template );
	}
	$columns = RestTools\metadata_columns( $source ) + array( 'post_modified_gmt' => $source->post_modified_gmt );
	$matches = array();
	foreach ( $columns as $column => $value ) {
		$matches[] = $wpdb->prepare( 'HEX(CAST(%i AS CHAR)) = HEX(%s)', $column, $value );
	}
	return $guard . $wpdb->prepare( " AND EXISTS (SELECT 1 FROM (SELECT * FROM {$wpdb->posts} WHERE ID = %d LIMIT 1) AS reviewed_source WHERE ", $source->ID )
		. implode( ' AND ', $matches ) . ')';
}
