<?php
/** Replace reviewed blocks owned by a draft while retaining surrounding post bytes. */
declare(strict_types=1);

namespace ChurchWebsiteConnector\DraftBlocks;

use ChurchWebsiteConnector\PostDetails;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

function preview( $input ): array|\WP_Error {
	return PostTools\preview( 'edit_draft_blocks', $input, array( 'edits' ), true );
}

/** References, bindings and editor restrictions must survive selection and replacement. */
function restricted( array $block ): bool {
	return restricted_attributes( $block['attrs'] )
		|| in_array( $block['name'], array( 'core/block', 'core/template-part', 'core/post-content', 'core/post-template', 'core/navigation', 'core/shortcode', 'core/html', 'core/freeform' ), true );
}

/**
 * Check the saved restrictions shared by draft and individual field edits.
 *
 * @param mixed $attrs Parsed delimiter attributes or null for invalid JSON.
 * @return bool Whether editing is restricted.
 */
function restricted_attributes( mixed $attrs ): bool {
	return ! is_array( $attrs )
		|| ! empty( $attrs['ref'] ) || ! empty( $attrs['metadata']['bindings'] ) || ! empty( $attrs['templateLock'] )
		|| ! empty( $attrs['lock'] ) || ! empty( $attrs['contentOnly'] );
}

/** Compare block structure separately from editable attributes and saved HTML. */
function validate_replacement( string $before, string $after, $allowed ): true|\WP_Error {
	$old = PostDetails\locations( $before );
	$new = PostDetails\locations( $after );
	if ( is_wp_error( $old ) || is_wp_error( $new ) || ! $new || array_keys( $old ) !== array_keys( $new )
		|| 0 !== $new[1]['start'] || strlen( $after ) !== $new[1]['end'] ) {
		return RestTools\error( 'draft_structure', 'Supply one complete block with its original block types and nesting.' );
	}
	$registry = \WP_Block_Type_Registry::get_instance();
	foreach ( $new as $number => $block ) {
		$prior = $old[ $number ];
		if ( $prior['name'] !== $block['name'] || $prior['parent'] !== $block['parent'] || restricted( $block ) || restricted( $prior )
			|| ! $registry->is_registered( $block['name'] ) || ( true !== $allowed && ! in_array( $block['name'], (array) $allowed, true ) )
			|| $block['inner'] === $block['end'] || $prior['inner'] === $prior['end'] ) {
			return RestTools\error( 'draft_block', 'Choose directly stored, editable blocks of the original registered types. Referenced, self-closing, custom HTML and locked blocks need their own editor.' );
		}
		$type = $registry->get_registered( $block['name'] );
		foreach ( $block['attrs'] as $key => $value ) {
			$schema = $type->attributes[ $key ] ?? null;
			if ( isset( $schema['type'] ) && is_wp_error( rest_validate_value_from_schema( $value, $schema, $key ) ) ) {
				return RestTools\error( 'draft_attribute', 'A replacement attribute does not match this site’s registered block schema.' );
			}
		}
	}

	// Apply WordPress's normal post HTML policy to the saved markup and decoded block attributes.
	$parsed = parse_blocks( $after );
	$stack  = $parsed;
	while ( $stack ) {
		$block = array_pop( $stack );
		$html  = $block['innerHTML'];
		if ( str_replace( ' />', '/>', wp_kses_post( $html ) ) !== str_replace( ' />', '/>', wp_kses_normalize_entities( $html ) ) || PostDetails\contains_shortcode( $html ) ) {
			return RestTools\error( 'draft_markup', 'The replacement must use permitted post HTML without registered shortcodes.' );
		}
		foreach ( $block['attrs'] as $value ) {
			if ( ! attribute_allowed( $value ) ) {
				return RestTools\error( 'draft_attribute', 'A block attribute contains unsupported HTML or a registered shortcode.' );
			}
		}
		array_push( $stack, ...$block['innerBlocks'] );
	}
	return true;
}

function attribute_allowed( mixed $value ): bool {
	if ( is_array( $value ) ) {
		return array_all( $value, attribute_allowed( ... ) );
	}
	return ! is_string( $value ) || ( ! PostDetails\contains_shortcode( $value ) && wp_kses_post( $value ) === wp_kses_normalize_entities( $value ) );
}

function plan( array $state, array $input ): array|\WP_Error {
	$post  = $state['post'];
	$edits = $input['edits'] ?? null;
	if ( 'draft' !== $post->post_status || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
		return RestTools\error( 'draft_status', 'Select an ordinary draft post or page.', 409 );
	}
	if ( ! is_array( $edits ) || ! array_is_list( $edits ) || ! $edits || count( $edits ) > 20 ) {
		return RestTools\error( 'draft_edits', 'Select between one and 20 blocks for review.' );
	}
	$content = $post->post_content;
	$blocks  = PostDetails\locations( $content );
	if ( is_wp_error( $blocks ) ) {
		return $blocks;
	}
	$context = new \WP_Block_Editor_Context( array( 'post' => $post ) );
	$type    = get_post_type_object( $post->post_type );
	wp_styles();
	wp_scripts();
	$settings = get_block_editor_settings( array( 'templateLock' => $type->template_lock ), $context );
	if ( ! empty( $settings['templateLock'] ) ) {
		return RestTools\error( 'draft_locked', 'This draft uses an editor-locked template.' );
	}

	$changes = array();
	$bytes   = 0;
	foreach ( $edits as $edit ) {
		$number = $edit['block'] ?? null;
		$after  = $edit['markup'] ?? null;
		$block  = is_int( $number ) ? ( $blocks[ $number ] ?? null ) : null;
		if ( ! $block || isset( $changes[ $number ] ) || ! is_string( $after ) || ! is_string( $edit['editor_sha256'] ?? null )
			|| get_bloginfo( 'version' ) !== ( $edit['editor_wordpress'] ?? null ) || ! hash_equals( hash( 'sha256', $after ), $edit['editor_sha256'] ) ) {
			return RestTools\error( 'draft_selection', 'Use distinct listed block numbers and the exact replacement bytes checked by the WordPress editor validator.' );
		}
		$length = $block['end'] - $block['start'];
		$bytes += $length + strlen( $after );
		if ( $bytes > 131072 || strlen( $after ) > 65536 || $length > 65536 ) {
			return RestTools\error( 'draft_size', 'Choose a smaller selection. Each source or replacement is limited to 64 KiB and a batch to 128 KiB.' );
		}
		for ( $parent = $block['parent']; $parent; $parent = $blocks[ $parent ]['parent'] ) {
			if ( restricted( $blocks[ $parent ] ) ) {
				return RestTools\error( 'draft_parent', 'The selected block belongs to a shared, bound or locked container.' );
			}
		}
		$before = substr( $content, $block['start'], $length );
		if ( $before === $after ) {
			return RestTools\error( 'unchanged', 'Remove unchanged blocks from this edit.', 409 );
		}
		$checked = validate_replacement( $before, $after, $settings['allowedBlockTypes'] );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$changes[ $number ] = array(
			'block'  => $number,
			'name'   => $block['name'],
			'parent' => $block['parent'],
			'before' => $before,
			'after'  => $after,
		);
	}

	// Offsets refer to the original content. Work from right to left in document order.
	krsort( $changes, SORT_NUMERIC );
	$boundary = strlen( $content );
	foreach ( $changes as $number => $change ) {
		$block = $blocks[ $number ];
		if ( $block['end'] > $boundary ) {
			return RestTools\error( 'draft_overlap', 'Select the container or its children separately. This selection overlaps.' );
		}
		$content  = substr_replace( $content, $change['after'], $block['start'], $block['end'] - $block['start'] );
		$boundary = $block['start'];
	}
	if ( strlen( $content ) > 1024 * 1024 ) {
		return RestTools\error( 'post_size', 'The proposed content exceeds the 1 MiB review limit.' );
	}
	return array(
		'related_fields' => $state['related_fields'],
		'review'         => $state['review'] + array( 'change' => array_reverse( array_values( $changes ) ) ),
		'body'           => array( 'content' => $content ),
		'expected'       => array( 'post_content' => $content ),
	);
}
