<?php
/**
 * Exact public cache selection for WP Rocket 3.24. Never recurse into a URL.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\CacheVariants;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\PageCache;
use ChurchWebsiteConnector\UsedCss;

defined( 'ABSPATH' ) || exit;

/** Return a scope refusal before any destructive work. */
function ambiguous(): \WP_Error {
	return UsedCss\error( 'shared_cache_path', 'WP Rocket cannot isolate the requested page. Nothing was cleared.', 409 );
}

/** Distinguish infrastructure failures from a scope refusal. */
function unavailable(): \WP_Error {
	return UsedCss\error( 'cache_unavailable', 'The cache services or stored records could not be checked safely. Check the website before retrying.', 503 );
}

/**
 * Require the published canonical WordPress address for plain permalinks.
 *
 * @param string   $url         Exact public address.
 * @param int|null $expected_id Selected post or page for a Used CSS clear.
 * @return string|\WP_Error
 */
function target_key( string $url, ?int $expected_id ): string|\WP_Error {
	$parts = wp_parse_url( $url );
	$base  = untrailingslashit( explode( '?', $url, 2 )[0] );
	if ( ! isset( $parts['query'] ) ) {
		return '' === (string) get_option( 'permalink_structure' ) && Connector\bound_site() === $base ? ambiguous() : '';
	}
	if ( Connector\bound_site() !== $base || ! preg_match( '/\A(p|page_id)=([1-9][0-9]*)\z/', $parts['query'], $match ) ) {
		return ambiguous();
	}
	$id   = (int) $match[2];
	$post = get_post( $id );
	if ( (string) $id !== $match[2] || ( null !== $expected_id && $id !== $expected_id ) || ! $post
		|| ( 'p' === $match[1] ? 'post' : 'page' ) !== $post->post_type || 'publish' !== $post->post_status
		|| '' !== $post->post_password || get_permalink( $id ) !== $url ) {
		return ambiguous();
	}
	return $parts['query'];
}

/**
 * Classify a writer query. A different WordPress resource is outside the plan.
 * Reject malformed and conflicting identifiers before touching any rows or files.
 *
 * @param string $query Encoded query without the separator.
 * @param string $key   Required plain permalink selector, or empty for a pretty path.
 * @return bool|\WP_Error
 */
function matches( string $query, string $key ): bool|\WP_Error {
	global $wp;
	$selector = '';
	$seen     = array();
	$routing  = array_merge(
		array( 'name', 'pagename', 'attachment_id', 'attachment', 'post_type', 'preview', 'rest_route', 's', 'feed', 'paged', 'page', 'author', 'cat', 'tag', 'taxonomy', 'term' ),
		$wp->public_query_vars ?? array(),
		$wp->private_query_vars ?? array()
	);
	foreach ( explode( '&', $query ) as $pair ) {
		if ( ! preg_match( '/\A([a-zA-Z0-9_-]+)=((?:[a-zA-Z0-9_.~+-]|%[a-fA-F0-9]{2})*)\z/', $pair, $m )
			|| preg_match( '/[\x00-\x1f\x7f]/', rawurldecode( $m[2] ) ) ) {
			return ambiguous();
		}
		$name = $m[1];
		if ( isset( $seen[ $name ] ) ) {
			return ambiguous();
		}
		$seen[ $name ] = true;
		if ( in_array( $name, array( 'p', 'page_id' ), true ) ) {
			if ( '' !== $selector || ! preg_match( '/\A[1-9][0-9]*\z/', $m[2] ) ) {
				return ambiguous();
			}
			$selector = $pair;
		} elseif ( in_array( $name, $routing, true ) ) {
			return false;
		}
	}
	return $selector === $key;
}

/**
 * Exclude links and aliases at every level of a public cache path.
 *
 * @param string $dir Absolute directory.
 * @return bool
 */
function directory_ok( string $dir ): bool {
	return is_dir( $dir ) && ! is_link( $dir ) && wp_normalize_path( (string) realpath( $dir ) ) === $dir;
}

/**
 * Collect only public cache writer filenames directly inside this directory.
 *
 * @param string $dir   Selected path.
 * @param array  $files Planned files.
 * @return true|\WP_Error
 */
function files_in( string $dir, array &$files ): true|\WP_Error {
	if ( ! directory_ok( $dir ) ) {
		return UsedCss\error( 'cache_directory', 'The public cache directory cannot be isolated.', 409 );
	}
	foreach ( new \FilesystemIterator( $dir ) as $entry ) {
		if ( ! preg_match( '/\A(?:index(?:-[-a-zA-Z0-9_]*)?\.html(?:_gzip)?|\.mobile-active|\.no-webp)\z/', $entry->getFilename() ) ) {
			continue;
		}
		if ( $entry->isLink() || ! $entry->isFile() ) {
			return UsedCss\error( 'cache_directory', 'Unexpected page cache entry.', 409 );
		}
		$files[] = $entry->getPathname();
	}
	return true;
}

/**
 * Locate cached copies for both slash conventions without descending into children.
 *
 * @param string $base Canonical URL without query or trailing slash.
 * @param string $key  Plain permalink selector or empty.
 * @param array  $urls Exact public addresses found.
 * @return array|\WP_Error
 */
function disk( string $base, string $key, array &$urls ): array|\WP_Error {
	$root = defined( 'WP_ROCKET_CACHE_PATH' ) ? realpath( WP_ROCKET_CACHE_PATH ) : false;
	if ( ! $root || ! is_dir( $root ) || dirname( $root ) === $root || ! function_exists( 'rocket_direct_filesystem' ) ) {
		return unavailable();
	}
	$root   = wp_normalize_path( $root );
	$host   = rawurlencode( trim( strtolower( wp_parse_url( $base, PHP_URL_HOST ) ), '.' ) );
	$bucket = apply_filters( 'rocket_url_no_dots', false ) ? str_replace( '.', '_', $host ) : $host;
	$path   = wp_parse_url( $base, PHP_URL_PATH ) ?? '';
	$path   = preg_replace_callback( '/%[0-9A-F]{2}/', static fn( $m ) => strtolower( $m[0] ), utf8_uri_encode( $path ) );
	$dir    = $root . '/' . $bucket . $path;
	$files  = array();
	if ( '' === $key && ( file_exists( $dir ) || is_link( $dir ) ) ) {
		$valid = files_in( $dir, $files );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
	}
	// The writer stores /news/?x=1 in news/#x=1 and /news?x=1 in news#x=1.
	$paths = array( array( $dir, '#', $base . '/?' ) );
	if ( '' !== $path ) {
		$paths[] = array( dirname( $dir ), basename( $dir ) . '#', $base . '?' );
	}
	foreach ( $paths as list( $parent, $prefix, $url ) ) {
		if ( ! file_exists( $parent ) && ! is_link( $parent ) ) {
			continue;
		}
		if ( ! directory_ok( $parent ) ) {
			return UsedCss\error( 'cache_directory', 'The cache path cannot be isolated.', 409 );
		}
		foreach ( new \FilesystemIterator( $parent ) as $entry ) {
			$name = $entry->getFilename();
			if ( ! str_starts_with( $name, $prefix ) ) {
				continue;
			}
			$query = substr( $name, strlen( $prefix ) );
			$match = matches( $query, $key );
			if ( is_wp_error( $match ) ) {
				return $match;
			}
			if ( ! $match ) {
				continue;
			}
			$valid = files_in( wp_normalize_path( $entry->getPathname() ), $files );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$urls[ $url . $query ] = true;
			if ( count( $urls ) > 100 ) {
				return unavailable();
			}
		}
	}
	return $files;
}

/**
 * Find desktop/mobile records, including variants with no HTML left on disk.
 * Only read the bound installation's table. All writes use the vendor controller.
 *
 * @param object $query Native Used CSS query service.
 * @param string $base  Exact URL without query or trailing slash.
 * @param string $key   Plain permalink selector or empty.
 * @return array|\WP_Error
 */
function css_urls( object $query, string $base, string $key ): array|\WP_Error {
	global $wpdb;
	if ( ! is_callable( array( $query, 'query' ) ) ) {
		return unavailable();
	}
	$args = array(
		'fields'            => 'url',
		'number'            => 201,
		'no_found_rows'     => true,
		'update_meta_cache' => false,
		'search_columns'    => array( 'url' ),
	);
	$rows = array();
	// Pass false to bypass the vendor query cache, including during verification.
	foreach ( array( array( 'url' => $base ), array( 'search' => $base . '?' ), array( 'search' => $base . '/?' ) ) as $condition ) {
		$found = $query->query( $condition + $args, false );
		if ( $wpdb->last_error || ! is_array( $found ) || count( $found ) > 200 ) {
			return unavailable();
		}
		$rows = array_merge( $rows, array_values( $found ) );
	}
	$urls = array();
	foreach ( $rows as $url ) {
		if ( ! is_string( $url ) || str_ends_with( $url, '/' ) ) {
			return ambiguous();
		}
		$parts = explode( '?', $url, 2 );
		if ( $parts[0] !== $base && $parts[0] !== $base . '/' ) {
			return ambiguous();
		}
		$match = isset( $parts[1] ) ? matches( $parts[1], $key ) : '' === $key;
		if ( is_wp_error( $match ) ) {
			return $match;
		}
		if ( $match ) {
			$urls[ $url ] = ( $urls[ $url ] ?? 0 ) + 1;
		}
	}
	return $urls;
}

/**
 * Check the complete selection, native callbacks and permissions before writing.
 *
 * @param string     $canonical Verified public address.
 * @param int|null   $id        Post or page ID for Used CSS.
 * @param array|null $services  Used CSS dependencies.
 * @return array|\WP_Error
 */
function plan( string $canonical, ?int $id = null, ?array $services = null ): array|\WP_Error {
	$key = target_key( $canonical, $id );
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	if ( ! function_exists( 'get_rocket_option' ) ) {
		return unavailable();
	}
	if ( PageCache\requires_wide_flush() ) {
		return UsedCss\error( 'cache_wider_flush', 'This cache integration requires a wider flush. Nothing was cleared.', 409 );
	}
	$container = apply_filters( 'rocket_container', null );
	$varnish   = PageCache\page_callback( $container, 'varnish', 'purge', apply_filters( 'do_rocket_varnish_http_purge', false ) || get_rocket_option( 'varnish_auto_purge', 0 ) );
	// WP Rocket discards query strings in the preload queue. Never queue home for a plain permalink.
	$preload    = PageCache\page_callback( $container, 'preload_subscriber', null === $services ? 'clean_url' : 'clean_url_after_usedcss_cleared', '' === $key && get_rocket_option( 'manual_preload', 0 ) );
	$cloudflare = PageCache\page_callback( $container, 'cloudflare_subscriber', 'purge_url', (bool) get_rocket_option( 'do_cloudflare', 0 ) );
	$base       = untrailingslashit( explode( '?', $canonical, 2 )[0] );
	$urls       = array( $canonical => true );
	$files      = disk( $base, $key, $urls );
	if ( is_wp_error( $files ) ) {
		return $files;
	}
	$records = array();
	if ( null !== $services ) {
		if ( ! is_callable( array( $services['controller'], 'delete_used_css' ) ) ) {
			return unavailable();
		}
		$records = css_urls( $services['query'], $base, $key );
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		foreach ( array_keys( $records ) as $url ) {
			if ( $url !== $base ) {
				$urls[ $url ] = true;
			}
		}
		if ( count( $urls ) > 100 ) {
			return unavailable();
		}
		// Check actual vendor lookup semantics (including database collation) before deleting anything.
		foreach ( $records + array( untrailingslashit( $canonical ) => 0 ) as $url => $count ) {
			$rows = $services['query']->get_rows_by_url( $url );
			$rows = false === $rows ? array() : $rows;
			if ( ! is_array( $rows ) || count( $rows ) !== $count || ! array_all( $rows, static fn( $row ) => ( $row->url ?? null ) === $url && ! empty( $row->id ) ) ) {
				return ambiguous();
			}
		}
	}
	$urls = array_keys( $urls );
	if ( $varnish ) {
		if ( ! function_exists( 'get_rocket_parse_url' ) ) {
			return unavailable();
		}
		foreach ( $urls as $url ) {
			$parts = get_rocket_parse_url( $url );
			if ( ( $parts['host'] ?? null ) !== wp_parse_url( $url, PHP_URL_HOST )
				|| ( $parts['path'] ?? '' ) !== ( wp_parse_url( $url, PHP_URL_PATH ) ?? '' )
				|| ( $parts['query'] ?? '' ) !== ( wp_parse_url( $url, PHP_URL_QUERY ) ?? '' ) ) {
				return unavailable();
			}
		}
	}
	if ( null === $services ) {
		foreach ( array_slice( $urls, 1 ) as $variant ) {
			if ( true !== PageCache\permission( array( 'url' => $variant ) ) ) {
				return UsedCss\error( 'cache_denied', 'WP Rocket declined a page variant.', 403 );
			}
		}
	}
	return compact( 'base', 'key', 'canonical', 'files', 'urls', 'records', 'varnish', 'cloudflare', 'preload' );
}

/**
 * WP Rocket's Varnish sender normally drops the query. Keep the exact query
 * on this one call and never send its special "?regex" wildcard request.
 *
 * @param callable $purge WP Rocket's Varnish callback.
 * @param string   $url   Selected public URL.
 */
function purge_varnish( callable $purge, string $url ): void {
	$query = wp_parse_url( $url, PHP_URL_QUERY );
	if ( null === $query ) {
		$purge( $url );
		return;
	}
	$path  = wp_parse_url( $url, PHP_URL_PATH ) ?? '/';
	$exact = static function ( $full, $main, $regex ) use ( $query, $path ) {
		if ( '' !== $regex || $full !== $main || wp_parse_url( $main, PHP_URL_PATH ) !== $path ) {
			throw new \RuntimeException( 'Unexpected Varnish URL.' );
		}
		return $main . '?' . $query;
	};
	add_filter( 'rocket_varnish_purge_url', $exact, PHP_INT_MAX, 3 );
	try {
		$purge( $url );
	} finally {
		remove_filter( 'rocket_varnish_purge_url', $exact, PHP_INT_MAX );
	}
}

/**
 * Remove only preflighted files and verify before requesting provider refreshes.
 *
 * @param array      $plan     Validated page selection and services.
 * @param array|null $services Used CSS services when clearing generated CSS.
 * @throws \RuntimeException Incomplete clear or changed target.
 */
function execute( array $plan, ?array $services = null ): void {
	if ( null !== $services ) {
		foreach ( array_keys( $plan['records'] ) as $url ) {
			// clear_url_usedcss() also invokes a recursive, host-prefix purge.
			if ( ! $services['controller']->delete_used_css( $url ) ) {
				throw new \RuntimeException( 'Used CSS removal incomplete.' );
			}
		}
		// A repeated get_rows_by_url() may return the pre-deletion cache.
		if ( array() !== css_urls( $services['query'], $plan['base'], $plan['key'] ) ) {
			throw new \RuntimeException( 'Used CSS verification failed.' );
		}
	}
	if ( ! function_exists( 'rocket_direct_filesystem' ) ) {
		throw new \RuntimeException( 'WP Rocket filesystem unavailable.' );
	}
	$filesystem = rocket_direct_filesystem();
	foreach ( $plan['files'] as $file ) {
		clearstatcache( true, $file );
		if ( ! file_exists( $file ) && ! is_link( $file ) ) {
			continue;
		}
		if ( is_link( $file ) || ! is_file( $file ) || wp_normalize_path( (string) realpath( $file ) ) !== wp_normalize_path( $file ) || ! $filesystem->delete( $file, false, 'f' ) ) {
			throw new \RuntimeException( 'Unexpected cache entry or deletion failure.' );
		}
	}
	clearstatcache( true );
	$check = array();
	if ( array() !== disk( $plan['base'], $plan['key'], $check ) ) {
		throw new \RuntimeException( 'Public page cache verification failed.' );
	}
	if ( $plan['varnish'] ) {
		foreach ( $plan['urls'] as $url ) {
			purge_varnish( $plan['varnish'], $url );
		}
	}
	if ( $plan['cloudflare'] ) {
		$plan['cloudflare']( $plan['urls'] );
	}
	if ( $plan['preload'] ) {
		$plan['preload']( $plan['canonical'] );
	}
}
