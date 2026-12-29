<?php
/**
 * Reviewed GenerateBlocks draft transformations. Never relax ordinary block editing.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\LegacyBlocks;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\BlockFields;
use ChurchWebsiteConnector\DraftBlocks;
use ChurchWebsiteConnector\PostDetails;
use ChurchWebsiteConnector\PostFiles;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/dependency-versions.php';

/**
 * Stage editor output through the normal single-use editorial approval.
 *
 * @param array $input Bound tool arguments.
 */
function preview( $input ): array|\WP_Error {
	return PostTools\preview( 'migrate_legacy_blocks', $input, array( 'block', 'section_id', 'markup', 'editor_wordpress', 'editor_sha256', 'editor_receipt' ), true );
}

/**
 * Allow simple declarations scoped to this block and explicit responsive widths only.
 *
 * @param mixed  $css Generated CSS.
 * @param string $id Scoped block class.
 */
function scoped_styles( mixed $css, string $id ): bool {
	if ( ! is_string( $css ) || strlen( $css ) > 12000 || preg_match( '/url\s*\(|expression\s*\(|image-set\s*\(|[<>\\\\]/i', $css ) ) {
		return false;
	}
	$rule = '\.' . preg_quote( $id, '~' ) . '\{[a-zA-Z0-9_.,#%(): ;+-]+\}';
	return (bool) preg_match( '~\A(?:' . $rule . '|@media *\((?:min|max)-width: *[0-9]+px\)(?: +and +\((?:min|max)-width: *[0-9]+px\))? *\{' . $rule . '\})*\z~', $css );
}

/**
 * Reject code, unscoped selectors and invented dynamic values in editable style data.
 *
 * @param mixed $styles Editable style settings.
 * @param int   $depth Current nesting level.
 */
function style_values( mixed $styles, int $depth = 0 ): bool {
	if ( ! is_array( $styles ) || $depth > 1 ) {
		return false;
	}
	foreach ( $styles as $key => $value ) {
		if ( is_array( $value ) && preg_match( '/\A@media *\((?:max|min)-width: *[0-9]+px\)(?: +and +\((?:min|max)-width: *[0-9]+px\))?\z/', (string) $key ) ) {
			if ( ! style_values( $value, $depth + 1 ) ) {
				return false;
			}
		} elseif ( ! preg_match( '/^[A-Za-z][A-Za-z0-9]*$/D', (string) $key ) || ! is_scalar( $value )
			|| ! preg_match( '/\A[a-zA-Z0-9_.,#%() +\-]*\z/', (string) $value ) || preg_match( '/(?:url|expression|image-set)\s*\(/i', (string) $value ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Only the expected WordPress dynamic tags may replace legacy sources.
 *
 * @param array $old Source block or settings.
 */
function bindings( array $old ): ?array {
	if ( empty( $old['useDynamicData'] ) ) {
		return empty( $old['dynamicLinkType'] ) ? array() : null;
	}
	$suffix = '';
	if ( 'post-type' === ( $old['dynamicSource'] ?? '' ) ) {
		if ( ! is_int( $old['postId'] ?? null ) || $old['postId'] < 1 ) {
			return null;
		}
		$suffix = ' id:' . $old['postId'];
	} elseif ( ! in_array( $old['dynamicSource'] ?? '', array( '', 'current-post' ), true ) || ! empty( $old['postId'] ) ) {
		return null;
	}
	$type = $old['dynamicContentType'] ?? '';
	$link = $old['dynamicLinkType'] ?? '';
	if ( 'post-title' === $type && ! $link ) {
		return array( 'text' => '{{post_title' . $suffix . '}}' );
	}
	if ( 'featured-image' !== $type || ! in_array( $link, array( '', 'single-post' ), true ) ) {
		return null;
	}
	$attributes = array( 'style' => '--inline-bg-image: url({{featured_image' . $suffix . '}})' );
	if ( $link ) {
		$attributes['href'] = '{{post_permalink' . $suffix . '}}';
	}
	return $attributes;
}

/**
 * Compare visible text independently of the editor's wrapper elements.
 *
 * @param string $html Saved inner markup.
 */
function wording( string $html ): string {
	return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}

/**
 * A node must correspond to a single source node or a prescribed column or label.
 *
 * @param array  $old Source block or settings.
 * @param array  $candidate Proposed block.
 * @param string $extra Generated helper prefix, or an empty string.
 * @param mixed  $allowed Allowed editor block types.
 */
function validate_node( array $old, array $candidate, string $extra, mixed $allowed ): bool {
	$name = $candidate['blockName'];
	if ( ! is_string( $name ) || ! is_array( $candidate['attrs'] ) ) {
		return false;
	}
	$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
	$a    = $old['attrs'];
	$b    = $candidate['attrs'];
	$id   = $b['uniqueId'] ?? '';
	if ( ! is_string( $id ) || ! is_string( $b['tagName'] ?? null ) || ( $b['metadata'] ?? array() ) !== ( $extra ? array() : ( $a['metadata'] ?? array() ) ) ) {
		return false;
	}
	$class  = 'gb-' . substr( $name, strpos( $name, '/' ) + 1 );
	$scoped = $class . '-' . $id;
	$base   = match ( $name ) {
		'generateblocks/text', 'generateblocks/loop-item' => $class,
		'generateblocks-pro/accordion', 'generateblocks-pro/tabs' => $class,
		'generateblocks-pro/accordion-item' => 'gb-accordion__item',
		'generateblocks-pro/accordion-content' => 'gb-accordion__content',
		'generateblocks-pro/accordion-toggle' => 'gb-accordion__toggle',
		'generateblocks-pro/tabs-menu' => 'gb-tabs__menu',
		'generateblocks-pro/tab-menu-item' => 'gb-tabs__menu-item',
		'generateblocks-pro/tab-items' => 'gb-tabs__items',
		'generateblocks-pro/tab-item' => 'gb-tabs__item',
		default => '',
	};
	if ( ! $type || $id !== $extra . $a['uniqueId'] || ( true !== $allowed && ! in_array( $name, (array) $allowed, true ) )
		|| DraftBlocks\restricted_attributes( $b ) || ! style_values( $b['styles'] ?? array() ) || ! scoped_styles( $b['css'] ?? '', $scoped ) || empty( $b['styles'] ) !== empty( $b['css'] ) ) {
		return false;
	}
	$keys = array( 'uniqueId', 'tagName', 'styles', 'css', 'htmlAttributes', 'metadata', 'globalClasses', 'mediaId', 'linkHtmlAttributes', 'query', 'inheritQuery', 'openByDefault', 'tabItemOpen' );
	foreach ( $b as $key => $value ) {
		if ( ! in_array( $key, $keys, true ) || ! DraftBlocks\attribute_allowed( $value ) ) {
			return false;
		}
		$schema = $type->attributes[ $key ] ?? null;
		if ( ! isset( $schema['type'] ) || is_wp_error( rest_validate_value_from_schema( $value, $schema, $key ) ) ) {
			return false;
		}
	}
	$expected   = $extra ? array() : bindings( $a );
	$html       = trim( $candidate['innerHTML'] );
	$tag        = $b['tagName'];
	$attributes = $b['htmlAttributes'] ?? array();
	$before     = new \WP_HTML_Tag_Processor( $old['innerHTML'] );
	$before->next_tag();
	$after = new \WP_HTML_Tag_Processor( $html );
	if ( null === $expected || ! $after->next_tag() || strtoupper( $tag ) !== $after->get_tag() || PostDetails\contains_shortcode( $html )
		|| ! PostFiles\file_classes( $after, $base . ( empty( $b['css'] ) ? '' : ' ' . $scoped ) )
		|| ! is_array( $attributes ) || ( $b['globalClasses'] ?? array() ) !== ( $extra ? array() : ( $a['globalClasses'] ?? array() ) )
		|| ( $b['query'] ?? array() ) !== ( $extra ? array() : ( $a['query'] ?? array() ) )
		|| ( $b['inheritQuery'] ?? false ) !== ( $a['inheritQuery'] ?? false )
		|| ( $b['openByDefault'] ?? false ) !== ( 'accordion-item' === ( $a['variantRole'] ?? '' ) && ! empty( $a['accordionItemOpen'] ) )
		|| ( $b['tabItemOpen'] ?? false ) !== ( ! $extra && ! empty( $a['tabItemOpen'] ) ) ) {
		return false;
	}
	$label    = 'label-' === $extra;
	$toggle   = in_array( $name, array( 'generateblocks-pro/accordion-toggle', 'generateblocks-pro/tab-menu-item' ), true );
	$required = match ( true ) {
		$label => 'span',
		$toggle => 'button',
		'generateblocks/media' === $name => 'img',
		'generateblocks/text' === $name && 'generateblocks/headline' === $old['blockName'] => strtolower( (string) $before->get_tag() ),
		isset( $expected['href'] ) || ( ! $extra && 'generateblocks/button' === $old['blockName'] ) => 'a',
		default => 'div',
	};
	if ( $required !== $tag || ( ! empty( $b['mediaId'] ) && 'img' !== $tag ) || ! empty( $b['linkHtmlAttributes'] ) ) {
		return false;
	}
	$text = $expected['text'] ?? ( ( $extra && ! $label ) || $toggle ? '' : wording( $old['innerHTML'] ) );
	unset( $expected['text'] );
	if ( wording( $html ) !== $text || ( str_contains( $text, '{{' ) && empty( $a['useDynamicData'] ) )
		|| ( ! $extra && 'generateblocks/headline' === $old['blockName'] && $before->get_tag() !== $after->get_tag() ) ) {
		return false;
	}
	if ( ! $extra && ! empty( $a['anchor'] ) ) {
		$expected['id'] = $a['anchor'];
	}
	if ( ! $extra && 'generateblocks/button' === $old['blockName'] && ! $toggle ) {
		$expected['href'] = $before->get_attribute( 'href' );
		if ( ! PostDetails\http_url( $expected['href'] ) ) {
			return false;
		}
	}
	if ( 'generateblocks/media' === $name ) {
		if ( 'FIGURE' === $before->get_tag() ) {
			$before->next_tag();
		}
		if ( 'IMG' !== $before->get_tag() || ( $b['mediaId'] ?? 0 ) !== ( $a['mediaId'] ?? 0 ) || ! empty( $b['linkHtmlAttributes'] ) ) {
			return false;
		}
		foreach ( array( 'src', 'alt', 'width', 'height', 'loading', 'title' ) as $key ) {
			if ( null !== $before->get_attribute( $key ) ) {
				$expected[ $key ] = $before->get_attribute( $key );
			}
		}
	}
	ksort( $attributes );
	ksort( $expected );
	if ( $attributes !== $expected || ! PostFiles\file_attributes( $after, array_merge( array( 'class' ), array_keys( $expected ) ) )
		|| ( 'a' === $tag ) !== isset( $expected['href'] ) ) {
		return false;
	}
	foreach ( $expected as $key => $value ) {
		if ( $after->get_attribute( $key ) !== $value ) {
			return false;
		}
	}
	// The only inline style allowed above is the exact derived featured-image variable.
	$check = isset( $expected['style'] ) ? str_replace( ' style="' . $expected['style'] . '"', '', $html ) : $html;
	// KSES treats the colon in a dynamic post ID as a URL scheme. Only mask the exact verified tag.
	if ( isset( $expected['href'] ) && str_starts_with( $expected['href'], '{{post_permalink' ) ) {
		$check = str_replace( ' href="' . $expected['href'] . '"', ' href="/"', $check );
	}
	if ( 'img' === $tag ) {
		// WordPress can reorder image attributes and omit the optional trailing slash.
		$clean = new \WP_HTML_Tag_Processor( wp_kses_post( $check ) );
		if ( ! $clean->next_tag( 'img' ) || ! PostDetails\http_url( $expected['src'] ?? null ) || $clean->get_attribute( 'class' ) !== $after->get_attribute( 'class' ) ) {
			return false;
		}
		foreach ( $expected as $key => $value ) {
			if ( $clean->get_attribute( $key ) !== $value ) {
				return false;
			}
		}
		return ! $after->next_token() && ! $after->paused_at_incomplete_token();
	}
	if ( str_replace( ' />', '/>', wp_kses_post( $check ) ) !== str_replace( ' />', '/>', wp_kses_normalize_entities( $check ) ) ) {
		return false;
	}
	while ( $after->next_token() ) {
		if ( '#text' === $after->get_token_name() ) {
			continue;
		}
		return $after->is_tag_closer() && strtoupper( $tag ) === $after->get_tag() && ! $after->next_token() && ! $after->paused_at_incomplete_token();
	}
	return false;
}

/**
 * Check registration, ordered parentage, dynamic sources and all generated helper nodes.
 *
 * @param array  $old Source block or settings.
 * @param array  $candidate Proposed block.
 * @param string $ancestor Original parent type.
 * @param mixed  $allowed Allowed editor block types.
 * @param int    $depth Current nesting level.
 */
function equivalent( array $old, array $candidate, string $ancestor, mixed $allowed, int $depth = 0 ): bool {
	$kind  = $old['blockName'];
	$attrs = $old['attrs'];
	if ( $depth > 32 || ! isset( TYPES[ $kind ] ) || ! identifier( $old ) || ! is_array( $candidate['attrs'] ) ) {
		return false;
	}
	if ( 'generateblocks/grid' === $ancestor && empty( $attrs['isQueryLoopItem'] ) ) {
		if ( 'generateblocks/element' !== $candidate['blockName'] || 1 !== count( $candidate['innerBlocks'] ) || ! validate_node( $old, $candidate, 'col-', $allowed ) ) {
			return false;
		}
		$candidate = $candidate['innerBlocks'][0];
	}
	$target = target(
		array(
			'name'  => $kind,
			'attrs' => $attrs,
		),
		$ancestor
	);
	if ( ! $target || $target !== $candidate['blockName'] || ! validate_node( $old, $candidate, '', $allowed ) ) {
		return false;
	}
	$children = $candidate['innerBlocks'];
	if ( 'single-post' === ( $attrs['dynamicLinkType'] ?? '' ) ) {
		$title = $old['innerBlocks'][0]['attrs'] ?? array();
		if ( 1 !== count( $children ) || 'post-title' !== ( $title['dynamicContentType'] ?? '' ) || empty( $title['useDynamicData'] )
			|| ( $title['postId'] ?? 0 ) !== ( $attrs['postId'] ?? 0 ) ) {
			return false;
		}
	}
	if ( in_array( $attrs['variantRole'] ?? '', array( 'accordion-toggle', 'tab-button' ), true ) && ! $old['innerBlocks'] ) {
		return 1 === count( $children ) && 'generateblocks/text' === $children[0]['blockName'] && ! $children[0]['innerBlocks']
			&& validate_node( $old, $children[0], 'label-', $allowed );
	}
	if ( count( $children ) !== count( $old['innerBlocks'] ) ) {
		return false;
	}
	foreach ( $old['innerBlocks'] as $i => $child ) {
		if ( ! equivalent( $child, $children[ $i ], $kind, $allowed, $depth + 1 ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Bind the draft review to the public sources of explicit dynamic tags.
 * Never fetch related posts during ordinary reads or inventory.
 *
 * @param array $blocks Numbered source blocks.
 * @param array $root   Selected location.
 */
function source_state( array $blocks, array $root ): string|\WP_Error {
	$state = array();
	foreach ( $blocks as $block ) {
		$a = $block['attrs'];
		if ( $block['start'] < $root['start'] || $block['start'] >= $root['end']
			|| empty( $a['useDynamicData'] ) || 'post-type' !== ( $a['dynamicSource'] ?? '' ) ) {
			continue;
		}
		$id = $a['postId'] ?? 0;
		if ( ! is_int( $id ) || $id < 1 || ( ! isset( $state[ $id ] ) && count( $state ) >= 20 ) ) {
			return RestTools\error( 'migration_source', 'Review at most 20 explicit dynamic sources in one section.' );
		}
		$source = get_post( $id );
		if ( ! $source || ! is_post_publicly_viewable( $source ) || $source->post_password || ( $a['postType'] ?? $source->post_type ) !== $source->post_type
			|| ( 'post-title' === ( $a['dynamicContentType'] ?? '' ) && '' === trim( wp_strip_all_tags( get_the_title( $source ) ) ) )
			|| ( 'featured-image' === ( $a['dynamicContentType'] ?? '' ) && ! get_the_post_thumbnail_url( $source, 'full' ) ) ) {
			return RestTools\error( 'migration_source', 'Verify the public destination, title and image of each dynamic source.', 409 );
		}
		$state[ $id ] = array( get_the_title( $source ), get_permalink( $source ), get_post_thumbnail_id( $source ), get_the_post_thumbnail_url( $source, 'full' ) );
	}
	return hash( 'sha256', wp_json_encode( $state ) );
}

/**
 * Repeat the same checks at preview and apply. Only the selected source span may change.
 *
 * @param array $state Current editorial snapshot.
 * @param array $input Bound tool arguments.
 */
function plan( array $state, array $input ): array|\WP_Error {
	$post  = $state['post'];
	$after = $input['markup'] ?? null;
	if ( ! Connector\DependencyVersions\conversion_ready() || ! Connector\is_bound() || 'draft' !== $post->post_status || $post->post_password || ! current_user_can( 'edit_post', $post->ID )
		|| ! current_user_can( 'unfiltered_html' ) || ! is_string( $after ) || strlen( $after ) > 65536
		|| get_bloginfo( 'version' ) !== ( $input['editor_wordpress'] ?? null ) || hash( 'sha256', $after ) !== ( $input['editor_sha256'] ?? null ) ) {
		return RestTools\error( 'migration_draft', 'Use one editor-validated section up to 64 KiB on an editable, unprotected draft with full markup permission.', 409 );
	}
	$content     = $post->post_content;
	$blocks      = PostDetails\locations( $content );
	$replacement = PostDetails\locations( $after );
	if ( is_wp_error( $blocks ) || is_wp_error( $replacement ) || ! $replacement || 0 !== $replacement[1]['start'] || strlen( $after ) !== $replacement[1]['end'] ) {
		return RestTools\error( 'migration_structure', 'Supply one complete valid block tree.' );
	}
	$section = array_find( analyse( $blocks, $content, $post->post_type )['sections'], static fn( $row ) => ( $input['block'] ?? null ) === $row['block'] );
	if ( ! $section || $section['blockers'] || ( $input['section_id'] ?? null ) !== $section['section_id'] ) {
		return RestTools\error( 'migration_section', 'Read a unique, registered, unlocked legacy root without shared dependencies.', 409 );
	}
	$block    = $blocks[ $section['block'] ];
	$length   = $block['end'] - $block['start'];
	$settings = BlockFields\editor_settings( $post );
	$ids      = array();
	foreach ( $blocks as $row ) {
		if ( $row['start'] < $block['start'] || $row['start'] >= $block['end'] ) {
			$ids[ identifier( $row ) ] = true;
		}
	}
	foreach ( $replacement as $row ) {
		$id = identifier( $row );
		if ( ! $id || isset( $ids[ $id ] ) ) {
			return RestTools\error( 'migration_identifier', 'Every replacement block needs a distinct ID.' );
		}
		$ids[ $id ] = true;
	}
	if ( $length > 65536 || ! empty( $settings['templateLock'] ) || false === ( $settings['codeEditingEnabled'] ?? true ) ) {
		return RestTools\error( 'migration_locked', 'Review the size and editor restrictions.' );
	}
	$before    = substr( $content, $block['start'], $length );
	$old       = parse_blocks( $before );
	$candidate = parse_blocks( $after );
	if ( count( $old ) !== 1 || count( $candidate ) !== 1 || ! equivalent( $old[0], $candidate[0], '', $settings['allowedBlockTypes'] ?? false ) ) {
		return RestTools\error( 'migration_equivalence', 'The conversion must retain the original mapping, wording, dynamic sources, links and permitted scoped styles.' );
	}
	$sources = source_state( $blocks, $block );
	if ( is_wp_error( $sources ) ) {
		return $sources;
	}
	if ( array_key_exists( 'editor_receipt', $input ) && ! Connector\MigrationEditor\matches( $state, $input, $section, $sources ) ) {
		return Connector\MigrationEditor\stale();
	}
	$updated = substr_replace( $content, $after, $block['start'], $length );
	if ( strlen( $updated ) > MB_IN_BYTES ) {
		return RestTools\error( 'migration_size', 'The proposed content exceeds the 1 MiB review limit.' );
	}
	return array(
		'review'         => $state['review'] + array(
			'change' => array(
				'section'                => $section,
				'before'                 => $before,
				'after'                  => $after,
				'visual_review_required' => true,
				'dynamic_source_hash'    => $sources,
			),
		),
		'body'           => array( 'content' => $updated ),
		'expected'       => array( 'post_content' => $updated ),
		'related_fields' => $state['related_fields'],
		'migration_site' => Connector\current_identity(),
	);
}
