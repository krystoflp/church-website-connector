<?php
/**
 * Bounded SEO fields and site settings, using native vendor data and REST interfaces.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Integrations\Seo;

use ChurchWebsiteConnector\Integrations as I;

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/integration-write-guard.php';
require_once __DIR__ . '/tsf-robots.php';

function definition(): array {
	return array(
		'label'      => 'The SEO Framework',
		'constant'   => 'THE_SEO_FRAMEWORK_VERSION',
		'minimum'    => '5.2.3',
		'before'     => '5.3',
		'tested'     => '5.2.3',
		'interfaces' => array( 'tsf', '\\The_SEO_Framework\\is_headless', '\\The_SEO_Framework\\Helper\\Post_Type::is_supported', '\\The_SEO_Framework\\Data\\Filter\\Post::filter_meta_update', '\\The_SEO_Framework\\Data\\Filter\\Plugin::filter_settings_update', '\\The_SEO_Framework\\Helper\\Taxonomy::is_supported', '\\The_SEO_Framework\\Data\\Plugin\\Term::save_meta', '\\The_SEO_Framework\\Data\\Filter\\Term::filter_meta_update', '\\The_SEO_Framework\\Meta\\Robots::get_generated_meta' ),
		'operations' => array( 'update' ),
	);
}

function text( int $length = 2000 ): array {
	return array(
		'type'      => 'string',
		'maxLength' => $length,
	);
}

function toggle(): array {
	return array( 'type' => 'boolean' );
}

function url(): array {
	return array(
		'type'      => 'string',
		'maxLength' => 2000,
		'format'    => 'uri',
	);
}

function schemas(): array {
	$post     = array(
		'title'                => text(),
		'description'          => text( 5000 ),
		'canonical_url'        => url(),
		'noindex'              => array(
			'type' => 'integer',
			'enum' => array( -1, 0, 1 ),
		),
		'nofollow'             => array(
			'type' => 'integer',
			'enum' => array( -1, 0, 1 ),
		),
		'noarchive'            => array(
			'type' => 'integer',
			'enum' => array( -1, 0, 1 ),
		),
		'nosnippet'            => toggle() + array( 'description' => 'Suppress snippets for this item. False restores native output.' ),
		'noimageindex'         => toggle() + array( 'description' => 'Request no image indexing for this item. False restores native output.' ),
		'og_title'             => text(),
		'og_description'       => text( 5000 ),
		'twitter_title'        => text(),
		'twitter_description'  => text( 5000 ),
		'social_image_url'     => url(),
		'social_image_id'      => array(
			'type'    => 'integer',
			'minimum' => 0,
		),
		'exclude_local_search' => toggle(),
		'exclude_from_archive' => toggle(),
	);
	$settings = array(
		'site_title'                   => text(),
		'homepage_title'               => text(),
		'homepage_description'         => text( 5000 ),
		'homepage_og_title'            => text(),
		'homepage_og_description'      => text( 5000 ),
		'homepage_twitter_title'       => text(),
		'homepage_twitter_description' => text( 5000 ),
		'title_separator'              => array(
			'type' => 'string',
			'enum' => array( 'hyphen', 'ndash', 'mdash', 'bull', 'middot', 'pipe', 'raquo', 'laquo', 'gt', 'lt' ),
		),
		'title_rem_additions'          => toggle(),
		'title_rem_prefixes'           => toggle(),
		'auto_description'             => toggle(),
		'site_noindex'                 => toggle(),
		'site_nofollow'                => toggle(),
		'site_noarchive'               => toggle(),
		'homepage_noindex'             => toggle(),
		'homepage_nofollow'            => toggle(),
		'homepage_noarchive'           => toggle(),
		'author_noindex'               => toggle(),
		'date_noindex'                 => toggle(),
		'search_noindex'               => toggle(),
		'sitemaps_output'              => toggle(),
		'sitemap_query_limit'          => array(
			'type'    => 'integer',
			'minimum' => 1,
			'maximum' => 50000,
		),
		'sitemaps_modified'            => toggle(),
		'sitemaps_robots'              => toggle(),
		'og_tags'                      => toggle(),
		'twitter_tags'                 => toggle(),
	);
	return array(
		'post'     => $post,
		'category' => array_intersect_key( $post, TSF_NATIVE + TSF_FLAGS ),
		'settings' => $settings,
	);
}

function tsf_map(): array {
	return array(
		'title'                => '_genesis_title',
		'description'          => '_genesis_description',
		'canonical_url'        => '_genesis_canonical_uri',
		'noindex'              => '_genesis_noindex',
		'nofollow'             => '_genesis_nofollow',
		'noarchive'            => '_genesis_noarchive',
		'og_title'             => '_open_graph_title',
		'og_description'       => '_open_graph_description',
		'twitter_title'        => '_twitter_title',
		'twitter_description'  => '_twitter_description',
		'social_image_url'     => '_social_image_url',
		'social_image_id'      => '_social_image_id',
		'exclude_local_search' => 'exclude_local_search',
		'exclude_from_archive' => 'exclude_from_archive',
	);
}

function permission( array $target ): true|\WP_Error {
	if ( 'seo-framework' !== $target['provider'] ) {
		return I\error( 'provider', 'Unsupported SEO integration.', 400 );
	}
	if ( \The_SEO_Framework\is_headless( 'settings' === $target['kind'] ? 'settings' : 'meta' ) ) {
		return I\error( 'headless', 'The SEO Framework is managing these values in headless mode. Its stored settings cannot be reliably reviewed here.', 409 );
	}
	if ( 'category' === $target['kind'] ) {
		$term = get_term( $target['id'], 'category' );
		return $term instanceof \WP_Term && current_user_can( 'edit_term', $term->term_id ) && \The_SEO_Framework\Helper\Taxonomy::is_supported( 'category' )
			? true : I\error( 'forbidden', 'Select an editable category supported by The SEO Framework.', 403 );
	}
	if ( 'post' === $target['kind'] ) {
		$post = get_post( $target['id'] );
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) || 'trash' === $post->post_status || ! current_user_can( 'edit_post', $post->ID ) ) {
			return I\error( 'forbidden', 'Your account must be allowed to edit this existing post or page.', 403 );
		}
		if ( ! \The_SEO_Framework\Helper\Post_Type::is_supported( $post->post_type ) ) {
			return I\error( 'forbidden', 'The SEO Framework does not permit SEO editing for this item.', 403 );
		}
	} else {
		$cap = THE_SEO_FRAMEWORK_SETTINGS_CAP;
		if ( ! current_user_can( $cap ) ) {
			return I\error( 'forbidden', 'Your account does not have the plugin’s native settings permission.', 403 );
		}
	}
	return true;
}

function schema( array $target ): array {
	return schemas()[ $target['kind'] ];
}

function raw( array $target ): array {
	return 'post' === $target['kind'] ? tsf()->data()->plugin()->post()->get_meta( $target['id'] ) : tsf()->data()->plugin()->get_options();
}

function visible( array $target, array $raw ): array {
	$fields = schema( $target );
	$out    = array();
	$map    = 'post' === $target['kind'] ? tsf_map() : array_combine( array_keys( $fields ), array_keys( $fields ) );
	foreach ( array_intersect_key( $fields, $map ) as $name => $spec ) {
		$value        = $raw[ $map[ $name ] ] ?? null;
		$out[ $name ] = match ( $spec['type'] ) {
			'boolean' => in_array( $value, array( true, 1, '1', 'on' ), true ), 'integer' => (int) $value, 'array' => is_array( $value ) ? $value : array(), default => is_string( $value ) ? $value : '' };
	}
	return $out;
}

/**
 * Refresh the provider cache against the physical option snapshot.
 *
 * @param array $storage Current option rows.
 */
function refresh_settings( array $storage ): void {
	$name       = THE_SEO_FRAMEWORK_SITE_OPTIONS;
	$stored     = $storage['values']['record'][0]['option_value'] ?? null;
	$autoload   = wp_cache_get( 'alloptions', 'options' );
	$absent     = wp_cache_get( 'notoptions', 'options' );
	$individual = wp_cache_get( $name, 'options', false, $found );
	if ( $found && $individual !== $stored ) {
		wp_cache_delete( $name, 'options' );
	}
	if ( isset( $autoload[ $name ] ) && $autoload[ $name ] !== $stored ) {
		wp_cache_delete( 'alloptions', 'options' );
	}
	if ( null !== $stored && isset( $absent[ $name ] ) ) {
		wp_cache_delete( 'notoptions', 'options' );
	}
	\The_SEO_Framework\Data\Plugin::refresh_static_properties();
}

function read( array $target ) {
	$ok = permission( $target );
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	$storage = I\WriteGuard\storage( $target );
	if ( is_wp_error( $storage ) ) {
		return $storage;
	}
	// Native editors in another request can update the database while this request
	// still holds the previous vendor or WordPress memoized value.
	if ( 'post' === $target['kind'] ) {
		wp_cache_delete( $target['id'], 'post_meta' );
		\The_SEO_Framework\Data\Plugin\Post::refresh_static_properties();
	} else {
		$category = 'category' === $target['kind'];
		refresh_settings( $category ? $storage['defaults'] : $storage );
		if ( $category ) {
			return read_tsf_category( $target, $storage );
		}
	}
	$raw   = raw( $target );
	$state = $raw;
	$data  = visible( $target, $raw );
	if ( 'post' === $target['kind'] ) {
		$flags = read_tsf_flags( $target, $storage );
		if ( is_wp_error( $flags ) ) {
			return $flags;
		}
		$data += $flags;
		$post  = get_post( $target['id'] );
		$state = array( $raw, $post->post_type, $post->post_status, $post->post_modified_gmt, hash( 'sha256', $post->post_content ) );
	}
	return array(
		'data'          => $data,
		'state'         => array( $state, I\fingerprint( $storage ) ),
		'raw'           => $raw,
		'write_storage' => $storage,
	);
}

function prepare( array $target, array $item, string $operation, array $changes ) {
	if ( 'update' !== $operation ) {
		return I\error( 'operation', 'SEO integrations support reviewed field updates.' );
	}
	$schema = schema( $target );
	$clean  = I\validate_fields( $changes, $schema );
	if ( is_wp_error( $clean ) ) {
		return $clean;
	}
	if ( ! valid_tsf_robots( $clean ) ) {
		return I\error( 'robots', 'Use integers -1, 0 or 1 for native directives and booleans for nosnippet and noimageindex.' );
	}
	if ( 'category' === $target['kind'] ) {
		return preview_tsf_category( $item, $clean );
	}
	$merged = $item['raw'];
	$map    = 'post' === $target['kind'] ? tsf_map() : array_combine( array_keys( $schema ), array_keys( $schema ) );
	foreach ( array_diff_key( $clean, TSF_FLAGS ) as $name => $value ) {
		$merged[ $map[ $name ] ] = is_bool( $value ) ? (int) $value : $value;
	}
	$normalised = 'post' === $target['kind'] ? \The_SEO_Framework\Data\Filter\Post::filter_meta_update( $merged ) : \The_SEO_Framework\Data\Filter\Plugin::filter_settings_update( $merged, THE_SEO_FRAMEWORK_SITE_OPTIONS, $merged );
	$normalised = visible( $target, $normalised );
	if ( 'post' === $target['kind'] && isset( $clean['social_image_url'] ) && $normalised['social_image_id'] !== $item['data']['social_image_id'] ) {
		// TSF clears the attached image ID when its URL is removed. Include this in the approval.
		$clean['social_image_id'] = $normalised['social_image_id'];
	}
	$clean = array_intersect_key( $normalised, $clean ) + array_intersect_key( $clean, TSF_FLAGS );
	return array(
		'changes' => $clean,
		'diff'    => I\diff( $item['data'], $clean ),
		'warning' => 'settings' === $target['kind'] ? 'Preview only. This changes site-wide SEO behaviour; review indexing and sitemap effects before approval.' : 'Preview only. Review the SEO metadata diff before approval.',
	);
}

function write( array $target, array $item, string $operation, array $changes ) {
	$allowed = permission( $target );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	if ( 'category' === $target['kind'] && array_intersect_key( $changes, TSF_NATIVE ) ) {
		$item['expected_term'] = array_replace( $item['raw'], array_intersect_key( $changes, TSF_NATIVE ) );
	}
	return I\WriteGuard\run( $target, $item, $operation, static fn() => save( $target, $item, $changes ) );
}

function save( array $target, array $item, array $changes ) {
	$values = 'post' === $target['kind'] ? $item['raw'] : array();
	$native = array_diff_key( $changes, TSF_FLAGS );
	foreach ( $native as $name => $value ) {
		$key            = 'post' === $target['kind'] ? tsf_map()[ $name ] : $name;
		$values[ $key ] = is_bool( $value ) ? (int) $value : $value;
	}
	if ( 'category' === $target['kind'] && $native ) {
		$result = save_tsf_category( $target['id'], $item['expected_term'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
	} elseif ( 'post' === $target['kind'] && $native ) {
		$keys       = array_intersect_key( tsf_map(), $changes );
		$unreviewed = array_diff_key( $item['raw'], array_flip( $keys ) );
		$modifiers  = array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' );
		$preserve   = static function ( $result, $id, $key ) use ( $target, $unreviewed ) {
			return $target['id'] === $id && array_key_exists( $key, $unreviewed ) ? true : $result;
		};
		foreach ( $modifiers as $hook ) {
			add_filter( $hook, $preserve, PHP_INT_MAX, 3 );
		}
		try {
			tsf()->data()->plugin()->post()->save_meta( $target['id'], $values );
		} finally {
			foreach ( $modifiers as $hook ) {
				remove_filter( $hook, $preserve, PHP_INT_MAX );
			}
		}
		$actual = array_intersect_key( raw( $target ), $unreviewed );
		if ( I\canonical( $actual ) !== I\canonical( $unreviewed ) ) {
			return I\error( 'readback', 'Other SEO metadata changed during the save. Inspect the page before retrying.', 409 );
		}
	} elseif ( 'settings' === $target['kind'] ) {
		tsf()->data()->plugin()->update_option( $values );
		\The_SEO_Framework\Sitemap\Registry::refresh_sitemaps();
		\The_SEO_Framework\Helper\Query\Exclusion::clear_excluded_post_ids_cache();
	}
	if ( array_intersect_key( $changes, TSF_FLAGS ) ) {
		save_tsf_flags( $target, $changes + $item['data'] );
	}
	if ( in_array( $target['kind'], array( 'post', 'category' ), true ) ) {
		$saved = read( $target );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$after = $saved['data'];
	} else {
		$after = visible( $target, raw( $target ) );
	}
	foreach ( $changes as $key => $value ) {
		if ( I\canonical( $after[ $key ] ?? null ) !== I\canonical( $value ) ) {
			return I\error( 'readback', 'The plugin normalised or refused an approved field. Inspect the saved SEO values.', 502 );
		}
	}
	return array( 'verified_fields' => array_keys( $changes ) );
}

function listing( int $page, int $limit, $type ) {
	if ( ! in_array( $type, array( 'post', 'page' ), true ) ) {
		return I\error( 'post_type', 'Choose post or page.' );
	}
	$query = new \WP_Query(
		array(
			'post_type'      => $type,
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => $limit,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		)
	);
	$items = array();
	foreach ( $query->posts as $post ) {
		$target = array(
			'provider' => 'seo-framework',
			'kind'     => 'post',
			'id'       => $post->ID,
			'section'  => '',
		);
		if ( ! is_wp_error( permission( $target ) ) ) {
			$items[] = array(
				'id'        => $post->ID,
				'post_type' => $post->post_type,
				'title'     => $post->post_title,
				'status'    => $post->post_status,
			);
		}
	}
	return $items;
}
