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

function definition( string $provider ): array {
	return 'seo-framework' === $provider
		? array(
			'label'      => 'The SEO Framework',
			'constant'   => 'THE_SEO_FRAMEWORK_VERSION',
			'minimum'    => '5.2.1',
			'before'     => '5.3',
			'tested'     => '5.2.3',
			'interfaces' => array( 'tsf', '\\The_SEO_Framework\\is_headless', '\\The_SEO_Framework\\Helper\\Post_Type::is_supported', '\\The_SEO_Framework\\Data\\Filter\\Post::filter_meta_update', '\\The_SEO_Framework\\Data\\Filter\\Plugin::filter_settings_update', '\\The_SEO_Framework\\Helper\\Taxonomy::is_supported', '\\The_SEO_Framework\\Data\\Plugin\\Term::save_meta', '\\The_SEO_Framework\\Data\\Filter\\Term::filter_meta_update', '\\The_SEO_Framework\\Meta\\Robots::get_generated_meta' ),
			'operations' => array( 'update' ),
		)
		: array(
			'label'      => 'Rank Math',
			'constant'   => 'RANK_MATH_VERSION',
			'minimum'    => '1.0.282',
			'before'     => '1.1',
			'tested'     => '1.0.285',
			'interfaces' => array( 'rank_math', '\\RankMath\\Helper::get_settings', '\\RankMath\\Rest\\Rest_Helper::get_post_permissions_check', '\\RankMath\\Admin\\Sanitize_Settings::sanitize' ),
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

function robots(): array {
	return array(
		'type'        => 'array',
		'maxItems'    => 8,
		'uniqueItems' => true,
		'items'       => array(
			'type' => 'string',
			'enum' => array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex', 'notranslate' ),
		),
	);
}

function schemas( string $provider ): array {
	if ( 'seo-framework' === $provider ) {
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
	$post    = array(
		'title'               => text(),
		'description'         => text( 5000 ),
		'canonical_url'       => url(),
		'focus_keyword'       => text(),
		'robots'              => robots(),
		'og_title'            => text(),
		'og_description'      => text( 5000 ),
		'twitter_title'       => text(),
		'twitter_description' => text( 5000 ),
		'og_image'            => url(),
		'twitter_image'       => url(),
	);
	$general = array(
		'breadcrumbs'               => toggle(),
		'breadcrumbs_home'          => toggle(),
		'breadcrumbs_separator'     => text( 30 ),
		'nofollow_external_links'   => toggle(),
		'nofollow_image_links'      => toggle(),
		'new_window_external_links' => toggle(),
	);
	$titles  = array(
		'homepage_title'           => text(),
		'homepage_description'     => text( 5000 ),
		'title_separator'          => text( 20 ),
		'capitalize_titles'        => toggle(),
		'noindex_empty_taxonomies' => toggle(),
		'robots_global'            => robots(),
		'twitter_card_type'        => array(
			'type' => 'string',
			'enum' => array( 'summary', 'summary_large_image' ),
		),
	);
	$sitemap = array(
		'items_per_page'         => array(
			'type'    => 'integer',
			'minimum' => 1,
			'maximum' => 50000,
		),
		'include_images'         => toggle(),
		'include_featured_image' => toggle(),
		'authors_sitemap'        => toggle(),
		'exclude_posts'          => array(
			'type'      => 'string',
			'maxLength' => 5000,
			'pattern'   => '^([0-9]+(,[ ]*[0-9]+)*)?$',
		),
		'exclude_terms'          => array(
			'type'      => 'string',
			'maxLength' => 5000,
			'pattern'   => '^([0-9]+(,[ ]*[0-9]+)*)?$',
		),
	);
	return array(
		'category' => array(
			'robots'        => category_schema() + array( 'description' => 'Exact override for restoration. An empty list restores inheritance.' ),
			'robots_add'    => category_schema() + array( 'description' => 'Set selected directives and replace their opposites.' ),
			'robots_remove' => category_schema() + array( 'description' => 'Remove selected directives from the current policy.' ),
		),
		'post'     => $post,
		'general'  => $general,
		'titles'   => $titles,
		'sitemap'  => $sitemap,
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

function rank_map(): array {
	return array(
		'title'               => 'rank_math_title',
		'description'         => 'rank_math_description',
		'canonical_url'       => 'rank_math_canonical_url',
		'focus_keyword'       => 'rank_math_focus_keyword',
		'robots'              => 'rank_math_robots',
		'og_title'            => 'rank_math_facebook_title',
		'og_description'      => 'rank_math_facebook_description',
		'twitter_title'       => 'rank_math_twitter_title',
		'twitter_description' => 'rank_math_twitter_description',
		'og_image'            => 'rank_math_facebook_image',
		'twitter_image'       => 'rank_math_twitter_image',
	);
}

function permission( array $target ): true|\WP_Error {
	if ( 'seo-framework' === $target['provider'] && \The_SEO_Framework\is_headless( 'settings' === $target['kind'] ? 'settings' : 'meta' ) ) {
		return I\error( 'headless', 'The SEO Framework is managing these values in headless mode. Its stored settings cannot be reliably reviewed here.', 409 );
	}
	if ( 'category' === $target['kind'] ) {
		$term = get_term( $target['id'], 'category' );
		if ( 'seo-framework' === $target['provider'] ) {
			return $term instanceof \WP_Term && current_user_can( 'edit_term', $term->term_id ) && \The_SEO_Framework\Helper\Taxonomy::is_supported( 'category' )
				? true : I\error( 'forbidden', 'Select an editable category supported by The SEO Framework.', 403 );
		}
		if ( ! $term instanceof \WP_Term || ! current_user_can( 'edit_term', $term->term_id ) || ! \RankMath\Helper::has_cap( 'onpage_advanced' ) ) {
			return I\error( 'forbidden', 'Select an existing category with term and Rank Math advanced permissions.', 403 );
		}
		$request = new \WP_REST_Request( 'POST', '/rankmath/v1/updateMeta' );
		$request->set_body_params(
			array(
				'objectID'   => $term->term_id,
				'objectType' => 'term',
			)
		);
		return true === \RankMath\Rest\Rest_Helper::get_term_permissions_check( $request ) ? true : I\error( 'forbidden', 'Rank Math declined this category.', 403 );
	}
	if ( 'post' === $target['kind'] ) {
		$post = get_post( $target['id'] );
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) || 'trash' === $post->post_status || ! current_user_can( 'edit_post', $post->ID ) ) {
			return I\error( 'forbidden', 'Your account must be allowed to edit this existing post or page.', 403 );
		}
		if ( 'seo-framework' === $target['provider'] ) {
			if ( ! \The_SEO_Framework\Helper\Post_Type::is_supported( $post->post_type ) ) {
				return I\error( 'forbidden', 'The SEO Framework does not permit SEO editing for this item.', 403 );
			}
		} else {
			$request = new \WP_REST_Request( 'POST', '/rankmath/v1/updateMeta' );
			$request->set_body_params(
				array(
					'objectID'   => $post->ID,
					'objectType' => 'post',
				)
			);
			$allowed = \RankMath\Rest\Rest_Helper::get_post_permissions_check( $request );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			if ( true !== $allowed ) {
				return I\error( 'forbidden', 'Rank Math does not permit editing this item.', 403 );
			}
		}
	} else {
		$cap = 'seo-framework' === $target['provider'] ? THE_SEO_FRAMEWORK_SETTINGS_CAP : 'rank_math_' . $target['section'];
		if ( ! current_user_can( $cap ) ) {
			return I\error( 'forbidden', 'Your account does not have the plugin’s native settings permission.', 403 );
		}
	}
	return true;
}

function schema( array $target ): array {
	return schemas( $target['provider'] )[ 'settings' === $target['kind'] && 'rank-math' === $target['provider'] ? $target['section'] : $target['kind'] ];
}

function raw( array $target ): array {
	if ( 'seo-framework' === $target['provider'] ) {
		return 'post' === $target['kind'] ? tsf()->data()->plugin()->post()->get_meta( $target['id'] ) : tsf()->data()->plugin()->get_options();
	}
	if ( 'settings' === $target['kind'] ) {
		return (array) \RankMath\Helper::get_settings( $target['section'] );
	}
	$result = array();
	foreach ( rank_map() as $key ) {
		$result[ $key ] = get_post_meta( $target['id'], $key, true );
	}
	return $result;
}

function visible( array $target, array $raw ): array {
	$fields = schema( $target );
	$out    = array();
	$map    = 'post' === $target['kind'] ? ( 'seo-framework' === $target['provider'] ? tsf_map() : rank_map() ) : array_combine( array_keys( $fields ), array_keys( $fields ) );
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
 * @param array $target Provider and settings section.
 * @param array $storage Current option rows.
 */
function refresh_settings( array $target, array $storage ): true|\WP_Error {
	$name       = I\WriteGuard\option_name( $target );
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
	if ( 'seo-framework' === $target['provider'] ) {
		\The_SEO_Framework\Data\Plugin::refresh_static_properties();
	} else {
		$settings = rank_math()->settings;
		if ( ! is_callable( array( $settings, 'reset' ) ) ) {
			return I\error( 'unavailable', 'Rank Math could not refresh its settings. Check the installed plugin before retrying.', 503 );
		}
		$settings->reset();
	}
	return true;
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
		if ( 'seo-framework' === $target['provider'] ) {
			\The_SEO_Framework\Data\Plugin\Post::refresh_static_properties();
		}
	} else {
		$category = 'category' === $target['kind'];
		$ready    = refresh_settings(
			$category ? array(
				'provider' => $target['provider'],
				'section'  => 'titles',
			) : $target,
			$category ? $storage['defaults'] : $storage
		);
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		if ( $category ) {
			return 'seo-framework' === $target['provider'] ? read_tsf_category( $target, $storage ) : read_category( $target, $storage );
		}
	}
	$raw   = raw( $target );
	$state = $raw;
	$data  = visible( $target, $raw );
	if ( 'post' === $target['kind'] ) {
		if ( 'seo-framework' === $target['provider'] ) {
			$flags = read_tsf_flags( $target, $storage );
			if ( is_wp_error( $flags ) ) {
				return $flags;
			}
			$data += $flags;
		}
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

function rank_field_types( array $fields ): array {
	$types = array();
	foreach ( $fields as $key => $spec ) {
		$types[ $key ] = match ( $spec['type'] ) {
			'boolean' => 'toggle', 'integer' => 'number', 'array' => 'checkboxlist', default => 'text' };
	}
	return $types;
}

function prepare( array $target, array $item, string $operation, array $changes ) {
	if ( 'update' !== $operation ) {
		return I\error( 'operation', 'SEO integrations support reviewed field updates.' );
	}
	if ( 'category' === $target['kind'] && 'rank-math' === $target['provider'] ) {
		return preview_category( $target, $item['data'], $changes );
	}
	$schema = schema( $target );
	$clean  = I\validate_fields( $changes, $schema );
	if ( is_wp_error( $clean ) ) {
		return $clean;
	}
	foreach ( array( 'robots', 'robots_global' ) as $robots_key ) {
		if ( isset( $clean[ $robots_key ] ) && ( ( in_array( 'index', $clean[ $robots_key ], true ) && in_array( 'noindex', $clean[ $robots_key ], true ) ) || ( in_array( 'follow', $clean[ $robots_key ], true ) && in_array( 'nofollow', $clean[ $robots_key ], true ) ) ) ) {
			return I\error( 'robots', 'Do not combine contradictory robots directives.' );
		}
	}
	if ( 'seo-framework' === $target['provider'] ) {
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
	} elseif ( 'settings' === $target['kind'] ) {
		$normalised = \RankMath\Admin\Sanitize_Settings::sanitize( $clean, rank_field_types( $schema ) );
		$clean      = array_intersect_key( visible( $target, $normalised ), $clean );
	} else {
		$sanitizer  = \RankMath\Rest\Sanitize::get();
		$normalised = array();
		foreach ( $clean as $name => $value ) {
			$key                = rank_map()[ $name ];
			$normalised[ $key ] = '' === $value || array() === $value ? $value : $sanitizer->sanitize( $key, $value );
		}
		$clean = array_intersect_key( visible( $target, $normalised ), $clean );
	}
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
	if ( 'seo-framework' === $target['provider'] && 'category' === $target['kind'] && array_intersect_key( $changes, TSF_NATIVE ) ) {
		$item['expected_term'] = array_replace( $item['raw'], array_intersect_key( $changes, TSF_NATIVE ) );
	}
	return I\WriteGuard\run( $target, $item, $operation, static fn() => save( $target, $item, $changes ) );
}

function save( array $target, array $item, array $changes ) {
	if ( 'seo-framework' === $target['provider'] ) {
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
	} elseif ( in_array( $target['kind'], array( 'post', 'category' ), true ) ) {
		$meta = array();
		foreach ( $changes as $name => $value ) {
			$meta[ rank_map()[ $name ] ] = $value;
		}
		$result = I\native_rest(
			'POST',
			'/rankmath/v1/updateMeta',
			array(
				'objectID'   => $target['id'],
				'objectType' => 'category' === $target['kind'] ? 'term' : 'post',
				'meta'       => $meta,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
	} else {
		$result = I\native_rest(
			'POST',
			'/rankmath/v1/updateSettings',
			array(
				'type'       => $target['section'],
				'settings'   => $changes,
				'fieldTypes' => rank_field_types( schema( $target ) ),
				'updated'    => array_keys( $changes ),
				'isReset'    => false,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
	}
	if ( 'category' === $target['kind'] || ( 'seo-framework' === $target['provider'] && 'post' === $target['kind'] ) ) {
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

function listing( string $provider, int $page, int $limit, $type ) {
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
			'provider' => $provider,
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

/** Rank Math's taxonomy renderer accepts these basic directives. */
function category_schema(): array {
	$schema                  = robots();
	$schema['items']['enum'] = array_diff( $schema['items']['enum'], array( 'notranslate' ) );
	return $schema;
}

/**
 * Check a list against the supported basic category directives.
 *
 * @param mixed $values Stored or requested directives.
 */
function valid_robots( mixed $values ): bool {
	return is_array( $values ) && array_is_list( $values )
		&& count( array_filter( $values, 'is_string' ) ) === count( $values )
		&& ! array_diff( $values, category_schema()['items']['enum'] )
		&& count( array_unique( $values ) ) === count( $values )
		&& count( array_intersect( $values, array( 'index', 'noindex' ) ) ) < 2
		&& count( array_intersect( $values, array( 'follow', 'nofollow' ) ) ) < 2;
}

/**
 * Model basic directives before frontend filters and advanced limits.
 *
 * @param array $data Category and inherited policy.
 * @param array $robots Term override or an empty list.
 */
function category_policy( array $data, array $robots ): array {
	$base = $robots ? $robots : $data['inherited'];
	if ( ! $robots && $data['empty_noindex'] && ! $data['custom_defaults'] ) {
		$base = array();
	}
	$effective = array_values( array_diff( $base, array( 'index', 'noindex', 'follow', 'nofollow' ) ) );
	$index     = $data['empty_noindex'] || ! $data['public'] || in_array( 'noindex', $base, true ) ? 'noindex' : 'index';
	$follow    = ! $data['public'] || in_array( 'nofollow', $base, true ) ? 'nofollow' : 'follow';
	return array(
		'robots'          => $robots,
		'inherits'        => ! $robots,
		'effective'       => array_merge( array( $index, $follow ), $effective ),
		'effective_paged' => array_merge( array( $data['paged_noindex'] ? 'noindex' : $index, $follow ), $effective ),
	);
}

/**
 * Read the reviewed term and its basic robots policy.
 *
 * @param array $target Verified category target.
 * @param array $storage Current term and settings snapshot.
 */
function read_category( array $target, array $storage ): array|\WP_Error {
	$id   = $target['id'];
	$term = $storage['term'];
	$rows = $storage['values']['rank_math_robots'] ?? array();
	wp_cache_delete( $id, 'term_meta' );
	$robots = $rows ? get_term_meta( $id, 'rank_math_robots', true ) : array();
	$custom = (bool) \RankMath\Helper::get_settings( 'titles.tax_category_custom_robots' );
	$base   = \RankMath\Helper::get_settings( $custom ? 'titles.tax_category_robots' : 'titles.robots_global' );
	$base   = $base ? $base : array( 'index', 'follow' );
	if ( count( $rows ) > 1 || array_diff_key( $storage['values'], array( 'rank_math_robots' => true ) ) || ! valid_robots( $robots ) || ! valid_robots( $base ) || ( $rows && maybe_serialize( $robots ) !== $rows[0]['meta_value'] ) ) {
		return I\error( 'robots', 'Inspect ambiguous or unsupported category directives in Rank Math before editing.', 409 );
	}
	$empty = false;
	if ( 0 === (int) $term['count'] && \RankMath\Helper::get_settings( 'titles.noindex_empty_taxonomies' ) ) {
		$children = get_terms(
			array(
				'taxonomy' => 'category',
				'parent'   => $id,
				'number'   => 1,
				'fields'   => 'ids',
			)
		);
		if ( is_wp_error( $children ) ) {
			return $children;
		}
		$empty = ! $children;
	}
	$data  = array(
		'taxonomy'        => 'category',
		'term_id'         => $id,
		'name'            => $term['name'],
		'slug'            => $term['slug'],
		'inherited'       => $base,
		'custom_defaults' => $custom,
		'empty_noindex'   => $empty,
		'paged_noindex'   => (bool) \RankMath\Helper::get_settings( 'titles.noindex_archive_subpages' ),
		'public'          => (bool) get_option( 'blog_public' ),
	);
	$data += category_policy( $data, $robots );
	return array(
		'data'          => $data,
		'state'         => array( $data, I\fingerprint( $storage ) ),
		'write_storage' => $storage,
	);
}

/**
 * Resolve a scoped edit into the exact override for approval.
 *
 * @param array $target Verified category target.
 * @param array $data Current basic policy.
 * @param array $changes Requested edits or restoration.
 */
function preview_category( array $target, array $data, array $changes ): array|\WP_Error {
	$add    = $changes['robots_add'] ?? array();
	$remove = $changes['robots_remove'] ?? array();
	$error  = I\error( 'robots', 'Use distinct supported directives or an exact robots list alone. Use robots [] to restore inheritance.' );
	if ( ! $changes || array_diff_key( $changes, schemas( 'rank-math' )['category'] ) || ( isset( $changes['robots'] ) && count( $changes ) > 1 ) ) {
		return $error;
	}
	foreach ( $changes as $values ) {
		if ( ! valid_robots( $values ) ) {
			return $error;
		}
	}
	if ( isset( $changes['robots'] ) ) {
		$next = $changes['robots'];
	} else {
		if ( array_intersect( $add, $remove ) ) {
			return $error;
		}
		$base     = $data['inherits'] ? $data['inherited'] : $data['robots'];
		$opposite = array(
			'index'    => 'noindex',
			'noindex'  => 'index',
			'follow'   => 'nofollow',
			'nofollow' => 'follow',
		);
		$drop     = array_intersect_key( $opposite, array_flip( $add ) );
		$next     = array_merge( array_diff( $base, $remove, $drop ), array_diff( $add, $base ) );
		if ( ! $next || $next === $base ) {
			return $error;
		}
	}
	return array(
		'changes' => array( 'robots' => $next ),
		'diff'    => I\diff( $data, category_policy( $data, $next ) ),
		'warning' => sprintf( 'Category %d (%s). %s Verify the archive and pagination after saving. Filters can change the rendered directives.', $target['id'], $data['slug'], $next ? 'A term override replaces inheritance.' : 'Restore inherited directives.' ),
	);
}

/**
 * Compare stored overrides without loading or executing the inactive provider.
 *
 * @param array $target Authorised post or category.
 */
function migration_map( array $target ): array {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$plugins                    = get_plugins();
	$term                       = 'category' === $target['kind'];
	$id                         = $target['id'];
	$providers                  = array(
		'rank-math'     => 'seo-by-rank-math/rank-math.php',
		'seo-framework' => 'autodescription/autodescription.php',
	);
	$maps                       = array(
		'rank-math'     => rank_map(),
		'seo-framework' => tsf_map(),
	);
	$result                     = array(
		'source' => $target['provider'],
		'kind'   => $target['kind'],
		'id'     => $id,
		'output' => 'Verify effective metadata, archive pages, sitemaps and downloads with the crawler audit. Stored overrides do not predict generated values.',
	);
	$result['attribution_mode'] = \ChurchWebsiteConnector\Attribution\preferences()['mode'];
	$result['post_status']      = $term ? null : get_post_status( $id );
	$result['public_checks']    = $term ? array( 'archive', 'pagination', 'sitemap' ) : array( 'canonical', 'robots', 'social', 'schema', 'author', 'sitemap' );
	$out                        = array();
	foreach ( $providers as $name => $file ) {
		$version                      = $plugins[ $file ]['Version'] ?? '';
		$active                       = defined( definition( $name )['constant'] );
		$supported                    = I\version_supported( definition( $name ), $version );
		$result['providers'][ $name ] = array(
			'version'   => $version,
			'active'    => $active,
			'supported' => $supported,
		);
		if ( ! $supported || ! current_user_can( 'manage_options' ) || ! current_user_can( 'activate_plugins' ) ) {
			$out[ $name ] = array();
			continue;
		}
		$other             = $target;
		$other['provider'] = $name;
		if ( $active && ( ! I\status( $name )['enabled'] || ! I\status( $name )['compatible'] || true !== permission( $other ) ) ) {
			$out[ $name ] = array();
			continue;
		}
		$tsf                     = 'seo-framework' === $name;
		$options                 = $tsf ? get_option( 'autodescription-site-settings', array() ) : get_option( 'rank-math-options-titles', array() );
		$result['site'][ $name ] = is_array( $options ) ? array_intersect_key( $options, array_flip( $tsf ? array( 'author_noindex', 'site_noindex', 'sitemaps_output', 'knowledge_type' ) : array( 'disable_author_archives', 'author_custom_robots', 'author_robots', 'knowledgegraph_type', 'robots_global' ) ) ) : array();
		$term_values             = $term && $tsf ? get_term_meta( $id, 'autodescription-term-settings', true ) : array();
		if ( '' === $term_values ) {
			$term_values = array();
		}
		foreach ( $maps[ $name ] as $field => $key ) {
			if ( $term && ( $tsf ? ! isset( TSF_NATIVE[ $field ] ) : 'robots' !== $field ) ) {
				continue;
			}
			if ( $term && $tsf ) {
				if ( ! is_array( $term_values ) ) {
					continue;
				}
				$value = $term_values[ $field ] ?? '';
			} else {
				$values = get_metadata( $term ? 'term' : 'post', $id, $key, false );
				if ( ! is_array( $values ) || count( $values ) > 1 ) {
					continue;
				}
				$value = $values[0] ?? '';
			}
			if ( 'robots' === $field && is_array( $value ) && valid_robots( $value ) ) {
				$out[ $name ][ $field ] = $value;
			} elseif ( is_scalar( $value ) && strlen( (string) $value ) <= 5000 ) {
				$out[ $name ][ $field ] = (string) $value;
			}
		}
		if ( $tsf ) {
			$flags = get_metadata( $term ? 'term' : 'post', $id, TSF_META, false );
			if ( is_array( $flags ) && count( $flags ) <= 1 ) {
				foreach ( tsf_flags( $flags[0] ?? array() ) ?? array() as $key => $enabled ) {
					$out[ $name ][ $key ] = $enabled ? '1' : '';
				}
			}
		} elseif ( isset( $out[ $name ]['robots'] ) ) {
			$robots = $out[ $name ]['robots'];
			if ( is_array( $robots ) || '' === $robots ) {
				foreach ( TSF_NATIVE + TSF_FLAGS as $directive => $default ) {
					$out[ $name ][ $directive ] = in_array( $directive, (array) $robots, true ) ? '1' : '';
				}
			}
		}
	}
	foreach ( array_unique( array_merge( array_keys( rank_map() ), array_keys( tsf_map() ), array_keys( TSF_FLAGS ), array( 'schema', 'author_attribution' ) ) ) as $field ) {
		$row = array();
		foreach ( $providers as $name => $file ) {
			$value        = $out[ $name ][ $field ] ?? null;
			$row[ $name ] = array(
				'state' => null === $value ? ( ! $out[ $name ] ? 'inaccessible' : 'unsupported' ) : ( ( '' === $value || array() === $value ) ? 'empty' : 'stored' ),
				'value' => $value,
			);
		}
		$from                       = $target['provider'];
		$to                         = 'rank-math' === $from ? 'seo-framework' : 'rank-math';
		$row['comparison']          = ! isset( $row[ $from ]['value'], $row[ $to ]['value'] ) ? 'unmapped' : ( $row[ $from ]['value'] === $row[ $to ]['value'] ? 'same' : ( 'empty' === $row[ $to ]['state'] ? 'missing_override' : 'different' ) );
		$result['fields'][ $field ] = $row;
	}
	return $result;
}
