<?php
/**
 * Group legacy GenerateBlocks sections without rendering or changing content.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\LegacyBlocks;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\DraftBlocks;
use ChurchWebsiteConnector\Editorial;
use ChurchWebsiteConnector\PostDetails;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

const TYPES   = array(
	'generateblocks/container'        => 'generateblocks/element',
	'generateblocks/grid'             => 'generateblocks/element',
	'generateblocks/button-container' => 'generateblocks/element',
	'generateblocks/button'           => 'generateblocks/text',
	'generateblocks/headline'         => 'generateblocks/text',
	'generateblocks/image'            => 'generateblocks/media',
	'generateblocks/query-loop'       => 'generateblocks/query',
);
const ROLES   = array(
	'accordion'         => 'accordion',
	'accordion-item'    => 'accordion-item',
	'accordion-toggle'  => 'accordion-toggle',
	'accordion-content' => 'accordion-content',
	'tabs'              => 'tabs',
	'tab-buttons'       => 'tabs-menu',
	'tab-button'        => 'tab-menu-item',
	'tab-items'         => 'tab-items',
	'tab-item'          => 'tab-item',
);
const CURRENT = array( 'generateblocks/shape', 'generateblocks/looper', 'generateblocks/loop-item', 'generateblocks/query-page-numbers', 'generateblocks/query-no-results' );

/**
 * Resolve the current equivalent for a saved block in its original context.
 *
 * @param array  $block Saved block and attributes.
 * @param string $ancestor Original parent type.
 */
function target( array $block, string $ancestor ): string {
	$name = $block['name'];
	$role = $block['attrs']['variantRole'] ?? '';
	if ( ! isset( TYPES[ $name ] ) || ! is_string( $role ) ) {
		return '';
	}
	if ( '' !== $role ) {
		return isset( ROLES[ $role ] ) ? 'generateblocks-pro/' . ROLES[ $role ] : '';
	}
	if ( 'generateblocks/grid' === $name && 'generateblocks/query-loop' === $ancestor ) {
		return 'generateblocks/looper';
	}
	if ( 'generateblocks/container' === $name && ! empty( $block['attrs']['isQueryLoopItem'] ) ) {
		return 'generateblocks/loop-item';
	}
	return TYPES[ $name ];
}

/**
 * Only stable saved identifiers can select a conversion.
 *
 * @param array $block Saved block and attributes.
 */
function identifier( array $block ): string {
	$id = $block['attrs']['uniqueId'] ?? '';
	return is_string( $id ) && preg_match( '/\A[a-zA-Z0-9_-]{1,64}\z/', $id ) ? $id : '';
}

/**
 * Reuse the caller's numbered read. No nested lookups or scans of other posts.
 *
 * @param array  $blocks Numbered block locations.
 * @param string $content Optional saved source.
 * @param string $kind Owner type.
 */
function analyse( array $blocks, string $content = '', string $kind = 'page' ): array {
	$registry = \WP_Block_Type_Registry::get_instance();
	$ids      = array_count_values( array_map( identifier( ... ), $blocks ) );
	$sections = array();
	$owners   = array();
	$locked   = array();
	$unknown  = array();
	foreach ( $blocks as $i => $block ) {
		$name         = $block['name'];
		$parent       = $block['parent'];
		$attrs        = $block['attrs'];
		$locked[ $i ] = ! empty( $locked[ $parent ] ) || DraftBlocks\restricted( $block );
		$legacy       = isset( TYPES[ $name ] );
		if ( ! $legacy && ( str_starts_with( $name, 'generateblocks/' ) || ( str_starts_with( $name, 'generateblocks-pro/' ) && ! $registry->is_registered( $name ) ) ) && ! in_array( $name, TYPES, true ) && ! in_array( $name, CURRENT, true ) ) {
			$unknown[] = $i;
		}
		$root = $owners[ $parent ] ?? ( $legacy ? $i : 0 );
		if ( ! $root ) {
			continue;
		}
		$owners[ $i ]        = $root;
		$id                  = identifier( $block );
		$sections[ $root ] ??= array(
			'block'         => $root,
			'section_id'    => $id,
			'legacy_blocks' => array(),
			'replacements'  => array(),
			'dependencies'  => array(),
			'selectors'     => array(),
			'blockers'      => array(),
		);
		$row                 = &$sections[ $root ];
		$target              = target( $block, $blocks[ $parent ]['name'] ?? '' );
		if ( $legacy ) {
			$row['legacy_blocks'][] = $name;
			if ( $id ) {
				$prefix = match ( $name ) {
					'generateblocks/grid' => 'grid-wrapper',
					'generateblocks/image' => 'block-image',
					default => substr( $name, strlen( 'generateblocks/' ) ),
				};
				$row['selectors'][] = '.gb-' . $prefix . '-' . $id;
				if ( 'generateblocks/container' === $name && ! empty( $attrs['isGrid'] ) ) {
					$row['selectors'][] = '.gb-grid-column-' . $id;
				}
			}
		}
		if ( $locked[ $i ] ) {
			$row['blockers'][] = 'locked_bound_or_shared';
		}
		if ( ! $target || ! $registry->is_registered( $name ) || ! $registry->is_registered( $target ) ) {
			$row['blockers'][] = 'unsupported_or_unregistered';
		} else {
			$row['replacements'][] = $target;
		}
		if ( ! $id || 1 !== $ids[ $id ] ) {
			$row['blockers'][] = 'missing_or_duplicate_id';
		}
		if ( ! empty( $attrs['globalClasses'] ) || ! empty( $attrs['cssClasses'] ) || ! empty( $attrs['className'] ) || ! empty( $attrs['customAttributes'] ) || ! empty( $attrs['conditions'] ) || ! empty( $attrs['elementId'] ) ) {
			$row['blockers'][] = 'custom_attributes_or_selectors';
		}
		if ( ! empty( $attrs['useGlobalStyle'] ) || ! empty( $attrs['globalStyleId'] ) || ! empty( $attrs['isGlobalStyle'] ) ) {
			$row['blockers'][] = 'legacy_global_style';
		}
		foreach ( array( 'className', 'globalClasses', 'anchor', 'cssClasses', 'advBackgrounds', 'query', 'variantRole', 'dynamicContentType', 'dynamicLinkType', 'useDynamicData', 'gridId' ) as $key ) {
			if ( ! empty( $attrs[ $key ] ) ) {
				$row['dependencies'][] = $key;
			}
		}
		if ( is_int( $attrs['postId'] ?? null ) ) {
			$row['dependencies'][] = 'post:' . $attrs['postId'];
		}
		unset( $row );
	}
	foreach ( $sections as &$section ) {
		$section['legacy_blocks'] = array_count_values( $section['legacy_blocks'] );
		foreach ( array( 'replacements', 'dependencies', 'selectors', 'blockers' ) as $key ) {
			$section[ $key ] = array_values( array_unique( $section[ $key ] ) );
		}
		if ( '' !== $content ) {
			$row                   = $blocks[ $section['block'] ];
			$section['assessment'] = Connector\SectionMigration\classify( $section, $row, substr( $content, $row['start'], $row['end'] - $row['start'] ), $kind );
		}
		$section['path'] = $section['blockers'] ? 'manual_review' : 'check_editor_transform_or_rebuild';
	}
	return array(
		'sections'       => array_values( $sections ),
		'unknown_blocks' => $unknown,
	);
}

/**
 * Identify removed legacy instances even when an unrelated block moves.
 *
 * @param string $before Original page body.
 * @param string $after Proposed page body.
 */
function needs_review( string $before, string $after ): bool {
	if ( ! str_contains( $before, 'wp:generateblocks/' ) ) {
		return false;
	}
	$keys      = static function ( string $body ): array {
		$pending = parse_blocks( $body );
		$found   = array();
		while ( $pending ) {
			$next = array_pop( $pending );
			if ( isset( $next['blockName'], TYPES[ $next['blockName'] ] ) ) {
				$found[] = $next['blockName'] . ':' . identifier( $next );
			}
			foreach ( $next['innerBlocks'] as $child ) {
				$pending[] = $child;
			}
		}
		return array_count_values( $found );
	};
	$remaining = $keys( $after );
	foreach ( $keys( $before ) as $key => $count ) {
		if ( $count > ( $remaining[ $key ] ?? 0 ) ) {
			return true;
		}
	}
	return false;
}

/**
 * A separate source read supplies exact editor input and the current state.
 *
 * @param array $input Bound tool arguments.
 */
function inspect( $input ): array|\WP_Error {
	$state = Editorial\state( $input, array( 'block' ) );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	$post   = $state['post'];
	$blocks = PostDetails\locations( $post->post_content );
	if ( is_wp_error( $blocks ) ) {
		return $blocks;
	}
	$section = array_find( analyse( $blocks, $post->post_content, $post->post_type )['sections'], static fn( $row ) => ( $input['block'] ?? null ) === $row['block'] );
	if ( ! $section ) {
		return RestTools\error( 'legacy_selection', 'Choose a complete legacy section from get-details-blocks.' );
	}
	$block  = $blocks[ $section['block'] ];
	$length = $block['end'] - $block['start'];
	if ( $length > 65536 ) {
		return RestTools\error( 'legacy_size', 'Review sections over 64 KiB in the editor.' );
	}
	return array(
		'site_url'           => Connector\bound_site(),
		'post'               => $state['review'],
		'section'            => $section,
		'source'             => substr( $post->post_content, $block['start'], $length ),
		'editor_wordpress'   => get_bloginfo( 'version' ),
		'generateblocks'     => defined( 'GENERATEBLOCKS_VERSION' ) ? GENERATEBLOCKS_VERSION : null,
		'generateblocks_pro' => defined( 'GENERATEBLOCKS_PRO_VERSION' ) ? GENERATEBLOCKS_PRO_VERSION : null,
		'draft_required'     => true,
	);
}

/**
 * Limit continuation to this installation, role holder and exact scan scope.
 *
 * @param int   $id Last examined post ID.
 * @param int   $skipped Count of incomplete items.
 * @param array $types Editor post types.
 */
function cursor( int $id, int $skipped, array $types ): string {
	$key = array( Connector\bound_site(), get_current_user_id(), $types, $id, $skipped );
	return $id . '.' . $skipped . '.' . wp_hash( wp_json_encode( $key ) );
}

/**
 * Keyset pagination avoids skipped rows on deletion. Return no source, titles or inaccessible item IDs.
 *
 * @param array $input Bound tool arguments.
 */
function inventory( $input ): array|\WP_Error {
	global $wpdb;
	$check = PostTools\check( $input, array( 'requested', 'cursor' ) );
	if ( is_wp_error( $check ) ) {
		return $check;
	}
	if ( ! Connector\is_bound() || ! current_user_can( 'manage_options' ) || true !== ( $input['requested'] ?? null ) ) {
		return RestTools\error( 'inventory_authority', 'An administrator must request this read-only inventory explicitly.', 403 );
	}
	$types = array_keys(
		array_filter(
			get_post_types( array(), 'objects' ),
			static fn( $type ) =>
			post_type_supports( $type->name, 'editor' ) && ( $type->show_ui || in_array( $type->name, array( 'wp_block', 'wp_template', 'wp_template_part', 'gp_elements' ), true ) )
		)
	);
	sort( $types );
	$after   = 0;
	$skipped = 0;
	if ( isset( $input['cursor'] ) ) {
		$parts   = is_string( $input['cursor'] ) ? explode( '.', $input['cursor'] ) : array();
		$after   = (int) ( $parts[0] ?? 0 );
		$skipped = (int) ( $parts[1] ?? 0 );
		if ( $after < 1 || ! hash_equals( cursor( $after, $skipped, $types ), $input['cursor'] ) ) {
			return RestTools\error( 'inventory_cursor', 'Restart with this account on the original site or supply its exact continuation.' );
		}
	}
	$resources = Connector\Resources\snapshot();
	$health    = array_column( $resources, 'health' );
	if ( ! $types || in_array( 'critical', $health, true ) || isset( $resources['server']['warnings']['server_ram_high'] ) ) {
		return RestTools\error( 'inventory_busy', 'Check server readiness and resume later with the last confirmed cursor.', 503 );
	}
	// Keep the byte projection and continuation private to this one read.
	$query = new \WP_Query();
	$bound = static function ( array $clauses, \WP_Query $current ) use ( $query, $after, $wpdb ): array {
		if ( $current === $query ) {
			$clauses['fields'] = "{$wpdb->posts}.ID, OCTET_LENGTH({$wpdb->posts}.post_content) AS bytes";
			$clauses['where'] .= $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after );
		}
		return $clauses;
	};
	add_filter( 'posts_clauses', $bound, 100, 2 );
	try {
		$rows = $query->query(
			array(
				'post_type'              => $types,
				'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page'         => 11,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'cache_results'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
	} finally {
		remove_filter( 'posts_clauses', $bound, 100 );
	}
	if ( count( $rows ) > 11 || $wpdb->last_error ) {
		return RestTools\error( 'inventory_read', 'Could not read the next batch. Keep the previous cursor.', 503 );
	}
	$references = array();
	$items      = array();
	$bytes      = 0;
	$count      = 0;
	$reasons    = array();
	foreach ( array_slice( $rows, 0, 10 ) as $row ) {
		if ( ! isset( $row->bytes ) || (int) $row->ID <= $after ) {
			return RestTools\error( 'inventory_order', 'A query filter changed the inventory. Stop and check coverage.', 409 );
		}
		$id   = (int) $row->ID;
		$size = (int) $row->bytes;
		if ( $bytes && $size <= MB_IN_BYTES && $bytes + $size > MB_IN_BYTES ) {
			break;
		}
		++$count;
		$after  = $id;
		$reason = 'oversize';
		if ( $size <= MB_IN_BYTES ) {
			$bytes += $size;
			$post   = get_post( $id );
			$reason = 'unavailable';
			if ( $post && in_array( $post->post_type, $types, true ) && ! $post->post_password && current_user_can( 'edit_post', $id ) ) {
				$blocks = PostDetails\locations( $post->post_content );
				$reason = 'unreadable';
				if ( ! is_wp_error( $blocks ) ) {
					$result = analyse( $blocks, $post->post_content, $post->post_type );
					$refs   = Connector\SectionMigration\references( $blocks );
					if ( $refs ) {
						$references[] = array(
							'id'        => $id,
							'kind'      => $post->post_type,
							'uses'      => array_slice( $refs, 0, 100 ),
							'truncated' => count( $refs ) > 100,
						);
					}
					if ( $result['sections'] || $result['unknown_blocks'] ) {
						$items[] = array(
							'id'     => $id,
							'kind'   => $post->post_type,
							'status' => $post->post_status,
							'legacy' => $result,
						);
					}
					if ( ! $result['unknown_blocks'] ) {
						continue;
					}
					$reason = 'unknown_blocks';
				}
			}
		}
		++$skipped;
		$reasons[ $reason ] = 1 + ( $reasons[ $reason ] ?? 0 );
	}
	$more = count( $rows ) > $count;
	return array(
		'site_url'      => Connector\bound_site(),
		'post_types'    => $types,
		'references'    => $references,
		'items'         => $items,
		'batch_count'   => $count,
		'batch_issues'  => $reasons,
		'total_skipped' => $skipped,
		'next_cursor'   => $more ? cursor( $after, $skipped, $types ) : null,
		'complete'      => ! $more && ! $skipped,
	);
}
