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
	return match ( $format ) {
		'amount' => 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,2})?\z/', $value ),
		'url' => PostDetails\http_url( $value ) || ( str_starts_with( $value, 'mailto:' ) && is_email( substr( $value, 7 ) ) ),
		default => true,
	};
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

/** The nested booking block is outside this fragment. Only match the known price and duration structure. */
function price_field( \WP_HTML_Tag_Processor $html ): ?array {
	$class = 'wp-block-coblocks-pricing-table-item';
	if ( ! open_element( $html, 'DIV', $class ) || ! open_element( $html, 'DIV', $class . '__price-wrapper' )
		|| ! open_element( $html, 'SPAN', $class . '__currency' ) ) {
		return null;
	}
	$currency = read_text( $html, 'SPAN' );
	if ( ! PostDetails\plain_text( $currency, 10 ) || ! open_element( $html, 'SPAN', $class . '__amount' ) ) {
		return null;
	}
	$value = read_text( $html, 'SPAN', true );
	if ( ! valid_value( $value, 'amount' ) || '/DIV' !== PostFiles\file_token( $html )
		|| ! open_element( $html, 'UL', $class . '__features' ) || 'LI' !== PostFiles\file_token( $html ) ) {
		return null;
	}
	$feature = read_text( $html, 'LI' );
	if ( ! PostDetails\plain_text( $feature, 300 ) || '/UL' !== PostFiles\file_token( $html ) ) {
		return null;
	}
	return array(
		'field'    => 'amount',
		'format'   => 'amount',
		'value'    => $value,
		'currency' => $currency,
		'feature'  => $feature,
	);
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

function locate( string $content, array $blocks, int $number, array $settings ): ?array {
	$block   = $blocks[ $number ] ?? null;
	$allowed = $settings['allowedBlockTypes'] ?? false;
	if ( ! isset( $block['close'] ) || $block['end'] - $block['start'] > 65536 || ! empty( $settings['templateLock'] )
		|| ( true !== $allowed && ! in_array( $block['name'], (array) $allowed, true ) ) ) {
		return null;
	}
	for ( $i = $number; $i; $i = $blocks[ $i ]['parent'] ) {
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
	$price = 'coblocks/pricing-table-item' === $type->name;
	if ( $price ) {
		if ( 'coblocks/pricing-table' !== ( $blocks[ $block['parent'] ]['name'] ?? '' ) || $type->is_dynamic()
			|| 'children' !== ( $type->attributes['amount']['source'] ?? '' ) || '.wp-block-coblocks-pricing-table-item__amount' !== ( $type->attributes['amount']['selector'] ?? '' )
			|| array_intersect( array( 'amount', 'currency', 'features' ), array_keys( $block['attrs'] ) )
			|| ( $child['parent'] ?? null ) !== $number || 'core/button' !== $child['name']
			|| '</div>' !== trim( substr( $content, $child['end'], $end - $child['end'] ) ) ) {
			return null;
		}
		$scan = new \WP_HTML_Tag_Processor( substr( $content, $start, $end - $start ) );
		foreach ( array( 'currency', 'amount', 'features' ) as $part ) {
			$selector = 'wp-block-coblocks-pricing-table-item__' . $part;
			$matches  = clone $scan;
			if ( ! $matches->next_tag( array( 'class_name' => $selector ) ) || $matches->next_tag( array( 'class_name' => $selector ) ) ) {
				return null;
			}
		}
		$end = $child['start'];
	} elseif ( ( $child['parent'] ?? null ) === $number ) {
		return null;
	}
	$html = new \WP_HTML_Tag_Processor( substr( $content, $start, $end - $start ) );
	if ( $price ) {
		$field = price_field( $html );
	} elseif ( 'core/button' === $type->name && 'a' === ( $block['attrs']['tagName'] ?? 'a' ) ) {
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
	$value = $input['value'] ?? null;
	if ( $field['value'] === $value || ! valid_value( $value, $field['format'] ) ) {
		return RestTools\error( 'block_value', 'Supply a different value in the field’s listed format.' );
	}
	$html = $target['html'];
	$set  = 'url' === $field['format'] ? $html->set_attribute( 'href', $value ) : $html->set_modifiable_text( $value );
	if ( ! $set ) {
		return RestTools\error( 'block_field', 'WordPress could not edit this saved field.' );
	}
	$updated = substr_replace( $content, $html->get_updated_html(), $target['offset'], $target['length'] );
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
	);
}
