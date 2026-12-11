<?php
/** Clear the page cache for one address on the bound site through GeneratePress MCP. */
declare(strict_types=1);

namespace ChurchWebsiteConnector\PageCache;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\UsedCss;

defined( 'ABSPATH' ) || exit;

function available(): bool {
	return Connector\feature_enabled( 'generatepress_bridge' ) && Connector\GeneratePressBridge\environment_ready()
		&& defined( 'WP_ROCKET_VERSION' ) && version_compare( WP_ROCKET_VERSION, '3.24', '>=' ) && version_compare( WP_ROCKET_VERSION, '3.25', '<' );
}

function permission( $input ) {
	if ( ! available() || ! is_user_logged_in() || ! current_user_can( 'rocket_manage_options' ) ) {
		return new \WP_Error( 'church_connector_cache_denied', __( 'This account needs WP Rocket cache permission on the connected website.', 'church-website-connector' ), array( 'status' => 403 ) );
	}
	$native = wp_get_abilities()['wp-rocket/clear-url-cache'] ?? null;
	if ( ! $native ) {
		return false;
	}
	$url      = $input['url'] ?? '';
	$prepared = $native->prepare_input( array( 'url' => $url ) );
	if ( is_wp_error( $prepared ) ) {
		return $prepared;
	}
	// Check permission for the same URL that clear() will purge.
	if ( ! is_array( $prepared ) || ( $prepared['url'] ?? null ) !== $url ) {
		return false;
	}
	return $native->check_permissions( $prepared );
}

/**
 * Remove WP Rocket 3.24's public page files from one exact host and directory.
 *
 * The cache writer lowercases percent escapes and stores query variants in
 * separate directories. Its general purge also traverses those directories.
 *
 * @param string $host Validated hostname from the bound site.
 * @param string $path Validated public URL path.
 * @return true|\WP_Error
 */
function clear_public_files( string $host, string $path ) {
	if ( ! defined( 'WP_ROCKET_CACHE_PATH' ) || ! function_exists( 'rocket_direct_filesystem' ) ) {
		return new \WP_Error( 'church_connector_cache_unavailable', __( 'WP Rocket’s public page cache is unavailable.', 'church-website-connector' ), array( 'status' => 503 ) );
	}
	$root = realpath( WP_ROCKET_CACHE_PATH );
	if ( ! $root || ! is_dir( $root ) || dirname( $root ) === $root ) {
		return new \WP_Error( 'church_connector_cache_unavailable', __( 'WP Rocket’s cache directory is unavailable.', 'church-website-connector' ), array( 'status' => 503 ) );
	}
	$host   = rawurlencode( trim( strtolower( $host ), '.' ) );
	$bucket = apply_filters( 'rocket_url_no_dots', false ) ? str_replace( '.', '_', $host ) : $host;
	$path   = preg_replace_callback( '/%[0-9A-F]{2}/', static fn( $matches ) => strtolower( $matches[0] ), utf8_uri_encode( $path ) );
	$dir    = wp_normalize_path( $root ) . '/' . $bucket . untrailingslashit( $path );
	if ( ! file_exists( $dir ) && ! is_link( $dir ) ) {
		return true;
	}
	$resolved = realpath( $dir );
	if ( false === $resolved || wp_normalize_path( $resolved ) !== $dir || ! is_dir( $dir ) ) {
		return new \WP_Error( 'church_connector_cache_directory', __( 'The page cache directory cannot be isolated on this website.', 'church-website-connector' ), array( 'status' => 409 ) );
	}

	$filesystem = rocket_direct_filesystem();
	foreach ( new \FilesystemIterator( $dir ) as $file ) {
		$name = $file->getFilename();
		if ( ! preg_match( '/\A(?:index(?:-[-a-zA-Z0-9_]*)?\.html(?:_gzip)?|\.mobile-active|\.no-webp)\z/', $name ) ) {
			continue;
		}
		if ( $file->isLink() || ! $file->isFile() ) {
			return new \WP_Error( 'church_connector_cache_directory', __( 'A page cache entry is not a regular file. Check the page cache directory.', 'church-website-connector' ), array( 'status' => 409 ) );
		}
		if ( ! $filesystem->delete( $file->getPathname(), false, 'f' ) && file_exists( $file->getPathname() ) ) {
			return new \WP_Error( 'church_connector_cache_incomplete', __( 'A page cache file could not be cleared. Check the page before retrying.', 'church-website-connector' ), array( 'status' => 503 ) );
		}
	}
	return true;
}

/**
 * Resolve an enabled WP Rocket service before clearing any cache files.
 *
 * @param object|null $container WP Rocket service container.
 * @param string      $service   Vendor service ID.
 * @param string      $method    Single-page method.
 * @param bool        $enabled   Whether the integration is active.
 * @return callable|null
 * @throws \UnexpectedValueException When an enabled service is unavailable.
 */
function page_callback( $container, string $service, string $method, bool $enabled ): ?callable {
	if ( ! $enabled ) {
		return null;
	}
	$callback = array( $container?->get( $service ), $method );
	if ( ! is_callable( $callback ) ) {
		throw new \UnexpectedValueException( 'WP Rocket page cache service unavailable.' );
	}
	return $callback;
}

function clear( $input ) {
	$allowed = permission( $input );
	if ( true !== $allowed ) {
		return is_wp_error( $allowed ) ? $allowed : new \WP_Error( 'church_connector_cache_denied', __( 'WP Rocket declined this cache operation.', 'church-website-connector' ), array( 'status' => 403 ) );
	}
	$site       = Connector\bound_site();
	$input_site = $input['site_url'] ?? null;
	$url        = $input['url'] ?? null;
	$parts      = is_string( $url ) ? wp_parse_url( $url ) : false;
	$path       = is_array( $parts ) ? ( $parts['path'] ?? '/' ) : '';
	if ( $input_site !== $site || ! $parts || ( $site !== $url && ! str_starts_with( $url, $site . '/' ) )
		|| str_contains( $path, '//' ) || array_diff( array_keys( $parts ), array( 'scheme', 'host', 'path' ) ) || ! UsedCss\canonical_path_allowed( $path )
		|| preg_match( '~%(?:2f|5c|25)|%(?![0-9a-f]{2})~i', $path ) || preg_match( '~[%*?#\\\\\x00-\x1f\x7f]~', rawurldecode( $path ) )
		|| str_starts_with( trailingslashit( $url ), admin_url() ) || wp_login_url() === $url ) {
		return new \WP_Error( 'church_connector_cache_url', __( 'Choose one public page address on the verified website.', 'church-website-connector' ), array( 'status' => 400 ) );
	}
	if ( '' === (string) get_option( 'permalink_structure' ) && untrailingslashit( $url ) === $site ) {
		return new \WP_Error( 'church_connector_shared_cache_path', __( 'This address shares a cache location with other query URLs.', 'church-website-connector' ), array( 'status' => 409 ) );
	}
	try {
		if ( ! function_exists( 'get_rocket_option' ) ) {
			return new \WP_Error( 'church_connector_cache_unavailable', __( 'WP Rocket’s cache settings are unavailable.', 'church-website-connector' ), array( 'status' => 503 ) );
		}
		if ( get_rocket_option( 'sucury_waf_cache_sync', 0 ) || ( is_callable( array( '\WPaaS\Plugin', 'vip' ) ) && \WPaaS\Plugin::vip() ) ) {
			return new \WP_Error( 'church_connector_cache_wider_flush', __( 'This website’s cache integration requires a wider flush. No page cache was cleared.', 'church-website-connector' ), array( 'status' => 409 ) );
		}
		// Resolve enabled services before touching disk. General purge hooks can flush an entire site.
		$container  = apply_filters( 'rocket_container', null );
		$varnish    = page_callback( $container, 'varnish', 'purge', apply_filters( 'do_rocket_varnish_http_purge', false ) || get_rocket_option( 'varnish_auto_purge', 0 ) );
		$preload    = page_callback( $container, 'preload_subscriber', 'clean_url', (bool) get_rocket_option( 'manual_preload', 0 ) );
		$cloudflare = page_callback( $container, 'cloudflare_subscriber', 'purge_url', (bool) get_rocket_option( 'do_cloudflare', 0 ) );

		$result = clear_public_files( $parts['host'], $path );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $varnish ) {
			$varnish( $url );
		}
		if ( $cloudflare ) {
			$cloudflare( array( $url ) );
		}
		if ( $preload ) {
			$preload( $url );
		}
	} catch ( \Throwable $error ) {
		return new \WP_Error( 'church_connector_cache_incomplete', __( 'The page purge was interrupted. Check the named page before retrying.', 'church-website-connector' ), array( 'status' => 503 ) );
	}
	return array(
		'site_url' => $site,
		'url'      => $url,
		'status'   => 'clear_requested',
	);
}

function register(): void {
	if ( ! available() || ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	wp_register_ability(
		'church-connector/clear-page-cache',
		array(
			'label'               => __( 'Clear one page cache', 'church-website-connector' ),
			'description'         => __( 'Clear WP Rocket’s public page files for one URL on this verified site. Logged-in caches and separately cached query URLs are preserved. Use an existing website-project standing authorisation when it covers the task. Check the page after clearing. Preload and regeneration run separately.', 'church-website-connector' ),
			'category'            => 'church-connector',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'site_url' => array( 'type' => 'string' ),
					'url'      => array( 'type' => 'string' ),
				),
				'required'             => array( 'site_url', 'url' ),
				'additionalProperties' => false,
			),
			'permission_callback' => __NAMESPACE__ . '\permission',
			'execute_callback'    => __NAMESPACE__ . '\clear',
			'meta'                => array(
				'show_in_rest' => false,
				'mcp'          => array( 'public' => true ),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\register' );
