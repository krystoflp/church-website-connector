<?php
/**
 * Compare provider metadata with signed-out responses from the bound site.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\RestTools;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\Integrations as I;

defined( 'ABSPATH' ) || exit;

const ROBOT_FLAGS = array( 'noindex', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex' );

/**
 * Fetch same-site evidence without redirects or credentials.
 *
 * @param string $url Derived public address.
 * @param int    $limit Maximum bytes.
 */
function crawler_response( string $url, int $limit ): ?array {
	$parts = wp_parse_url( $url );
	if ( ! $parts || ! Connector\UsedCss\public_cache_url( $url, $parts ) || ( isset( $parts['query'] ) && ! preg_match( '/^(?:p|page_id|cat)=\d+(?:&paged=\d+)?$/D', $parts['query'] ) ) ) {
		return null;
	}
	$response = wp_safe_remote_get(
		$url,
		array(
			'redirection'         => 0,
			'timeout'             => 5,
			'limit_response_size' => $limit,
			'cookies'             => array(),
		)
	);
	return 200 === wp_remote_retrieve_response_code( $response ) ? $response : null;
}

/**
 * Inspect anonymous crawler directives.
 *
 * @param string $url Public resource.
 * @param string $type Expected content type.
 */
function crawler_evidence( string $url, string $type ): array {
	$response = crawler_response( $url, 'text/html' === $type ? 524288 : 4096 );
	$unknown  = array( 'result' => 'unverified' );
	if ( ! $response || ! str_starts_with( strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) ), $type ) ) {
		return $unknown;
	}
	$headers  = (array) wp_remote_retrieve_header( $response, 'x-robots-tag' );
	$general  = array();
	$specific = false;
	foreach ( $headers as $header ) {
		if ( str_contains( $header, ':' ) ) {
			$specific = true;
		} elseif ( '' !== $header ) {
			$general[] = $header;
		}
	}
	$tags   = array();
	$counts = array();
	if ( 'text/html' === $type ) {
		$body = wp_remote_retrieve_body( $response );
		$end  = stripos( $body, '</head>' );
		if ( false === $end ) {
			return $unknown;
		}
		$html = new \WP_HTML_Tag_Processor( substr( $body, 0, $end ) );
		while ( $html->next_tag() ) {
			$tag = $html->get_tag();
			if ( 'META' === $tag ) {
				$key = strtolower( (string) ( $html->get_attribute( 'property' ) ?? $html->get_attribute( 'name' ) ) );
			} elseif ( 'LINK' === $tag && 'canonical' === strtolower( (string) $html->get_attribute( 'rel' ) ) ) {
				$key = 'canonical';
			} elseif ( 'SCRIPT' === $tag && 'application/ld+json' === strtolower( (string) $html->get_attribute( 'type' ) ) ) {
				$key = 'json_ld';
			} else {
				continue;
			}
			if ( in_array( $key, array( 'description', 'canonical', 'robots', 'og:title', 'og:description', 'twitter:title', 'twitter:description', 'json_ld' ), true ) ) {
				$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
			}
			if ( 'META' !== $tag ) {
				continue;
			}
			$name = strtolower( (string) $html->get_attribute( 'name' ) );
			if ( 'robots' === $name ) {
				$tags[] = (string) $html->get_attribute( 'content' );
			} elseif ( in_array( $name, array( 'googlebot', 'bingbot' ), true ) ) {
					$specific = true;
			}
		}
	} elseif ( 'application/pdf' === $type && ! str_starts_with( wp_remote_retrieve_body( $response ), '%PDF-' ) ) {
		return $unknown;
	}
	$tokens = preg_split( '/[\s,]+/', strtolower( implode( ',', array_merge( $tags, $general ) ) ) );
	if ( in_array( 'none', $tokens, true ) ) {
		$tokens[] = 'noindex';
		$tokens[] = 'nofollow';
	}
	$flags    = array_values( array_intersect( ROBOT_FLAGS, $tokens ) );
	$conflict = count( $tags ) > 1 || ( in_array( 'index', $tokens, true ) && in_array( 'noindex', $flags, true ) ) || ( in_array( 'follow', $tokens, true ) && in_array( 'nofollow', $flags, true ) );
	return array(
		'result'                    => $conflict ? 'inconsistent' : ( $flags ? 'observed' : 'missing' ),
		'directives'                => $flags,
		'general_header'            => (bool) $general,
		'specific_or_complex_rules' => $specific,
		'meta_count'                => count( $tags ),
		'metadata_counts'           => $counts,
		'duplicate_metadata'        => array_keys( array_filter( array_diff_key( $counts, array( 'json_ld' => true ) ), static fn( $n ) => $n > 1 ) ),
	);
}

/**
 * Check a bounded sitemap tree and flag incomplete coverage.
 *
 * @param string $url Public resource.
 * @param string $provider SEO integration.
 */
function sitemap_exposure( string $url, string $provider ): string {
	$root     = trailingslashit( Connector\bound_site() );
	$queue    = array( $root . ( 'rank-math' === $provider ? 'sitemap_index.xml' : 'sitemap.xml' ) );
	$complete = true;
	for ( $i = 0; $i < 4 && $queue; ++$i ) {
		$map = crawler_response( array_shift( $queue ), 1048576 );
		$xml = $map ? wp_remote_retrieve_body( $map ) : '';
		if ( ! $xml || ! class_exists( \DOMDocument::class ) || false !== stripos( $xml, '<!DOCTYPE' ) || str_contains( $xml, "\0" ) ) {
			return 'unverified';
		}
		$doc = new \DOMDocument();
		if ( ! $doc->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
			return 'unverified';
		}
		$root_name = ( new \DOMXPath( $doc ) )->evaluate( 'local-name(/*)' );
		if ( ! in_array( $root_name, array( 'urlset', 'sitemapindex' ), true ) ) {
			return 'unverified';
		}
		$index   = 'sitemapindex' === $root_name;
		$entries = $doc->getElementsByTagNameNS( '*', $index ? 'sitemap' : 'url' );
		if ( ! $entries->length ) {
			$complete = false;
		}
		foreach ( $entries as $entry ) {
			$loc = trim( $entry->getElementsByTagNameNS( '*', 'loc' )->item( 0 )->textContent ?? '' );
			if ( ! $loc ) {
				$complete = false;
			} elseif ( ! $index && $loc === $url ) {
				return 'listed';
			} elseif ( $index ) {
				if ( 0 === $i && str_starts_with( $loc, $root ) && preg_match( '/^[a-z0-9_-]+\.xml$/iD', substr( $loc, strlen( $root ) ) ) && count( $queue ) < 3 ) {
							$queue[] = $loc;
				} else {
						$complete = false;
				}
			}
		}
	}
	return $complete && ! $queue ? 'absent' : 'unverified';
}

/**
 * Compare stored and publicly observed restrictions.
 *
 * @param array $input Site-bound inspection request.
 */
function crawler_audit( $input ): array|\WP_Error {
	$checked = check_input( $input, array( 'site_url', 'kind', 'id', 'integration', 'page' ) );
	if ( is_wp_error( $checked ) || true !== I\base_permission() ) {
		return error( 'audit', 'Use an administrator on the bound site.', 403 );
	}
	$id   = $input['id'] ?? 0;
	$kind = $input['kind'] ?? '';
	$page = $input['page'] ?? 1;
	if ( ! is_int( $id ) || $id < 1 || ! is_int( $page ) || $page < 1 || $page > 100 || ( 1 !== $page && 'category' !== $kind ) ) {
		return error( 'audit', 'Choose an item and valid category page.' );
	}
	if ( 'media' === $kind ) {
		if ( 'attachment' !== get_post_type( $id ) || 'application/pdf' !== get_post_mime_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return error( 'audit', 'Choose an accessible PDF attachment.', 403 );
		}
		$url    = wp_get_attachment_url( $id );
		$images = array();
		$meta   = wp_get_attachment_metadata( $id );
		foreach ( array_slice( array_keys( $meta['sizes'] ?? array() ), 0, 12 ) as $size ) {
			$src = wp_get_attachment_image_src( $id, $size );
			if ( $src && $url !== $src[0] ) {
				$images[ $size ] = crawler_evidence( $src[0], 'image/' );
			}
		}
		return array(
			'id'               => $id,
			'pdf'              => crawler_evidence( (string) $url, 'application/pdf' ),
			'previews'         => $images,
			'unverified_sizes' => array_values( array_diff( array_keys( $meta['sizes'] ?? array() ), array_keys( $images ) ) ),
		);
	}
	$provider = $input['integration'] ?? '';
	if ( ! in_array( $provider, array( 'seo-framework', 'rank-math' ), true ) || ! in_array( $kind, array( 'post', 'category' ), true ) ) {
		return error( 'audit', 'Choose the enabled SEO integration and post or category.' );
	}
	$item = I\read( compact( 'id', 'kind', 'provider' ) + array( 'section' => '' ) );
	if ( is_wp_error( $item ) ) {
		return $item;
	}
	$saved = array_intersect_key( $item['data'], array_flip( array_merge( ROBOT_FLAGS, array( 'robots', 'inherited', 'effective', 'effective_paged', 'inherits' ) ) ) );
	$out   = array(
		'kind'            => $kind,
		'id'              => $id,
		'page'            => $page,
		'provider_values' => $saved,
		'sitemap'         => 'unverified',
		'response'        => array( 'result' => 'unverified' ),
	);
	if ( 'post' === $kind ) {
		$post              = get_post( $id );
		$out['status']     = $post->post_status;
		$out['categories'] = wp_get_post_categories( $id );
		if ( 'publish' !== $post->post_status || '' !== $post->post_password || ! is_post_publicly_viewable( $post ) ) {
			return $out;
		}
		$url = get_permalink( $id );
	} else {
		$url = get_category_link( $id );
		if ( $page > 1 && $url ) {
			global $wp_rewrite;
			$url = str_contains( $url, '?' ) ? add_query_arg( 'paged', $page, $url ) : user_trailingslashit( trailingslashit( $url ) . $wp_rewrite->pagination_base . '/' . $page, 'paged' );
		}
	}
	if ( ! $url ) {
		return $out;
	}
	$out['response'] = crawler_evidence( $url, 'text/html' );
	$out['sitemap']  = sitemap_exposure( $url, $provider );
	$flags           = $out['response']['directives'] ?? null;
	if ( null !== $flags ) {
		$expected                     = $saved[ $page > 1 ? 'effective_paged' : 'effective' ] ?? $saved['robots'] ?? array_keys( array_filter( $saved, static fn( $v ) => true === $v || 1 === $v ) );
		$out['missing_expected']      = array_values( array_diff( array_intersect( ROBOT_FLAGS, (array) $expected ), $flags ) );
		$out['restricted_in_sitemap'] = 'listed' === $out['sitemap'] && in_array( 'noindex', $flags, true );
	}
	return $out;
}
