<?php
/**
 * Review and change individual classic GeneratePress Elements.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\ClassicHooks;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\Elements as E;
use ChurchWebsiteConnector\ReviewActions as A;
defined( 'ABSPATH' ) || exit;

const KEYS = array(
	'source'         => '_generate_element_content',
	'hook'           => '_generate_hook',
	'custom_hook'    => '_generate_custom_hook',
	'priority'       => '_generate_hook_priority',
	'disable_header' => '_generate_hook_disable_site_header',
	'disable_footer' => '_generate_hook_disable_site_footer',
	'php'            => '_generate_hook_execute_php',
	'shortcodes'     => '_generate_hook_execute_shortcodes',
);

/**
 * Capture unambiguous native settings without rendering the Hook.
 *
 * @param int $id WordPress target ID.
 */
function snapshot( int $id ): array|\WP_Error {
	$read = E\hook_source(
		array(
			'site_url'            => C\bound_site(),
			'id'                  => $id,
			'confirm_source_read' => true,
		)
	);
	if ( is_wp_error( $read ) ) {
		return $read;
	}
	$item = array(
		'status' => $read['status'],
		'title'  => $read['title'],
	);
	foreach ( KEYS + E\RULES as $field => $key ) {
		$rows  = get_post_meta( $id, $key, false );
		$rules = isset( E\RULES[ $field ] );
		if ( count( $rows ) > 1 || ( $rows && ( $rules ? ! is_array( $rows[0] ) : ! is_string( $rows[0] ) ) ) ) {
			return A\conflict();
		}
		$item[ $field ] = $rows[0] ?? ( $rules ? array() : '' );
		if ( $rules && ( ! array_is_list( $item[ $field ] ) || count( $item[ $field ] ) > 100 || ! empty( $read['partial_rules'] ) ) ) {
			return A\conflict();
		}
	}
	return $item;
}

/**
 * Compute the proposed change from the current saved state.
 *
 * @param int   $id      WordPress target ID.
 * @param array $changes Requested fields.
 */
function plan( int $id, array $changes ): array|\WP_Error {
	if ( is_wp_error( C\DesignTools\access( 'element' ) ) || ! current_user_can( 'unfiltered_html' ) || true !== ( $changes['confirm_source_read'] ?? false ) ) {
		return A\conflict();
	}
	unset( $changes['confirm_source_read'] );
	$before = $id ? snapshot( $id ) : array();
	if ( is_wp_error( $before ) ) {
		return $before;
	}
	$restore = true === ( $changes['restore'] ?? false );
	if ( $restore ) {
		$copy = get_option( 'cwc_hook_backup_' . $id );
		if ( ! $id || count( $changes ) !== 1 || ( $copy['site'] ?? null ) !== C\current_identity() || ( $copy['expected'] ?? null ) !== A\digest( $before ) ) {
			return A\conflict();
		}
		$after = $copy['previous'];
		foreach ( array( 'disable_header', 'disable_footer' ) as $flag ) {
			if ( ( $after[ $flag ] ?? null ) !== $before[ $flag ] ) {
				return A\conflict();
			}
		}
	} else {
		if ( array_diff( array_keys( $changes ), array( 'source', 'hook', 'custom_hook', 'priority', 'default_priority', 'locations', 'exclusions', 'audiences', 'status', 'title' ) ) || ( $id && isset( $changes['title'] ) ) ) {
			return A\conflict();
		}
		if ( ! $id ) {
			$type = get_post_type_object( 'gp_elements' );
			if ( ! $type || 'edit_posts' !== $type->cap->create_posts || ! current_user_can( 'edit_posts' ) || empty( $changes['title'] ) || sanitize_text_field( $changes['title'] ) !== $changes['title'] || empty( $changes['locations'] ) || 'draft' !== ( $changes['status'] ?? 'draft' ) ) {
				return A\conflict();
			}
			global $wpdb;
			$matches = duplicates( $wpdb, $changes['title'], $changes['source'] ?? '' );
			if ( '0' !== (string) $matches ) {
				return A\conflict( 'Duplicate or unreadable Element. Inspect existing Hooks.' );
			}
		}
		foreach ( E\RULES as $name => $key ) {
			if ( isset( $changes[ $name ] ) ) {
				$value = C\DesignTools\placement( $name, $changes[ $name ] );
				if ( is_wp_error( $value ) ) {
					return $value;
				}
				$changes[ $name ] = $value;
			}
		}
		if ( isset( $changes['default_priority'] ) ) {
			if ( isset( $changes['priority'] ) ) {
				return A\conflict();
			}
			unset( $changes['default_priority'] );
			$changes['priority'] = '';
		} elseif ( isset( $changes['priority'] ) ) {
			if ( ! is_int( $changes['priority'] ) || $changes['priority'] < 0 || $changes['priority'] > 999999999 ) {
				return A\conflict();
			}
			$changes['priority'] = (string) $changes['priority'];
		}
		$after = $changes + $before + array(
			'status'         => 'draft',
			'custom_hook'    => '',
			'priority'       => '',
			'disable_header' => '',
			'disable_footer' => '',
			'php'            => '',
			'shortcodes'     => '',
			'exclusions'     => array(),
			'audiences'      => array(),
		);
	}
	if ( ( $before && array_replace( $before, $after ) === $before ) || empty( $after['source'] ) || ! E\safe_source( $after['source'] ) || ! in_array( $after['status'], array( 'draft', 'publish' ), true ) || ! preg_match( '~\A[\w./:-]{1,128}\z~', $after['hook'] ?? '' ) || ( 'custom' === $after['hook'] && ! preg_match( '~\A[\w./:-]{1,128}\z~', $after['custom_hook'] ) ) ) {
		return A\conflict();
	}
	$publish = 'publish' === $after['status'];
	if ( ( $publish || 'publish' === ( $before['status'] ?? '' ) ) && ! C\PostTools\can_publish_type( 'gp_elements' ) ) {
		return A\conflict();
	}
	if ( $publish && ( ! $after['locations'] || ! current_user_can( 'publish_posts' ) ) ) {
		return A\conflict();
	}
	if ( $after['php'] && ( ! C\DesignTools\static_method( \GeneratePress_Elements_Helper::class, 'should_execute_php' ) || ! \GeneratePress_Elements_Helper::should_execute_php() || ! current_user_can( 'edit_plugins' ) ) ) {
		return A\conflict();
	}
	return array(
		'before'              => $before,
		'after'               => $after,
		'previous_priority'   => $before ? ( '' === $before['priority'] ? 10 : (int) $before['priority'] ) : null,
		'order_note'          => 'Lower numbers run earlier on the same hook. Ties depend on registration order.',
		'effective_priority'  => '' === $after['priority'] ? 10 : (int) $after['priority'],
		'site_wide'           => in_array( 'general:site', array_column( $after['locations'], 'rule' ), true ),
		'replaces_header'     => 'generate_header' === ( 'custom' === $after['hook'] ? $after['custom_hook'] : $after['hook'] ) && (bool) $after['disable_header'],
		'replaces_footer'     => 'generate_footer' === ( 'custom' === $after['hook'] ? $after['custom_hook'] : $after['hook'] ) && (bool) $after['disable_footer'],
		'approve_php'         => (bool) $after['php'],
		'approve_publication' => $publish,
		'approve_restore'     => $restore,
	);
}

/**
 * Keep core metadata filters and actions, including the veto before a write.
 * Core omits its previous-value condition for zero, blank and empty arrays.
 *
 * @param int    $id   Element ID.
 * @param string $key  Native field.
 * @param mixed  $old  Reviewed value.
 * @param mixed  $next Replacement.
 */
function replace_field( int $id, string $key, mixed $old, mixed $next ): bool {
	global $wpdb;
	$storage = $wpdb;
	$ids     = $storage->get_col( $storage->prepare( "SELECT meta_id FROM {$storage->postmeta} WHERE post_id=%d AND meta_key=%s", $id, $key ) );
	if ( $storage->last_error || 1 !== count( $ids ) ) {
		return false;
	}
	$condition = $storage->prepare( ' AND meta_id=%d AND HEX(meta_value)=HEX(%s)', $ids[0], maybe_serialize( $old ) );
	$guard     = static function ( $sql ) use ( $id, $key, $condition ) {
		return str_starts_with( $sql, 'UPDATE ' ) && C\RestTools\is_post_update_query( $id, $key ) ? $sql . $condition : $sql;
	};
	add_filter( 'query', $guard, PHP_INT_MAX );
	try {
		return (bool) update_post_meta( $id, $key, wp_slash( $next ), $old );
	} finally {
		remove_filter( 'query', $guard, PHP_INT_MAX );
	}
}

/**
 * Reverse our own verified writes only. If a reversal fails, permit an
 * approved Restore solely against the exact remaining intermediate state.
 *
 * @param int   $id      Element ID.
 * @param array $backup  Original review.
 * @param array $written Changed fields in write order.
 * @param mixed $prior   Previous recovery point.
 */
function recover_fields( int $id, array $backup, array $written, mixed $prior ): void {
	$name    = 'cwc_hook_backup_' . $id;
	$before  = $backup['previous'];
	$partial = array_replace( $before, array_column( $written, 'value', 'field' ) );
	foreach ( array_reverse( $written ) as $entry ) {
		$current = snapshot( $id );
		$field   = $entry['field'];
		if ( is_wp_error( $current ) || $current[ $field ] !== $entry['value'] || $current['status'] !== $before['status'] || $current['php'] !== $before['php'] || $current['shortcodes'] !== $before['shortcodes'] ) {
			return;
		}
		$key = $entry['key'];
		$ok  = $entry['added'] ? delete_post_meta( $id, $key, wp_slash( $entry['value'] ) ) : replace_field( $id, $key, $entry['value'], $before[ $field ] );
		if ( ! $ok ) {
			break;
		}
		$partial[ $field ] = $before[ $field ];
	}
	if ( snapshot( $id ) !== $partial || get_option( $name ) !== $backup ) {
		return;
	}
	if ( $partial !== $before ) {
		$backup['expected'] = A\digest( $partial );
		update_option( $name, $backup, false );
	} elseif ( false === $prior ) {
		delete_option( $name );
	} else {
		update_option( $name, $prior, false );
	}
}

/**
 * Apply the reviewed operation under the item lease and verify storage.
 *
 * @param int   $id   WordPress target ID.
 * @param array $plan Rebuilt review.
 */
function commit( int $id, array $plan ): array|\WP_Error {
	$before  = $plan['before'];
	$after   = $plan['after'];
	$prior   = false;
	$backup  = array();
	$written = array();
	$failure = A\conflict( 'Save incomplete. Inspect the Element and protected backup before retrying.' );
	if ( ! $id ) {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => 'gp_elements',
					'post_status' => 'draft',
					'post_title'  => $after['title'],
				)
			),
			true
		);
		if ( is_wp_error( $id ) || ! current_user_can( 'edit_post', $id ) || ! add_post_meta( $id, '_generate_element_type', 'hook', true ) ) {
			return $failure;
		}
	} else {
		$prior  = get_option( 'cwc_hook_backup_' . $id );
		$backup = array(
			'site'     => C\current_identity(),
			'previous' => $before,
			'expected' => A\digest( array_replace( $before, $after ) ),
		);
		if ( ! update_option( 'cwc_hook_backup_' . $id, $backup, false ) && get_option( 'cwc_hook_backup_' . $id ) !== $backup ) {
			return $failure;
		}
		if ( snapshot( $id ) !== $before ) {
			return $failure;
		}
	}
	$complete = false;
	try {
		foreach ( KEYS + E\RULES as $field => $key ) {
			if ( ( $before[ $field ] ?? ( isset( E\RULES[ $field ] ) ? array() : '' ) ) === $after[ $field ] ) {
				continue;
			}
			$rows  = get_post_meta( $id, $key, false );
			$empty = isset( E\RULES[ $field ] ) ? array() : '';
			if ( ( $rows && array( $before[ $field ] ?? null ) !== $rows ) || ( ! $rows && ( $before[ $field ] ?? $empty ) !== $empty ) ) {
				return $failure;
			}
			$value = $after[ $field ];
			if ( ! ( $rows ? replace_field( $id, $key, $rows[0], $value ) : add_post_meta( $id, $key, wp_slash( $value ), true ) ) ) {
				return $failure;
			}
			$written[] = array(
				'field' => $field,
				'key'   => $key,
				'value' => $value,
				'added' => ! $rows,
			);
		}
		if ( $before && snapshot( $id ) !== array_replace( $before, array_column( $written, 'value', 'field' ) ) ) {
			return $failure;
		}
		if ( ( $before['status'] ?? 'draft' ) !== $after['status'] && is_wp_error(
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => $after['status'],
				),
				true
			)
		) ) {
			return $failure;
		}
		clean_post_cache( $id );
		$actual = snapshot( $id );
		if ( is_wp_error( $actual ) || array_replace( $actual, $after ) !== $actual || count( $actual ) !== count( $after ) ) {
			return $failure;
		}
		$complete = true;
	} finally {
		if ( ! $complete && $backup ) {
			recover_fields( $id, $backup, $written, $prior );
		}
	}
	return array(
		'id'            => $id,
		'status'        => $actual['status'],
		'source_sha256' => hash( 'sha256', $actual['source'] ),
		'verify_public' => true,
	);
}

/**
 * Count literal configuration calls by destination for private comparison.
 *
 * @param string $source Untrusted source text.
 */
function tags( string $source ): array {
	preg_match_all( '~gtag\s*\(\s*["\x27]config["\x27]\s*,\s*["\x27](G-[A-Z0-9]+)["\x27]~i', $source, $matches );
	return array_count_values( $matches[1] );
}

/**
 * Return bounded evidence to an authorised administrator.
 *
 * @param mixed $input Validated ability arguments.
 */
function inspect( $input ): array|\WP_Error {
	$check = C\PostTools\check( $input, array( 'ids', 'sample' ) );
	if ( is_wp_error( $check ) || empty( $input['ids'] ) || ! current_user_can( 'manage_options' ) ) {
		return A\conflict();
	}
	$public = tags( $input['sample'] );
	$report = array();
	foreach ( array_unique( $input['ids'] ) as $id ) {
		$item = snapshot( $id );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		$code       = $item['source'];
		$config     = tags( $code );
		$duplicates = array_filter( array_intersect_key( $public, $config ), static fn( $n )=>$n > 1 );
		$warnings   = array();
		foreach ( array(
			'Universal Analytics'        => '~UA-\d+-\d+|analytics\.js~i',
			'Legacy jQuery live handler' => '~\.live\s*\(~',
			'Document stream write'      => '~document\.write\s*\(~',
			'Legacy tracking queue'      => '~_gaq\.push~',
		) as $label => $pattern ) {
			if ( preg_match( $pattern, $code ) ) {
				$warnings[] = $label;
			}
		}
		$report[] = array(
			'id'                   => $id,
			'status'               => $item['status'],
			'placement'            => 'custom' === $item['hook'] ? $item['custom_hook'] : $item['hook'],
			'destinations'         => count( $config ),
			'loader_count'         => substr_count( $code, 'googletagmanager.com/gtag/js' ),
			'matched_destinations' => count( array_intersect_key( $public, $config ) ),
			'repeated_in_sample'   => count( $duplicates ),
			'suspected'            => $warnings,
		);
	}
	return array(
		'hooks'               => $report,
		'sample_destinations' => count( $public ),
		'sample_loaders'      => substr_count( $input['sample'], 'googletagmanager.com/gtag/js' ),
		'limits'              => 'Literal matches only. A shared loader or distinct destinations do not prove duplicate events. Check conditions, consent and requests separately.',
	);
}

/**
 * Count matching Elements directly before draft creation.
 *
 * @param \wpdb  $storage Native database connection.
 * @param string $title   Draft title.
 * @param string $source  Untrusted source text.
 */
function duplicates( \wpdb $storage, string $title, string $source ) {
	return $storage->get_var( $storage->prepare( "SELECT COUNT(*) FROM {$storage->posts} p LEFT JOIN {$storage->postmeta} m ON p.ID=m.post_id AND m.meta_key='_generate_element_content' WHERE p.post_type='gp_elements' AND (p.post_title=%s OR m.meta_value=%s)", $title, $source ) );
}
