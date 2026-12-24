<?php
/**
 * Isolated section preparation and an atomic legacy draft edit.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\SectionMigration;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\BlockFields;
use ChurchWebsiteConnector\CardMigration as Review;
use ChurchWebsiteConnector\LegacyBlocks;
use ChurchWebsiteConnector\MigrationEditor;
use ChurchWebsiteConnector\PostDetails;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

/**
 * Describe a root without fetching other owners or running content.
 *
 * @param array  $section Located root.
 * @param array  $row Source location.
 * @param string $source Exact block markup.
 * @param string $kind Owner type.
 */
function classify( array $section, array $row, string $source, string $kind ): array {
	$attrs  = $row['attrs'];
	$family = $attrs['variantRole'] ?? substr( $row['name'], 15 );
	$family = is_string( $family ) && in_array( $family, array( 'headline', 'button', 'image', 'button-container', 'container', 'grid', 'query-loop', 'accordion', 'tabs' ), true ) ? $family : 'unknown';
	$route  = in_array( $family, array( 'query-loop', 'accordion', 'tabs' ), true ) ? 'rebuild' : 'native';
	$reason = 'Check the matching editor, site styles and rendered behaviour.';
	if ( 'headline' === $family && empty( $attrs['useDynamicData'] ) ) {
		$html = trim( parse_blocks( $source )[0]['innerHTML'] ?? '' );
		if ( ! preg_match( '~\A<(h[1-6])(?: class="[-a-zA-Z0-9_ ]+")?>([^<>]*)</\1>\z~', $html, $parts )
			|| ! empty( $attrs['anchor'] ) || ! empty( $attrs['dynamicLinkType'] ) || str_contains( $html, '{{' ) ) {
			$route  = 'manual';
			$reason = 'Review linked, formatted or bound wording.';
		} elseif ( '' === trim( html_entity_decode( $parts[2], ENT_QUOTES, 'UTF-8' ) ) ) {
			$route = 'empty';
		}
	}
	if ( 'container' === $family && 1 === substr_count( $source, '<!--' ) && str_ends_with( trim( $source ), '/-->' ) && empty( $attrs['useDynamicData'] ) ) {
		$route = 'empty';
	}
	if ( 'empty' === $route ) {
		$reason = 'Measure adjacent spacing and approve removal separately from conversion.';
		if ( ( 'headline' === $family && ! in_array( $parts[1] ?? '', array( 'h2', 'h3' ), true ) )
			|| array_diff( array_keys( $attrs ), array( 'uniqueId', 'blockVersion', 'element', 'isDynamic' ) ) ) {
			$route = 'manual';
		}
	}
	if ( $section['blockers'] || 'unknown' === $family || $row['parent'] ) {
		$route  = 'manual';
		$reason = 'Review blockers, parent and child structure before conversion.';
	}
	if ( 'post' === $kind ) {
		$route  = 'manual';
		$reason = 'Use the installed post editor. Automatic page review requires a page pair.';
	}
	if ( ! in_array( $kind, array( 'page', 'post' ), true ) || in_array( 'legacy_global_style', $section['blockers'], true ) ) {
		$route  = 'shared';
		$reason = 'Map shared uses and compare representative templates before changing the definition.';
	}
	return array(
		'family'      => $family,
		'references'  => references( array( $row ) ),
		'route'       => $route,
		'reason'      => $reason,
		'fingerprint' => hash( 'sha256', wp_json_encode( array( $source, $kind, array_diff_key( $section, array( 'block' => true ) ), versions() ) ) ),
	);
}

/** Fingerprint editor behaviour separately from the website identity. */
function versions(): array {
	return array(
		'connector'          => Connector\VERSION,
		'editor_wordpress'   => get_bloginfo( 'version' ),
		'generateblocks'     => defined( 'GENERATEBLOCKS_VERSION' ) ? GENERATEBLOCKS_VERSION : null,
		'generateblocks_pro' => defined( 'GENERATEBLOCKS_PRO_VERSION' ) ? GENERATEBLOCKS_PRO_VERSION : null,
		'theme'              => get_template(),
		'theme_version'      => wp_get_theme( get_template() )->get( 'Version' ),
	);
}

/**
 * Report explicit saved references only. Never render a template or expose a style name.
 *
 * @param array $blocks Numbered saved blocks.
 */
function references( array $blocks ): array {
	$refs = array();
	foreach ( $blocks as $block ) {
		$a = $block['attrs'];
		if ( 'core/block' === $block['name'] && is_int( $a['ref'] ?? null ) ) {
			$refs[] = 'pattern:' . $a['ref'];
		}
		if ( ! empty( $a['globalStyleId'] ) && is_scalar( $a['globalStyleId'] ) ) {
			$refs[] = 'style:' . hash( 'sha256', (string) $a['globalStyleId'] );
		}
		if ( 'core/template-part' === $block['name'] && is_string( $a['slug'] ?? null ) ) {
			$refs[] = 'part:' . hash( 'sha256', $a['slug'] );
		}
		if ( is_int( $a['postId'] ?? null ) && ! empty( $a['useDynamicData'] ) ) {
			$refs[] = 'post:' . $a['postId'];
		}
	}
	return array_values( array_unique( $refs ) );
}

/**
 * Bind ordered public post results without executing arbitrary block callbacks.
 * Unsupported query shapes cannot support an automatic comparison.
 *
 * @param array $blocks All saved locations, including unselected siblings.
 */
function query_results( array $blocks ): string|\WP_Error {
	$results = array();
	foreach ( $blocks as $block ) {
		$name = $block['name'];
		$a    = $block['attrs'];
		if ( ! in_array( $name, array( 'core/latest-posts', 'core/query', 'generateblocks/query', 'generateblocks/query-loop' ), true ) ) {
			continue;
		}
		$latest = 'core/latest-posts' === $name;
		$query  = $latest ? $a : ( $a['query'] ?? array() );
		$keys   = $latest ? array( 'postsToShow', 'order', 'orderBy', 'displayPostDate', 'className', 'style', 'align', 'layout', 'columns' ) : array( 'post_type', 'posts_per_page', 'order', 'orderby' );
		$error  = RestTools\error( 'section_query', 'Check filtered, inherited, large or unsupported queries separately before conversion.', 409 );
		if ( 'core/query' === $name || ! is_array( $query ) || array_diff( array_keys( $query ), $keys ) || ! empty( $a['inheritQuery'] )
			|| 'post' !== ( $query['post_type'] ?? 'post' ) || count( $results ) >= 6 ) {
			return $error;
		}
		$count = $query[ $latest ? 'postsToShow' : 'posts_per_page' ] ?? ( $latest ? 5 : (int) get_option( 'posts_per_page' ) );
		$order = $query['order'] ?? 'desc';
		$by    = $query[ $latest ? 'orderBy' : 'orderby' ] ?? 'date';
		if ( ! is_int( $count ) || $count < 1 || $count > 20 || ! in_array( $order, array( 'asc', 'desc', 'ASC', 'DESC' ), true ) || ! in_array( $by, array( 'date', 'title', 'modified', 'ID' ), true ) ) {
			return $error;
		}
		$posts = get_posts(
			array(
				'post_status'      => 'publish',
				'posts_per_page'   => $count,
				'order'            => $order,
				'orderby'          => $by,
				'cache_results'    => false,
				'suppress_filters' => false,
			)
		);
		if ( count( $posts ) > $count ) {
			return $error;
		}
		$rows = array();
		foreach ( $posts as $post ) {
			if ( $post->post_password || ! is_post_publicly_viewable( $post ) ) {
				return $error;
			}
			$rows[] = array( $post->ID, get_the_title( $post ), get_permalink( $post ), $post->post_date, $post->post_modified_gmt, hash( 'sha256', $post->post_content ), $post->post_excerpt, get_the_post_thumbnail_url( $post, 'full' ) );
		}
		$results[] = $rows;
	}
	return hash( 'sha256', wp_json_encode( $results ) );
}

/**
 * Bind explicitly chosen shared definitions without running their code.
 *
 * @param array $ids Bounded selection of shared owners.
 * @param array $locations Collected query locations.
 */
function contexts( array $ids, array &$locations ): array|\WP_Error {
	$hashes = array();
	foreach ( $ids as $id ) {
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, array( 'gp_elements', 'gblocks_global_style', 'wp_block', 'wp_template', 'wp_template_part', 'gblocks_templates' ), true )
			|| 'publish' !== $post->post_status || $post->post_password || ! current_user_can( 'edit_post', $id ) || strlen( $post->post_content ) > MB_IN_BYTES ) {
			return RestTools\error( 'section_context', 'Check the selected shared definitions and permissions.', 409 );
		}
		if ( has_blocks( $post->post_content ) ) {
			$blocks = PostDetails\locations( $post->post_content );
			if ( is_wp_error( $blocks ) ) {
				return $blocks;
			}
			$locations = array_merge( $locations, $blocks );
		}
		$meta = get_post_meta( $id );
		unset( $meta['_edit_lock'], $meta['_edit_last'] );
		$hashes[ $id ] = hash( 'sha256', wp_json_encode( array( $post->post_type, $post->post_content, $post->post_modified_gmt, $meta ) ) );
	}
	return $hashes;
}

/**
 * Recompute from the complete published page, even during approval and transfer.
 *
 * @param array $job Selected pair.
 */
function original( array $job ): array|\WP_Error {
	$state = PostTools\snapshot( $job['page'], 'page', true );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	$page    = $state['post'];
	$content = $page->post_content;
	if ( 'publish' !== $page->post_status || $page->post_password || ! MigrationEditor\idle( $page ) || ! wp_revisions_enabled( $page ) || strlen( $content ) > 64000
		|| ! current_user_can( 'edit_post', $page->ID ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
		return MigrationEditor\stale();
	}
	$blocks = PostDetails\locations( $content );
	if ( is_wp_error( $blocks ) ) {
		return $blocks;
	}
	$scan      = LegacyBlocks\analyse( $blocks, $content, 'page' );
	$rows      = array();
	$parts     = array();
	$sources   = LegacyBlocks\source_state(
		$blocks,
		array(
			'start' => 0,
			'end'   => strlen( $content ),
		)
	);
	$locations = $blocks;
	$contexts  = contexts( $job['context_ids'], $locations );
	if ( is_wp_error( $contexts ) ) {
		return $contexts;
	}
	$results = query_results( $locations );
	if ( is_wp_error( $sources ) ) {
		return $sources;
	}
	if ( is_wp_error( $results ) ) {
		return $results;
	}
	foreach ( $scan['sections'] as $section ) {
		$id = $section['section_id'];
		if ( ! in_array( $id, $job['sections'], true ) ) {
			continue;
		}
		$block = $blocks[ $section['block'] ];
		$type  = $section['assessment'];
		if ( ! in_array( $type['route'], array( 'native', 'rebuild', 'empty' ), true )
			|| ( 'empty' === $type['route'] ) !== in_array( $id, $job['remove'], true ) ) {
			return RestTools\error( 'section_scope', 'Review unsupported sections and explicitly select each eligible empty removal.', 409 );
		}
		$rows[]  = array(
			'section' => $section,
			'source'  => substr( $content, $block['start'], $block['end'] - $block['start'] ),
			'start'   => $block['start'],
			'end'     => $block['end'],
		);
		$parts[] = array(
			'id'     => $id,
			'family' => $type['family'],
			'route'  => $type['route'],
			'block'  => $section['block'],
		);
	}
	if ( $scan['unknown_blocks'] || array_column( $parts, 'id' ) !== $job['sections'] ) {
		return RestTools\error( 'section_order', 'Choose unique supported roots in source order. Resolve unknown blocks first.', 409 );
	}
	$context               = array(
		$contexts,
		$state['review'],
		$content,
		$parts,
		$sources,
		versions(),
		get_permalink( $page ),
		get_page_template_slug( $page ),
		get_page_template_slug( $job['draft'] ),
		get_stylesheet(),
		wp_get_theme()->get( 'Version' ),
		wp_get_custom_css(),
		get_theme_mods(),
	);
	$prior                 = $context;
	$prior[5]['connector'] = '2.15.0';
	return array(
		'prior_stamp' => hash( 'sha256', wp_json_encode( $prior ) ),
		'results'     => $results,
		'stamp'       => hash( 'sha256', wp_json_encode( $context ) ),
		'map'         => array( 'sections' => $parts ),
		'rows'        => $rows,
		'state'       => $state,
	);
}

/**
 * Existing ordinary copies only. Selection alone cannot create or save a draft.
 *
 * @param array $input Authorised selection.
 */
function begin( array $input ): array|\WP_Error {
	$ids    = $input['sections'] ?? array();
	$remove = $input['remove'] ?? array();
	$id     = $input['draft_id'] ?? 0;
	$active = Review\status();
	if ( ! is_array( $ids ) || ! is_array( $input['context_ids'] ?? array() ) || count( $input['context_ids'] ?? array() ) > 12 || ! is_array( $remove ) || ! array_is_list( $ids ) || ! array_is_list( $remove ) || ! $id || true !== ( $input['approved'] ?? false ) || ! $ids || count( $ids ) > 12 || array_diff( $remove, $ids )
		|| count( $ids ) !== count( array_unique( $ids ) ) || metadata_exists( 'post', $id, '_churchweb_card_review' )
		|| ( 'inactive' !== $active['status'] && ( ( $active['draft'] ?? 0 ) !== $id || ( $active['page'] ?? 0 ) !== $input['id'] || 'validating' !== $active['status'] ) ) ) {
		return MigrationEditor\stale();
	}
	$link   = Review\relationship( $input['id'], $id );
	$state  = PostTools\snapshot( $id, 'page', true );
	$job    = array(
		'page'        => $input['id'],
		'draft'       => $id,
		'sections'    => $ids,
		'context_ids' => $input['context_ids'] ?? array(),
		'remove'      => $remove,
		'section'     => implode( ',', $ids ),
		'site'        => Connector\current_identity(),
		'actor'       => get_current_user_id(),
		'link'        => $link,
		'session'     => bin2hex( random_bytes( 32 ) ),
		'expires'     => time() + 900,
	);
	$origin = original( $job );
	if ( is_wp_error( $origin ) ) {
		return $origin;
	}
	if ( is_wp_error( $state ) || is_wp_error( $link ) || ! MigrationEditor\available( $state['post'] )
		|| $state['post']->post_content !== $origin['state']['post']->post_content || ( $input['state_hash'] ?? '' ) !== $origin['state']['review']['state_hash']
		|| ( $input['draft_hash'] ?? '' ) !== $state['review']['state_hash'] ) {
		return MigrationEditor\stale();
	}
	$job['original'] = $origin['stamp'];
	$job['results']  = $origin['results'];
	$job['state']    = $state['review']['state_hash'];
	if ( ! Review\remember( $job, 'validating', 'Validate the entire draft in the matching isolated editor.' ) ) {
		return MigrationEditor\stale();
	}
	return versions() + array(
		'session'     => $job['session'],
		'expires'     => $job['expires'],
		'original'    => $origin['stamp'],
		'page'        => $job['page'],
		'draft'       => $id,
		'rows'        => $origin['rows'],
		'context_ids' => $job['context_ids'],
		'source'      => $state['post']->post_content,
	);
}

/**
 * Issue one expiring preview for the complete isolated editor result.
 *
 * @param array $job Pending preparation.
 * @param array $input Ordered edits.
 */
function stage( array $job, array $input ): array|\WP_Error {
	$edits = $input['edits'] ?? array();
	if ( ! is_array( $edits ) || ! array_is_list( $edits ) || count( $job['sections'] ) !== count( $edits ) || ! RestTools\valid_digest( $input['editor_sha256'] ?? '' )
		|| strlen( wp_json_encode( $edits ) ) > 128000 ) {
		return MigrationEditor\stale();
	}
	$job['body']    = $input['editor_sha256'];
	$job['receipt'] = bin2hex( random_bytes( 32 ) );
	$parameters     = array(
		'section_edits'  => $edits,
		'editor_receipt' => $job['receipt'],
	);
	$state          = PostTools\snapshot( $job['draft'], 'page', true );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	$plan = assemble( $state, $parameters, $job );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	if ( ! Review\remember( $job, 'draft approval', 'Review every change in the combined preview. Approval applies to this draft only.' ) ) {
		return MigrationEditor\stale();
	}
	return PostTools\prepare_review( 'migrate_legacy_blocks', $state, $parameters );
}

/**
 * Repeat validation of every selected range before the conditional draft write.
 *
 * @param array $state Current draft.
 * @param array $input Editor result.
 * @param array $job Review session.
 */
function assemble( array $state, array $input, array $job ): array|\WP_Error {
	$draft = $state['post'];
	if ( $draft->ID !== $job['draft'] || $state['review']['state_hash'] !== $job['state'] || ! MigrationEditor\available( $draft )
		|| Review\relationship( $job['page'], $draft->ID ) !== $job['link'] || get_current_user_id() !== $job['actor']
		|| Connector\current_identity() !== $job['site'] || $job['expires'] <= time() || ! hash_equals( $job['receipt'], $input['editor_receipt'] )
		|| metadata_exists( 'post', $draft->ID, '_churchweb_card_review' ) ) {
		return MigrationEditor\stale();
	}
	$origin   = original( $job );
	$source   = $draft->post_content;
	$settings = BlockFields\editor_settings( $draft );
	if ( is_wp_error( $origin ) || $job['original'] !== $origin['stamp'] || ( $job['results'] ?? null ) !== $origin['results'] || $source !== $origin['state']['post']->post_content
		|| ! empty( $settings['templateLock'] ) || false === ( $settings['codeEditingEnabled'] ?? true ) ) {
		return MigrationEditor\stale();
	}
	$updated = '';
	$cursor  = 0;
	$changes = array();
	foreach ( $origin['rows'] as $index => $row ) {
		$edit    = $input['section_edits'][ $index ] ?? array();
		$section = $row['section'];
		$after   = $edit['markup'] ?? null;
		if ( ! is_string( $after ) || ( $edit['section_id'] ?? '' ) !== $section['section_id'] || $row['start'] < $cursor ) {
			return MigrationEditor\stale();
		}
		if ( 'empty' === $section['assessment']['route'] ) {
			if ( '' !== $after ) {
				return MigrationEditor\stale();
			}
		} else {
			$single = LegacyBlocks\plan(
				$state,
				array(
					'block'            => $section['block'],
					'section_id'       => $section['section_id'],
					'markup'           => $after,
					'editor_sha256'    => hash( 'sha256', $after ),
					'editor_wordpress' => get_bloginfo( 'version' ),
				)
			);
			if ( is_wp_error( $single ) ) {
				return $single;
			}
			if ( 'headline' === $section['assessment']['family'] && ! in_array( 'useDynamicData', $section['dependencies'], true ) ) {
				$old = parse_blocks( $row['source'] )[0];
				$new = parse_blocks( $after )[0];
				if ( preg_replace( '/\A<[^>]+>/', '', trim( $old['innerHTML'] ) ) !== preg_replace( '/\A<[^>]+>/', '', trim( $new['innerHTML'] ) ) ) {
					return MigrationEditor\stale();
				}
			}
		}
		$updated  .= substr( $source, $cursor, $row['start'] - $cursor ) . $after;
		$cursor    = $row['end'];
		$changes[] = array(
			'section' => $section,
			'before'  => $row['source'],
			'after'   => $after,
		);
	}
	$updated .= substr( $source, $cursor );
	if ( ! trim( $updated ) || strlen( $source ) + strlen( $updated ) > 64000 || hash( 'sha256', $updated ) !== $job['body'] ) {
		return RestTools\error( 'section_body', 'Check whole draft bytes and the 64,000-byte combined transfer limit.', 409 );
	}
	$blocks = PostDetails\locations( $updated );
	if ( is_wp_error( $blocks ) || array_filter( array_count_values( array_filter( array_map( LegacyBlocks\identifier( ... ), $blocks ), static fn( $value ) => '' !== $value ) ), static fn( $count ) => $count > 1 ) ) {
		return MigrationEditor\stale();
	}
	return array(
		'review'         => $state['review'] + array(
			'change' => array(
				'sections'               => $changes,
				'context_ids'            => $job['context_ids'],
				'visual_review_required' => true,
				'original'               => $job['original'],
				'body_sha256'            => $job['body'],
			),
		),
		'body'           => array( 'content' => $updated ),
		'expected'       => array( 'post_content' => $updated ),
		'related_fields' => $state['related_fields'],
		'migration_site' => $job['site'],
		'section_guard'  => $job,
	);
}
