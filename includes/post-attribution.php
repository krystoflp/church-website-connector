<?php
/**
 * Credit the existing site publisher on singular posts in supported SEO graphs.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Attribution;

use ChurchWebsiteConnector as Connector;

defined( 'ABSPATH' ) || exit;

const MODES = array(
	'all'       => 'All posts',
	'technical' => 'Technical accounts only',
	'off'       => 'Off',
);

/** Absence is the upgrade default. An unreadable choice never enables an override. */
function preferences(): array {
	$settings = Connector\settings();
	if ( ! array_key_exists( 'post_attribution', $settings ) ) {
		return array(
			'mode'     => 'all',
			'accounts' => array(),
		);
	}
	$value = $settings['post_attribution'];
	if ( ! is_array( $value ) || ! is_string( $value['mode'] ?? null ) || ! isset( MODES[ $value['mode'] ] )
		|| ! is_array( $value['accounts'] ?? null ) || ! array_is_list( $value['accounts'] )
		|| array_any( $value['accounts'], static fn( $id ) => ! is_int( $id ) || $id < 1 ) ) {
		return array(
			'mode'     => 'off',
			'accounts' => array(),
		);
	}
	if ( ( $value['binding'] ?? '' ) !== ( $settings['binding_hash'] ?? null ) ) {
		$value['accounts'] = array();
	}
	return array(
		'mode'     => $value['mode'],
		'accounts' => $value['accounts'],
	);
}

/** Do not guess which plugin owns the page when both are loaded. */
function provider(): array {
	$rank = defined( 'RANK_MATH_VERSION' );
	$tsf  = defined( 'THE_SEO_FRAMEWORK_VERSION' );
	if ( $rank === $tsf ) {
		return array(
			'label' => $rank ? 'Multiple SEO providers' : 'No supported SEO provider',
			'hook'  => '',
		);
	}
	$version    = (string) constant( $rank ? 'RANK_MATH_VERSION' : 'THE_SEO_FRAMEWORK_VERSION' );
	$policy     = Connector\Integrations\Seo\definition( $rank ? 'rank-math' : 'seo-framework' );
	$compatible = 1 === preg_match( '/^\d+\.\d+\.\d+(?:\.\d+)*$/D', $version )
		&& Connector\Integrations\version_supported( $policy, $version )
		&& ( ! $rank || ! defined( 'RANK_MATH_PRO_FILE' ) );
	return array(
		'label' => ( $rank ? 'Rank Math ' : 'The SEO Framework ' ) . $version,
		'hook'  => $compatible ? ( $rank ? 'rank_math/schema/validated_data' : 'the_seo_framework_schema_graph_data' ) : '',
	);
}

/**
 * Check the native entity type, including a list of types.
 *
 * @param array  $node Graph entity.
 * @param string $type Expected schema type.
 */
function typed( array $node, string $type ): bool {
	return in_array( $type, (array) ( $node['@type'] ?? array() ), true );
}

/**
 * Require one existing definition for an embedded or referenced WebSite publisher.
 *
 * @param array $site  WebSite node.
 * @param array $graph Native graph.
 */
function publisher( array $site, array $graph ): ?array {
	$ref = $site['publisher'] ?? null;
	$id  = $ref['@id'] ?? null;
	if ( ! is_array( $ref ) || ! is_string( $id ) || '' === trim( $id ) ) {
		return null;
	}
	$matches = array_values( array_filter( $graph, static fn( $node ) => ( $node['@id'] ?? null ) === $id ) );
	if ( count( $matches ) > 1 ) {
		return null;
	}
	$org  = $matches[0] ?? $ref;
	$name = $org['name'] ?? null;
	if ( ! typed( $org, 'Organization' ) || typed( $org, 'Person' ) || ! is_string( $name ) || '' === trim( $name )
		|| ( isset( $ref['@type'] ) && $ref['@type'] !== $org['@type'] ) || ( $ref['name'] ?? $name ) !== $name ) {
		return null;
	}
	return array(
		'@type' => $org['@type'],
		'@id'   => $id,
		'name'  => $name,
	);
}

/**
 * Determine the unambiguous post entity and publisher without touching other graph nodes.
 *
 * @param array    $graph Provider's list or keyed map.
 * @param \WP_Post $post  Queried post.
 */
function identify( array $graph, \WP_Post $post ): ?array {
	if ( 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
		return null;
	}
	$ids      = array();
	$sites    = array();
	$pages    = array();
	$articles = array();
	foreach ( $graph as $key => $node ) {
		if ( ! is_array( $node ) ) {
			continue;
		}
		if ( isset( $node['@id'] ) ) {
			$id = $node['@id'];
			if ( ! is_string( $id ) || '' === trim( $id ) || isset( $ids[ $id ] ) ) {
				return null;
			}
			$ids[ $id ] = true;
		}
		if ( typed( $node, 'WebSite' ) ) {
			$sites[] = $node;
		}
		if ( typed( $node, 'WebPage' ) ) {
			$pages[] = $key;
		}
		if ( typed( $node, 'Article' ) || typed( $node, 'BlogPosting' ) || typed( $node, 'NewsArticle' ) ) {
			$articles[] = $key;
		}
	}
	if ( 1 !== count( $sites ) || 1 !== count( $pages ) || count( $articles ) > 1 ) {
		return null;
	}
	$site = $sites[0];
	$page = $graph[ $pages[0] ];
	$url  = get_permalink( $post );
	if ( ! $url || ( $page['url'] ?? null ) !== $url || empty( $page['@id'] ) || empty( $site['@id'] )
		|| ( $page['isPartOf']['@id'] ?? null ) !== $site['@id'] || ! in_array( $site['url'] ?? null, array( home_url(), home_url( '/' ) ), true ) ) {
		return null;
	}
	$publisher = publisher( $site, $graph );
	if ( ! $publisher ) {
		return null;
	}
	$key  = $articles[0] ?? $pages[0];
	$node = $graph[ $key ];
	if ( $articles && ( ( $node['mainEntityOfPage']['@id'] ?? $node['isPartOf']['@id'] ?? null ) !== $page['@id']
		|| ( $node['isPartOf']['@id'] ?? $page['@id'] ) !== $page['@id'] || isset( $page['author'] ) ) ) {
		return null;
	}
	if ( ( isset( $node['publisher'] ) && publisher( $node, $graph ) !== $publisher )
		|| ( isset( $node['url'] ) && $node['url'] !== $url ) ) {
		return null;
	}
	return array(
		'key'       => $key,
		'publisher' => $publisher,
	);
}

/**
 * In technical mode only recognise the provider's own WordPress author credit.
 *
 * @param array    $node   Post entity.
 * @param array    $graph  Native graph.
 * @param \WP_Post $post   WordPress owner.
 */
function native_credit( array $node, array $graph, \WP_Post $post ): bool {
	$owner  = get_userdata( (int) $post->post_author );
	$author = $node['author'] ?? array();
	if ( ! $owner || isset( $node['contributor'] ) || ! is_array( $author ) || ! is_string( $author['@id'] ?? null )
		|| ( $author['name'] ?? null ) !== $owner->display_name || ( isset( $author['@type'] ) && ! typed( $author, 'Person' ) ) ) {
		return false;
	}
	if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
		return \The_SEO_Framework\Meta\Schema\Entities\Author::get_id( array( 'uid' => $owner->ID ) ) === $author['@id'];
	}
	$people = array_filter( $graph, static fn( $item ) => ( $item['@id'] ?? null ) === $author['@id'] );
	$person = array_first( $people );
	return 1 === count( $people ) && typed( $person, 'Person' ) && ( $person['name'] ?? null ) === $owner->display_name
		&& in_array( $author['@id'], array( get_author_posts_url( $owner->ID ), get_permalink( $post ) . '#author' ), true );
}

/**
 * Compute a replacement without writing through TSF's shared PHP references.
 *
 * @param array    $graph   Provider graph.
 * @param \WP_Post $post    Current public post.
 * @param array    $choice  Mode and explicitly selected accounts.
 * @param array    $target  Validated graph location.
 */
function replace_author( array $graph, \WP_Post $post, array $choice, array $target ): array {
	$key  = $target['key'];
	$node = $graph[ $key ];
	if ( 'all' !== $choice['mode'] && ( 'technical' !== $choice['mode'] || ! in_array( (int) $post->post_author, $choice['accounts'], true )
		|| array_any( $graph, static fn( $item ) => isset( $item['contributor'] ) && is_array( $item ) && typed( $item, 'WebPage' ) )
		|| ! native_credit( $node, $graph, $post ) ) ) {
		return $graph;
	}
	unset( $node['author'] );
	$node['author'] = $target['publisher'];
	$graph[ $key ]  = $node;
	return $graph;
}

/** Only front-end singular, public, unprotected WordPress posts qualify. */
function current_post(): ?\WP_Post {
	if ( is_admin() || wp_is_json_request() || is_feed() || is_preview() || ! is_singular( 'post' ) || ! Connector\is_bound() ) {
		return null;
	}
	$post = get_queried_object();
	return $post instanceof \WP_Post && 'post' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password ? $post : null;
}

/** Install at most one provider filter. Off leaves the provider's pipeline untouched. */
function register(): void {
	$post = current_post();
	if ( ! $post ) {
		return;
	}
	$choice = preferences();
	$hook   = provider()['hook'];
	if ( ! $hook || 'off' === $choice['mode'] || ( 'technical' === $choice['mode'] && ! in_array( (int) $post->post_author, $choice['accounts'], true ) ) ) {
		return;
	}
	add_filter(
		$hook,
		static function ( $graph, $args = null ) use ( $post, $choice ) {
			if ( ! is_array( $graph ) || null !== $args || get_queried_object_id() !== $post->ID ) {
				return $graph;
			}
			$target = identify( $graph, $post );
			return $target ? replace_author( $graph, $post, $choice, $target ) : $graph;
		},
		1001,
		2
	);
}

add_action( 'wp', __NAMESPACE__ . '\\register' );
