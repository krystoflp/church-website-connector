<?php
/** Inspect classic GeneratePress Premium Element placement. */
declare(strict_types=1);

namespace ChurchWebsiteConnector\Elements;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

const RULES = array(
	'locations'  => '_generate_element_display_conditions',
	'exclusions' => '_generate_element_exclude_conditions',
	'audiences'  => '_generate_element_user_conditions',
);

function permission( $input = null ): true|\WP_Error {
	$permission = PostTools\permission();
	if ( is_wp_error( $permission ) ) {
		return $permission;
	}
	$type = get_post_type_object( 'gp_elements' );
	if ( ! $type ) {
		return RestTools\error( 'elements_unavailable', 'GeneratePress Premium Elements is unavailable on this website.', 503 );
	}
	return current_user_can( 'edit_theme_options' ) && current_user_can( $type->cap->edit_posts )
		? true : RestTools\error( 'elements_permission', 'Your account cannot manage GeneratePress Elements.', 403 );
}

function describe( \WP_Post $element ): array {
	$id     = $element->ID;
	$result = array(
		'id'         => $id,
		'title'      => $element->post_title,
		'status'     => $element->post_status,
		'type'       => get_post_meta( $id, '_generate_element_type', true ),
		'block_type' => get_post_meta( $id, '_generate_block_type', true ),
	);
	foreach ( array( 'type', 'block_type' ) as $field ) {
		if ( ! is_string( $result[ $field ] ) ) {
			$result[ $field ] = '';
		}
	}
	$hero = 'block' === $result['type'] && 'page-hero' === $result['block_type'];
	if ( $hero || 'layout' === $result['type'] ) {
		$key   = $hero ? '_generate_disable_title' : '_generate_disable_content_title';
		$flags = get_post_meta( $id, $key, false );
		$known = defined( 'GP_PREMIUM_VERSION' ) && version_compare( GP_PREMIUM_VERSION, '2.5.6', '>=' ) && version_compare( GP_PREMIUM_VERSION, '2.6', '<' );
		$flag  = $known && is_array( $flags ) && 1 === count( $flags ) ? match ( $flags[0] ) {
			'true', '1', 'on' => true, '', '0' => false, default => null,
		} : null;
		$result['title_suppression'] = array(
			'content'         => $flag,
			'archive'         => $hero ? $flag : null,
			'archive_control' => $hero,
			'content_scope'   => $hero ? 'singular' : 'layout',
		);
	}
	foreach ( RULES as $group => $key ) {
		$value = get_post_meta( $id, $key, true );
		$rules = array();
		foreach ( is_array( $value ) ? array_slice( $value, 0, 100 ) : array() as $rule ) {
			if ( is_string( $rule ) ) {
				$rules[] = $rule;
			} elseif ( is_array( $rule ) && is_string( $rule['rule'] ?? null ) ) {
				$id_value = $rule['object'] ?? '';
				if ( ! is_scalar( $id_value ) || array_diff( array_keys( $rule ), array( 'rule', 'object' ) ) ) {
					$result['partial_rules'] = true;
				}
				$item = array(
					'rule'   => $rule['rule'],
					'object' => is_scalar( $id_value ) ? (string) $id_value : '',
				);
				if ( 'post:page' === $rule['rule'] || 'post:post' === $rule['rule'] ) {
					$target = ctype_digit( $item['object'] ) && (int) $item['object'] > 0 ? get_post( (int) $item['object'] ) : null;
					if ( $target && 'post:' . $target->post_type === $rule['rule']
						&& ( 'publish' === $target->post_status || current_user_can( 'read_post', $target->ID ) ) ) {
						$item['title'] = $target->post_title;
					}
				}
				$rules[] = $item;
			}
		}
		$result[ $group ] = $rules;
		if ( is_array( $value ) ? count( $value ) > count( $rules ) : '' !== $value ) {
			$result['partial_rules'] = true;
		}
	}
	return $result;
}

function list_elements( $input ): array|\WP_Error {
	$checked = PostTools\check( $input, array( 'page' ) );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	$checked = permission();
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	$page = $input['page'] ?? 1;
	if ( ! is_int( $page ) || $page < 1 || $page > 100 ) {
		return RestTools\error( 'search_page', 'Choose a results page from 1 to 100.' );
	}
	$query = new \WP_Query(
		array(
			'post_type'      => 'gp_elements',
			'post_status'    => array( 'publish', 'draft' ),
			'posts_per_page' => 20,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	$items = array();
	foreach ( $query->posts as $element ) {
		if ( current_user_can( 'edit_post', $element->ID ) ) {
			$items[] = describe( $element );
		}
	}
	return array(
		'site_url'  => Connector\bound_site(),
		'items'     => $items,
		'page'      => $page,
		'next_page' => $page < min( 100, $query->max_num_pages ) ? $page + 1 : null,
		'message'   => 'These are the stored placement rules. Theme filters, audiences and competing Elements can affect what appears on a particular request.',
	);
}

/**
 * Inspect a single classic Hook without rendering its saved code.
 *
 * @param mixed $input Site, Element ID and explicit source request.
 * @return array|\WP_Error Untrusted source and placement or a bounded refusal.
 */
function hook_source( $input ): array|\WP_Error {
	$checked = PostTools\check( $input, array( 'id', 'confirm_source_read' ) );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	if ( true !== ( $input['confirm_source_read'] ?? null ) || ! current_user_can( 'manage_options' ) ) {
		return RestTools\error( 'hook_permission', 'Explicit administrator source request required.', 403 );
	}
	$allowed = Connector\DesignTools\access( 'element' );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$id = $input['id'];
	wp_cache_delete( $id, 'posts' );
	wp_cache_delete( $id, 'post_meta' );
	$post = get_post( $id );
	if ( ! $post || 'gp_elements' !== $post->post_type || ! in_array( $post->post_status, array( 'publish', 'draft' ), true )
		|| ! current_user_can( 'edit_post', $id ) || array( 'hook' ) !== get_post_meta( $id, '_generate_element_type', false ) ) {
		return RestTools\error( 'hook_target', 'Choose one editable classic Hook Element.', 404 );
	}

	// Use raw rows to preserve formatting and refuse ambiguous storage.
	$refusal = RestTools\error( 'hook_withheld', 'Source withheld. Review the Hook privately in WordPress.', 403 );
	$rows    = get_post_meta( $id );
	$values  = array();
	foreach ( array( 'element_content', 'hook', 'custom_hook', 'hook_priority', 'hook_execute_php', 'hook_execute_shortcodes' ) as $field ) {
		$row = $rows[ '_generate_' . $field ] ?? array( '' );
		if ( 1 !== count( $row ) || is_serialized( $row[0] ) ) {
			return $refusal;
		}
		$values[ $field ] = $row[0];
	}
	$source   = $values['element_content'];
	$hook     = 'custom' === $values['hook'] ? $values['custom_hook'] : $values['hook'];
	$priority = '' === $values['hook_priority'] ? '10' : $values['hook_priority'];
	if ( ! isset( $rows['_generate_element_content'] ) || strlen( $source ) > 32768 || 1 !== preg_match( '/\A[\w.\/:-]{1,128}\z/', $hook )
		|| 1 !== preg_match( '/\A[0-9]{1,9}\z/', $priority ) || 1 !== preg_match( '//u', $source )
		|| array_diff( array( $values['hook_execute_php'], $values['hook_execute_shortcodes'] ), array( '', '0', '1', 'true' ) ) ) {
		return $refusal;
	}
	// Reject suspicious content as a whole, including encoded indicators.
	if ( ! safe_source( $source ) ) {
		return $refusal;
	}
	return describe( $post ) + array(
		'hook'               => $hook,
		'priority'           => (int) $priority,
		'execute_php'        => (bool) $values['hook_execute_php'],
		'execute_shortcodes' => (bool) $values['hook_execute_shortcodes'],
		'source_sha256'      => hash( 'sha256', $source ),
		'source'             => $source,
	);
}

/**
 * Apply the same disclosure screen to submitted and stored Hook code.
 *
 * @param string $source Exact Hook text.
 */
function safe_source( string $source ): bool {
	$screen  = html_entity_decode( rawurldecode( $source ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$markers = '~pass(?:word|wd|phrase)|secret|token|credential|bearer|authorization|private.key|api[\W_]*key|access[\W_]*key|licen[cs]e|cookie|nonce|salt\b|auth[\W_]*key|://[^/\s]+@|base64|[a-z0-9_+/-]{32,}|[\x00-\x08\x0b\x0c\x0e-\x1f]~i';
	return strlen( $source ) <= 32768 && ! is_serialized( $source ) && 1 === preg_match( '//u', $source ) && 0 === preg_match( $markers, $source ) && 0 === preg_match( $markers, $screen );
}
