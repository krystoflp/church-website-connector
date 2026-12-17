<?php
/** Discover and patch individual HTML-backed fields in directly stored blocks. */
declare(strict_types=1);

namespace ChurchWebsiteConnector\BlockFields;

use ChurchWebsiteConnector\DraftBlocks;
use ChurchWebsiteConnector\PostDetails;
use ChurchWebsiteConnector\PostFiles;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

function preview( $input ): array|\WP_Error {
	return PostTools\preview( 'edit_block_field', $input, array( 'block', 'field', 'expected', 'value' ), true );
}

function editor_settings( \WP_Post $post ): array {
	if ( ! in_array( $post->post_status, array( 'draft', 'publish' ), true ) ) {
		return array();
	}
	wp_styles();
	wp_scripts();
	$type = get_post_type_object( $post->post_type );
	return get_block_editor_settings( array( 'templateLock' => $type->template_lock ), new \WP_Block_Editor_Context( array( 'post' => $post ) ) );
}

function valid_value( mixed $value, string $format ): bool {
	if ( ! PostDetails\plain_text( $value, 2048 ) ) {
		return false;
	}
	return 'url' !== $format || PostDetails\http_url( $value ) || ( str_starts_with( $value, 'mailto:' ) && is_email( substr( $value, 7 ) ) );
}

/** Match a closed, single-run element. The bookmark belongs to the original source bytes. */
function read_text( \WP_HTML_Tag_Processor $html, string $tag, bool $target = false ): ?string {
	if ( ! $html->next_token() || '#text' !== $html->get_token_name() || ( $target && ! $html->set_bookmark( 'field' ) ) ) {
		return null;
	}
	$value = $html->get_modifiable_text();
	return $html->next_token() && $html->is_tag_closer() && $tag === $html->get_tag() ? $value : null;
}

function open_element( \WP_HTML_Tag_Processor $html, string $tag, string $class_name ): bool {
	return PostFiles\file_token( $html ) === $tag && $html->has_class( $class_name );
}

/** Recognise content declared by the installed block type when one root tag owns its only sourced value. */
function wording_field( \WP_HTML_Tag_Processor $html, \WP_Block_Type $type, array $attrs ): ?array {
	$core_text = in_array( $type->name, array( 'core/paragraph', 'core/heading' ), true );
	if ( ! $core_text && ( $type->is_dynamic() || $attrs ) ) {
		return null;
	}
	$sourced = array_filter( $type->attributes ?? array(), static fn( $attr ) => isset( $attr['source'] ) );
	if ( 1 !== count( $sourced ) ) {
		return null;
	}
	$key    = array_key_first( $sourced );
	$schema = $sourced[ $key ];
	$tag    = PostFiles\file_token( $html );
	if ( ! in_array( $tag, array( 'P', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'LI', 'SPAN', 'DIV', 'FIGCAPTION' ), true )
		|| ! is_string( $key ) || strlen( $key ) > 80 || ! is_string( $schema['selector'] ?? null )
		|| array_diff( array_keys( $schema ), array( 'type', 'role', 'source', 'selector', 'default' ) )
		|| 'content' !== ( $schema['role'] ?? '' ) || ! in_array( $schema['source'], array( 'text', 'rich-text' ), true )
		|| ! in_array( $schema['type'] ?? '', array( 'string', 'rich-text' ), true )
		|| ! in_array( strtolower( $tag ), array_map( 'trim', explode( ',', $schema['selector'] ?? '' ) ), true ) ) {
		return null;
	}
	// An unfamiliar save function can mirror wording into an ID, data attribute or class.
	// Only accept a bare element or the block's standard class in this generic case.
	if ( ! $core_text && ( ! PostFiles\file_attributes( $html, array( 'class' ) )
		|| ( null !== $html->get_attribute( 'class' ) && ! PostFiles\file_classes( $html, wp_get_block_default_classname( $type->name ) ) ) ) ) {
		return null;
	}
	$value = read_text( $html, $tag, true );
	return valid_value( $value, 'text' ) ? array(
		'field'  => $key,
		'format' => 'text',
		'value'  => $value,
	) : null;
}

/** The button's link label is context for the destination review. */
function button_field( \WP_HTML_Tag_Processor $html ): ?array {
	if ( ! open_element( $html, 'DIV', 'wp-block-button' ) || ! open_element( $html, 'A', 'wp-block-button__link' )
		|| ! PostFiles\file_attributes( $html, array( 'href', 'class', 'id', 'style', 'target', 'title', 'rel' ) )
		|| ! $html->set_bookmark( 'field' ) ) {
		return null;
	}
	$url   = $html->get_attribute( 'href' );
	$label = read_text( $html, 'A' );
	if ( ! valid_value( $url, 'url' ) || ! PostDetails\plain_text( $label, 300 ) || '/DIV' !== PostFiles\file_token( $html ) ) {
		return null;
	}
	return array(
		'field'  => 'url',
		'format' => 'url',
		'value'  => $url,
		'label'  => $label,
	);
}

/**
 * Check the boundaries of an opaque Custom HTML source value.
 *
 * @param string $source Inner source excluding both block comments.
 * @return bool Whether the source is eligible for review.
 */
function valid_source( string $source ): bool {
	return '' !== trim( $source ) && mb_check_encoding( $source, 'UTF-8' )
		&& ! preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F]|<!--\s*\/?\s*wp:|<\?/i', $source );
}

function locate( string $content, array $blocks, int $number, array $settings ): ?array {
	$block   = $blocks[ $number ] ?? null;
	$allowed = $settings['allowedBlockTypes'] ?? false;
	if ( ! isset( $block['close'] ) || $block['end'] - $block['start'] > 65536 || ! empty( $settings['templateLock'] )
		|| ( true !== $allowed && ! in_array( $block['name'], (array) $allowed, true ) ) ) {
		return null;
	}
	$custom = 'core/html' === $block['name'];
	if ( $custom && ( ! current_user_can( 'unfiltered_html' ) || false === ( $settings['codeEditingEnabled'] ?? true )
		|| DraftBlocks\restricted_attributes( $block['attrs'] ) || array_key_exists( 'content', $block['attrs'] ) ) ) {
		return null;
	}
	for ( $i = $custom ? $block['parent'] : $number; $i; $i = $blocks[ $i ]['parent'] ) {
		if ( DraftBlocks\restricted( $blocks[ $i ] ) ) {
			return null;
		}
	}
	$type = \WP_Block_Type_Registry::get_instance()->get_registered( $block['name'] );
	if ( ! $type ) {
		return null;
	}
	$start = $block['inner'];
	$end   = $block['close'];
	$child = $blocks[ $number + 1 ] ?? null;
	if ( ( $child['parent'] ?? null ) === $number ) {
		return null;
	}
	if ( $custom ) {
		$source = substr( $content, $start, $end - $start );
		return valid_source( $source ) ? array(
			'description' => array(
				'field'  => 'custom_html',
				'format' => 'html',
				'label'  => 'Executable Custom HTML. Review all HTML, JavaScript, CSS and external requests before explicit approval.',
				'value'  => $source,
			),
			'offset'      => $start,
			'length'      => $end - $start,
		) : null;
	}
	$html = new \WP_HTML_Tag_Processor( substr( $content, $start, $end - $start ) );
	if ( 'core/button' === $type->name && 'a' === ( $block['attrs']['tagName'] ?? 'a' ) ) {
		$field = button_field( $html );
	} else {
		$field = wording_field( $html, $type, $block['attrs'] );
	}
	if ( ! $field || array_key_exists( $field['field'], $block['attrs'] ) || null !== PostFiles\file_token( $html )
		|| $html->paused_at_incomplete_token() || ! $html->seek( 'field' ) ) {
		return null;
	}
	return array(
		'description' => $field,
		'html'        => $html,
		'offset'      => $start,
		'length'      => $end - $start,
	);
}

function plan( array $state, array $input ): array|\WP_Error {
	$content = $state['post']->post_content;
	$blocks  = PostDetails\locations( $content );
	if ( is_wp_error( $blocks ) ) {
		return $blocks;
	}
	$number = $input['block'] ?? null;
	$target = is_int( $number ) ? locate( $content, $blocks, $number, editor_settings( $state['post'] ) ) : null;
	$field  = $target['description'] ?? null;
	if ( ! $field || ( $input['field'] ?? null ) !== $field['field'] || ( $input['expected'] ?? null ) !== $field['value'] ) {
		return RestTools\error( 'block_field', 'Read the selected block’s editable_fields and use the listed field and exact current value.', 409 );
	}
	$value  = $input['value'] ?? null;
	$custom = 'core/html' === $blocks[ $number ]['name'];
	if ( $custom ) {
		$block = $blocks[ $number ];
		if ( ! is_string( $value ) || $field['value'] === $value || strlen( $value ) + $block['end'] - $block['start'] - $target['length'] > 65536 || ! valid_source( $value ) ) {
			return RestTools\error( 'block_value', 'Supply changed inner HTML without PHP or block delimiters. Keep the complete block within 64 KiB.' );
		}
		$updated = substr_replace( $content, $value, $target['offset'], $target['length'] );
		$check   = PostDetails\locations( $updated );
		if ( is_wp_error( $check ) || count( $check ) !== count( $blocks ) || ( $check[ $number ]['close'] ?? null ) !== $target['offset'] + strlen( $value ) ) {
			return RestTools\error( 'block_structure', 'The replacement must preserve the saved block boundaries.' );
		}
	} else {
		if ( $field['value'] === $value || ! valid_value( $value, $field['format'] ) ) {
			return RestTools\error( 'block_value', 'Supply a different value in the field’s listed format.' );
		}
		$html = $target['html'];
		$set  = 'url' === $field['format'] ? $html->set_attribute( 'href', $value ) : $html->set_modifiable_text( $value );
		if ( ! $set ) {
			return RestTools\error( 'block_field', 'WordPress could not edit this saved field.' );
		}
		$updated = substr_replace( $content, $html->get_updated_html(), $target['offset'], $target['length'] );
	}
	if ( strlen( $updated ) > MB_IN_BYTES ) {
		return RestTools\error( 'post_size', 'The proposed content exceeds the 1 MiB review limit.' );
	}
	$change = array(
		'block'  => $number,
		'name'   => $blocks[ $number ]['name'],
		'before' => $field['value'],
		'after'  => $value,
	);
	unset( $field['value'] );
	return array(
		'review'         => $state['review'] + array( 'change' => $change + $field ),
		'body'           => array( 'content' => $updated ),
		'expected'       => array( 'post_content' => $updated ),
		'related_fields' => $state['related_fields'],
		'custom_html'    => $custom,
	);
}
