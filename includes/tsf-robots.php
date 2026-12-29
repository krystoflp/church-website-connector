<?php
/**
 * Review native category decisions and extend The SEO Framework's robots tag.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Integrations\Seo;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\Integrations as I;
use The_SEO_Framework\Data\Plugin\Term;

defined( 'ABSPATH' ) || exit;

const TSF_NATIVE = array(
	'noindex'   => 0,
	'nofollow'  => 0,
	'noarchive' => 0,
);
const TSF_FLAGS  = array(
	'nosnippet'    => false,
	'noimageindex' => false,
);
const TSF_META   = '_church_connector_tsf_robots';

/**
 * Reject coercion of directive values supplied by a client or a plugin.
 *
 * @param array $fields Reviewed fields.
 */
function valid_tsf_robots( array $fields ): bool {
	foreach ( array_intersect_key( $fields, TSF_NATIVE ) as $value ) {
		if ( ! in_array( $value, array( -1, 0, 1 ), true ) ) {
			return false;
		}
	}
	return ! array_any( array_intersect_key( $fields, TSF_FLAGS ), static fn( $value ) => ! is_bool( $value ) );
}

/**
 * Decode only the two known directives, stored in a fixed order.
 *
 * @param mixed $value Private metadata value.
 */
function tsf_flags( mixed $value ): ?array {
	if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
		return null;
	}
	$flags = array_map( static fn( $name ) => in_array( $name, $value, true ), array_keys( TSF_FLAGS ) );
	$flags = array_combine( array_keys( TSF_FLAGS ), $flags );
	return array_keys( array_filter( $flags ) ) === $value ? $flags : null;
}

/**
 * Compare the visible flags with the physical snapshot before trusting them.
 *
 * @param array $target Verified post or category.
 * @param array $storage Locked or reviewed values.
 */
function read_tsf_flags( array $target, array $storage ): array|\WP_Error {
	$rows   = $storage['values'][ TSF_META ] ?? array();
	$type   = 'category' === $target['kind'] ? 'term' : 'post';
	$values = get_metadata( $type, $target['id'], TSF_META, false );
	if ( is_array( $values ) && count( $values ) === count( $rows ) && count( $rows ) <= 1
		&& ( ! $rows || maybe_serialize( $values[0] ) === $rows[0]['meta_value'] ) ) {
		$flags = tsf_flags( $values[0] ?? array() );
		if ( null !== $flags ) {
			return $flags;
		}
	}
	return I\error( 'robots', 'Inspect ambiguous Connector robots metadata before editing this item.', 409 );
}

/**
 * Save the approved combination without writing anything into TSF's native fields.
 *
 * @param array $target Verified post or category.
 * @param array $fields Complete proposed policy.
 */
function save_tsf_flags( array $target, array $fields ): void {
	$type  = 'category' === $target['kind'] ? 'term' : 'post';
	$flags = array_keys( array_filter( array_replace( TSF_FLAGS, array_intersect_key( $fields, TSF_FLAGS ) ) ) );
	if ( $flags ) {
		update_metadata( $type, $target['id'], TSF_META, $flags );
	} else {
		delete_metadata( $type, $target['id'], TSF_META );
	}
}

/**
 * Model basic directives after native overrides, before other frontend filters.
 *
 * @param array $data Category metadata, inherited decisions and current fields.
 */
function tsf_policy( array $data ): array {
	$fields    = array_intersect_key( $data, TSF_NATIVE + TSF_FLAGS );
	$effective = array();
	foreach ( $fields as $name => $value ) {
		$deny = 0 === $value ? in_array( $name, $data['inherited'], true ) : ( 1 === $value || true === $value );
		if ( $deny ) {
			$effective[] = $name;
		} elseif ( in_array( $name, array( 'noindex', 'nofollow' ), true ) ) {
			$effective[] = substr( $name, 2 );
		}
	}
	if ( ! $data['public'] ) {
		$effective = array( 'noindex', 'nofollow' );
	}
	$paged = $effective;
	if ( $data['paged_noindex'] ) {
		$paged[0] = 'noindex';
	}
	return array(
		'inherits'        => ! array_filter( $fields ),
		'effective'       => $effective,
		'effective_paged' => $paged,
	);
}

/**
 * Read only category robots fields publicly. Bind the entire native row to approval.
 *
 * @param array $target Validated category.
 * @param array $storage Current term, metadata and provider defaults.
 */
function read_tsf_category( array $target, array $storage ): array|\WP_Error {
	$id   = $target['id'];
	$rows = $storage['values'][ THE_SEO_FRAMEWORK_TERM_OPTIONS ] ?? array();
	wp_cache_delete( $id, 'term_meta' );
	Term::refresh_static_properties();
	$flags = read_tsf_flags( $target, $storage );
	if ( is_wp_error( $flags ) ) {
		return $flags;
	}
	$stored = $rows ? get_term_meta( $id, THE_SEO_FRAMEWORK_TERM_OPTIONS, true ) : array();
	$error  = I\error( 'robots', 'Inspect ambiguous, filtered or unsupported category metadata in The SEO Framework before editing.', 409 );
	if ( count( $rows ) > 1 || ! is_array( $stored ) || ( $rows && maybe_serialize( $stored ) !== $rows[0]['meta_value'] )
		|| array_diff_key(
			$storage['values'],
			array(
				THE_SEO_FRAMEWORK_TERM_OPTIONS => true,
				TSF_META                       => true,
			)
		) ) {
		return $error;
	}
	$raw = Term::get_meta( $id );
	if ( array_replace( Term::get_default_meta( $id ), $stored ) !== $raw
		|| array_diff_key( TSF_NATIVE, $raw ) || ! valid_tsf_robots( $raw ) || array_any( $raw, static fn( $value ) => ! is_scalar( $value ) ) ) {
		return $error;
	}
	$inherited = \The_SEO_Framework\Meta\Robots::get_generated_meta(
		array(
			'id'  => $id,
			'tax' => 'category',
		),
		array_keys( TSF_NATIVE ),
		\The_SEO_Framework\ROBOTS_IGNORE_SETTINGS
	);
	$data      = array(
		'taxonomy'      => 'category',
		'term_id'       => $id,
		'name'          => $storage['term']['name'],
		'slug'          => $storage['term']['slug'],
		'inherited'     => array_values( array_intersect( array_keys( TSF_NATIVE ), $inherited ) ),
		'paged_noindex' => (bool) \The_SEO_Framework\Data\Plugin::get_option( 'paged_noindex' ),
		'public'        => (bool) get_option( 'blog_public' ),
	) + array_intersect_key( $raw, TSF_NATIVE ) + $flags;
	$data     += tsf_policy( $data );
	return array(
		'data'          => $data,
		'state'         => array( $data, I\fingerprint( $storage ) ),
		'raw'           => $raw,
		'write_storage' => $storage,
	);
}

/**
 * Refuse an edit that would also change another part of the serialized term record.
 *
 * @param array $item Reviewed category.
 * @param array $changes Validated partial policy.
 */
function preview_tsf_category( array $item, array $changes ): array|\WP_Error {
	$native = array_intersect_key( $changes, TSF_NATIVE );
	if ( $native ) {
		$expected = array_replace( $item['raw'], $native );
		if ( \The_SEO_Framework\Data\Filter\Term::filter_meta_update( $expected ) !== $expected ) {
			return I\error( 'robots', 'The SEO Framework would also change other category data. Inspect its native editor first.', 409 );
		}
	}
	$before = $item['data'];
	return array(
		'changes' => $changes,
		'diff'    => I\diff( $before, $changes + tsf_policy( $changes + $before ) ),
		'warning' => sprintf( 'Category %d (%s). Zero restores inheritance for each native field. False clears a Connector directive. Verify the archive and pagination signed out after saving.', $before['term_id'], $before['slug'] ),
	);
}

/**
 * Protect unreviewed keys even if a native save filter would rewrite them.
 *
 * @param int   $id Category ID.
 * @param array $expected Entire reviewed record after the edit.
 */
function save_tsf_category( int $id, array $expected ): true|\WP_Error {
	$guard = static function ( $result, $object_id, $key, $value ) use ( $id, $expected ) {
		return $id === $object_id && THE_SEO_FRAMEWORK_TERM_OPTIONS === $key && $expected !== $value ? false : $result;
	};
	add_filter( 'update_term_metadata', $guard, PHP_INT_MAX, 4 );
	add_filter( 'add_term_metadata', $guard, PHP_INT_MAX, 4 );
	try {
		Term::save_meta( $id, $expected );
	} finally {
		remove_filter( 'update_term_metadata', $guard, PHP_INT_MAX );
		remove_filter( 'add_term_metadata', $guard, PHP_INT_MAX );
	}
	wp_cache_delete( $id, 'term_meta' );
	return get_term_meta( $id, THE_SEO_FRAMEWORK_TERM_OPTIONS, true ) === $expected
		? true : I\error( 'readback', 'The native category save did not match the review. Inspect its current metadata.', 409 );
}

// Output-only compatibility for existing directives. Editing uses the stricter provider policy.
const ROBOTS_MINIMUM = '5.2.1';

/** Check the verified output interface, even when optional editing is disabled. */
function robots_ready(): bool {
	if ( ! defined( 'THE_SEO_FRAMEWORK_VERSION' )
		|| ! Connector\DependencyVersions\accepts( THE_SEO_FRAMEWORK_VERSION, ROBOTS_MINIMUM, definition()['before'] ) ) {
		return false;
	}
	return I\interfaces_available( array( '\The_SEO_Framework\is_headless', '\The_SEO_Framework\Meta\Robots::get_generated_meta' ) )
		&& ! \The_SEO_Framework\is_headless( 'meta' );
}

/** Only check for existing flags if the public output adapter is unavailable. */
function robots_issue(): ?array {
	global $wpdb;
	if ( robots_ready() || ! $wpdb instanceof \wpdb ) {
		return null;
	}
	// Two indexed existence checks. Do not fetch metadata, post bodies or private IDs.
	$stored = I\WriteGuard\native_rows(
		$wpdb->prepare(
			'SELECT 1 WHERE EXISTS (SELECT 1 FROM %i WHERE meta_key = %s) OR EXISTS (SELECT 1 FROM %i WHERE meta_key = %s)',
			$wpdb->postmeta,
			TSF_META,
			$wpdb->termmeta,
			TSF_META
		)
	);
	if ( $stored ) {
		$version = defined( 'THE_SEO_FRAMEWORK_VERSION' ) ? (string) THE_SEO_FRAMEWORK_VERSION : '';
		return Connector\FeatureErrors\problem( 'Crawler directives', 'The SEO Framework', $version, ROBOTS_MINIMUM, definition()['before'], 'robots_unavailable', 'Saved nosnippet or noimageindex restrictions may be absent. Restore the supported SEO output and verify the public robots tag.' );
	}
	return null;
}

/** Extend only TSF's existing public tag for the exact queried object. */
function register_tsf_robots(): void {
	if ( is_admin() || wp_is_json_request() || is_feed() || is_preview() || is_404()
		|| ! ( is_category() || is_singular( array( 'post', 'page' ) ) ) || ! Connector\is_bound() || ! robots_ready() ) {
		return;
	}
	$object = get_queried_object();
	if ( is_category() && $object instanceof \WP_Term && 'category' === $object->taxonomy ) {
		$values = get_term_meta( $object->term_id, TSF_META, false );
	} elseif ( $object instanceof \WP_Post && 'publish' === $object->post_status && in_array( $object->post_type, array( 'post', 'page' ), true ) ) {
		$values = get_post_meta( $object->ID, TSF_META, false );
	} else {
		return;
	}
	$flags = is_array( $values ) && 1 === count( $values ) ? tsf_flags( $values[0] ) : null;
	if ( ! $flags || ! array_filter( $flags ) ) {
		return;
	}
	add_filter(
		'the_seo_framework_robots_meta_array',
		static function ( $meta, $args, $options ) use ( $flags, $object ) {
			if ( ! is_array( $meta ) || null !== $args || 0 !== $options || get_queried_object() !== $object ) {
				return $meta;
			}
			if ( $flags['nosnippet'] ) {
				unset( $meta['max_snippet'] );
			}
			foreach ( array_keys( array_filter( $flags ) ) as $name ) {
				if ( ! in_array( $name, $meta, true ) ) {
					$meta[ $name ] = $name;
				}
			}
			return $meta;
		},
		1001,
		3
	);
}

add_action( 'wp', __NAMESPACE__ . '\\register_tsf_robots' );
