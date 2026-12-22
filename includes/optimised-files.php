<?php
/**
 * Review and refresh WP Rocket's site-wide optimised assets.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\OptimisedFiles;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\PageCache;
use ChurchWebsiteConnector\RestTools;
use ChurchWebsiteConnector\ScopedAbilities;
use ChurchWebsiteConnector\UsedCss;

defined( 'ABSPATH' ) || exit;

const LAST     = 'church_connector_optimised_files_last_clear';
const COOLDOWN = 300;
const LIMIT    = 25000;

/** Register only on the verified vendor version through the existing bridge. */
function register(): void {
	ScopedAbilities\register(
		array(
			'preview-optimised-files-clear' => array(
				'Preview site-wide WP Rocket optimised file clearing',
				'Review the exact site, affected caches, shared files and possible preload. Inspect the original and actually linked asset first. This preview expires in five minutes and clears nothing.',
				'preview',
				array(),
			),
			'apply-optimised-files-clear'   => array(
				'Clear WP Rocket optimised files and refresh page cache',
				'Clear site-wide minified CSS, JavaScript, cache-busting and third-party files, then refresh page caches. Confirm only after review and server readiness checks. Use confirm_site=true and authority=standing when existing approval covers a proven faulty optimised copy of a correct source causing a public problem that clearing is likely to fix. Otherwise obtain explicit approval and use authority=explicit. Verify signed-out delivery and a later cache hit separately.',
				'apply_clear',
				array(
					'preview_token' => array( 'type' => 'string' ),
					'confirm_site'  => array( 'type' => 'boolean' ),
					'authority'     => array(
						'type' => 'string',
						'enum' => array( 'standing', 'explicit' ),
					),
				),
			),
		),
		__NAMESPACE__,
		__NAMESPACE__ . '\permission'
	);
}

/** Require native purge permission independently of any Used CSS grant. */
function permission(): true|\WP_Error {
	if ( ! PageCache\available() || ! defined( 'WP_ROCKET_VERSION' ) || PageCache\OPTIMISED_VERSION !== WP_ROCKET_VERSION || ! is_user_logged_in() ) {
		return UsedCss\error( 'optimised_unavailable', 'Check the connected site and supported WP Rocket version.', 403 );
	}
	$checks = array_map( 'current_user_can', array( 'manage_options', 'rocket_manage_options', 'rocket_purge_cache' ) );
	if ( in_array( false, $checks, true ) ) {
		return UsedCss\error( 'optimised_denied', 'An administrator with WP Rocket management and purge permissions must use the verified connection.', 403 );
	}
	return true;
}

/** Refuse an ambiguous cache scope without exposing server paths. */
function unsafe(): \WP_Error {
	return UsedCss\error( 'optimised_scope', 'Cannot isolate the WP Rocket caches on this site. Check cache paths, shared files and vendor configuration.', 409 );
}

/**
 * Require an exclusive single-site installation with standard cache paths.
 * WP Rocket matches host prefixes and also deletes files outside the blog folder.
 *
 * @return array|\WP_Error Directories keyed by the scope displayed to the reviewer.
 */
function roots(): array|\WP_Error {
	$site = Connector\bound_site();
	$host = wp_parse_url( $site, PHP_URL_HOST );
	$base = WP_CONTENT_DIR . '/cache/';
	if ( 'https://' . $host !== $site || 1 !== get_current_blog_id() || is_multisite()
		|| ! defined( 'WP_ROCKET_MINIFY_CACHE_PATH' ) || WP_ROCKET_MINIFY_CACHE_PATH !== $base . 'min/'
		|| ! defined( 'WP_ROCKET_CACHE_BUSTING_PATH' ) || WP_ROCKET_CACHE_BUSTING_PATH !== $base . 'busting/'
		|| ! defined( 'WP_ROCKET_CACHE_PATH' ) || WP_ROCKET_CACHE_PATH !== $base . 'wp-rocket/'
		|| has_filter( 'rocket_clean_domain_urls' ) || has_filter( 'rocket_parse_url' ) || has_filter( 'rocket_url_no_dots' )
		|| ! function_exists( 'get_rocket_i18n_uri' ) || array( $site ) !== array_map( 'untrailingslashit', array_values( get_rocket_i18n_uri() ) ) ) {
		return unsafe();
	}
	$groups = array(
		'min'       => array( '1', '3rd-party' ),
		'busting'   => array( '1' ),
		'wp-rocket' => array( $host ),
	);
	foreach ( $groups as $folder => $allowed ) {
		$path = $base . $folder;
		if ( is_link( $path ) || ( file_exists( $path ) && ( ! is_dir( $path ) || realpath( $path ) !== $path ) ) ) {
			return unsafe();
		}
		if ( ! is_dir( $path ) ) {
			continue;
		}
		foreach ( new \FilesystemIterator( $path ) as $entry ) {
			if ( $entry->isLink() || ! in_array( $entry->getFilename(), $entry->isDir() ? $allowed : array( 'index.html', '.htaccess' ), true ) ) {
				return unsafe();
			}
		}
	}
	return array(
		'minified'      => $base . 'min/1',
		'third_party'   => $base . 'min/3rd-party',
		'cache_busting' => $base . 'busting/1',
		'page_cache'    => $base . 'wp-rocket/' . $host,
	);
}

/**
 * Count actual purge targets without disclosing paths. Include compressed copies
 * and embedded extensions because Rocket's extension match is unanchored.
 * Every scan must observe changes made by the previous purge or another request.
 *
 * @return array|\WP_Error Counts and a digest of the reviewed asset inventory.
 * @phpstan-impure
 */
function inventory(): array|\WP_Error {
	clearstatcache( true );
	$roots = roots();
	if ( is_wp_error( $roots ) ) {
		return $roots;
	}
	$counts = array_fill_keys( array_keys( $roots ), 0 );
	$assets = array();
	$seen   = 0;
	foreach ( $roots as $group => $root ) {
		if ( ! is_dir( $root ) ) {
			continue;
		}
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $iterator as $entry ) {
			if ( ++$seen > LIMIT || $entry->isLink() || ( ! $entry->isDir() && ! $entry->isFile() ) ) {
				return unsafe();
			}
			if ( $entry->isDir() ) {
				if ( 'third_party' === $group || ( preg_match( '/\.(css|js)/', $entry->getFilename() ) && 'page_cache' !== $group ) ) {
					return unsafe();
				}
				continue;
			}
			if ( 'page_cache' !== $group ) {
				if ( 'third_party' !== $group && ! preg_match( '/\.(css|js)/', $entry->getFilename() ) ) {
					continue;
				}
				$assets[ $entry->getPathname() ] = array( $entry->getInode(), $entry->getSize(), $entry->getMTime() );
			}
			++$counts[ $group ];
		}
	}
	ksort( $assets );
	return array(
		'files' => $counts,
		'hash'  => hash( 'sha256', (string) wp_json_encode( $assets ) ),
	);
}

/**
 * Check readiness without changing options or starting preload.
 *
 * @param mixed $input Ability arguments.
 */
function review( mixed $input ): array|\WP_Error {
	$allowed = permission();
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	if ( ! is_array( $input ) || ( $input['site_url'] ?? null ) !== Connector\bound_site() ) {
		return UsedCss\error( 'optimised_site', 'Use the exact bound website address.', 403 );
	}
	$last = RestTools\option_bytes( LAST );
	if ( null !== $last && ( ! is_string( $last ) || ! ctype_digit( $last ) || time() < (int) $last + COOLDOWN ) ) {
		return UsedCss\error( 'optimised_cooldown', 'Check the previous result and wait at least five minutes between optimised file clears.', 429 );
	}
	if ( ! function_exists( 'rocket_clean_minify' ) || ! function_exists( 'rocket_clean_cache_busting' )
		|| ! function_exists( 'rocket_clean_domain' ) || ! function_exists( 'get_rocket_i18n_uri' )
		|| ! function_exists( 'rocket_is_importing' ) || rocket_is_importing() || did_action( 'rocket_after_clean_domain' )
		|| ! function_exists( 'get_rocket_option' ) || PageCache\requires_wide_flush() || get_transient( 'wpr_preload_running' ) ) {
		return UsedCss\error( 'optimised_unavailable', 'Check WP Rocket services, integrations, imports and preload before clearing.', 409 );
	}
	$plan = inventory();
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	$files = $plan['files'];
	if ( ! $files['minified'] && ! $files['cache_busting'] && ! $files['third_party'] ) {
		return UsedCss\error( 'optimised_empty', 'No optimised files found. Check upstream delivery before taking further action.', 409 );
	}
	if ( $files['third_party'] && ! is_dir( WP_CONTENT_DIR . '/cache/min/1' ) ) {
		return unsafe();
	}
	$plan['version'] = defined( 'WP_ROCKET_VERSION' ) ? WP_ROCKET_VERSION : '';
	$plan['last']    = $last;
	$plan['preload'] = (bool) get_rocket_option( 'manual_preload', 0 );
	return $plan;
}

/**
 * Bind a short-lived review to the administrator, site and last reservation.
 *
 * @param array $plan    Reviewed files and preload choice.
 * @param int   $expires Expiry in Unix seconds.
 */
function token( array $plan, int $expires ): string {
	$data = array( __NAMESPACE__, Connector\current_identity(), get_current_user_id(), $plan, $expires );
	return $expires . '.' . hash_hmac( 'sha256', (string) wp_json_encode( $data ), wp_salt( 'auth' ) );
}

/**
 * Show site-wide impact before confirmation.
 *
 * @param mixed $input Exact site address.
 */
function preview( $input ): array|\WP_Error {
	try {
		$plan = review( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$expires = time() + COOLDOWN;
		return array(
			'site_url'      => Connector\bound_site(),
			'wordpress_url' => Connector\current_identity()['wordpress'],
			'wp_rocket'     => $plan['version'],
			'files'         => $plan['files'],
			'preload'       => $plan['preload'],
			'scope'         => 'Whole site, including unrelated CSS, JavaScript, compressed copies, shared third-party files and cached pages. Integrations may purge upstream caches. Rebuilding can increase server load.',
			'preview_token' => token( $plan, $expires ),
			'expires_utc'   => gmdate( 'c', $expires ),
		);
	} catch ( \Throwable ) {
		return unsafe();
	}
}

/**
 * Reserve the clear under the shared lease and invalidate outstanding previews.
 *
 * @param mixed $input Site, preview token and client confirmation.
 */
function apply_clear( $input ): array|\WP_Error {
	$allowed = permission();
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	if ( ! is_array( $input ) || ( $input['site_url'] ?? null ) !== Connector\bound_site() || true !== ( $input['confirm_site'] ?? null )
		|| ! in_array( $input['authority'] ?? null, array( 'standing', 'explicit' ), true ) || ! is_string( $input['preview_token'] ?? null )
		|| ! preg_match( '/\A([0-9]{10})\.[a-f0-9]{64}\z/', $input['preview_token'], $parts )
		|| array_diff( array_keys( $input ), array( 'site_url', 'confirm_site', 'authority', 'preview_token' ) ) ) {
		return UsedCss\error( 'optimised_confirmation', 'Review this site and confirm the authorised scope with the preview token.' );
	}
	$lock = UsedCss\acquire_lock();
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		$plan = review( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$expires = (int) $parts[1];
		if ( time() >= $expires || ! hash_equals( token( $plan, $expires ), $input['preview_token'] ) ) {
			return UsedCss\error( 'optimised_stale', 'The site, files or review changed. Check a fresh preview.', 409 );
		}
		if ( ! owns_clear( $lock, $input['site_url'] ) ) {
			return unsafe();
		}
		$now     = (string) time();
		$claimed = null === $plan['last'] ? RestTools\insert_option_bytes( LAST, $now ) : RestTools\replace_option_bytes( LAST, $plan['last'], $now );
		if ( 1 !== $claimed || RestTools\option_bytes( LAST ) !== $now ) {
			return UsedCss\error( 'optimised_busy', 'Unable to reserve the clear. Check the previous operation.', 409 );
		}
		return purge( $plan, $input, $lock );
	} catch ( \Throwable ) {
		return UsedCss\error( 'optimised_interrupted', 'The clear may be incomplete. Inspect files and public pages before retrying.', 503 );
	} finally {
		UsedCss\release_lock( $lock );
	}
}

/**
 * Check the stored lease and site before each destructive phase.
 * Vendor hooks can change the owner between two calls with identical arguments.
 *
 * @param string $lock Exact lease bytes.
 * @param string $site Confirmed address.
 * @phpstan-impure
 */
function owns_clear( string $lock, string $site ): bool {
	return true === permission() && Connector\bound_site() === $site && RestTools\option_bytes( UsedCss\LOCK ) === $lock
		&& time() < json_decode( $lock, true )['expires'];
}

/**
 * Remove assets before page caches so a preload sees the new source.
 *
 * @param array  $plan  Confirmed scope.
 * @param array  $input Client acknowledgement.
 * @param string $lock  Exact lease bytes.
 */
function purge( array $plan, array $input, string $lock ): array|\WP_Error {
	if ( ! function_exists( 'rocket_clean_minify' ) || ! function_exists( 'rocket_clean_cache_busting' ) || ! function_exists( 'rocket_clean_domain' )
		|| ! owns_clear( $lock, $input['site_url'] ) ) {
		return unsafe();
	}
	rocket_clean_minify();
	if ( ! owns_clear( $lock, $input['site_url'] ) || is_wp_error( inventory() ) ) {
		return UsedCss\error( 'optimised_partial', 'The scope changed during minification cleanup. Inspect the remaining caches.', 503 );
	}
	rocket_clean_cache_busting();
	$remaining = inventory();
	if ( is_wp_error( $remaining ) || ! owns_clear( $lock, $input['site_url'] ) ) {
		return UsedCss\error( 'optimised_partial', 'Asset removal could not be verified. Check the site before refreshing pages.', 503 );
	}
	$domain = rocket_clean_domain();
	$after  = inventory();
	if ( true !== $domain || is_wp_error( $after ) || array_sum( $after['files'] ) || array_sum( $remaining['files'] ) !== $remaining['files']['page_cache'] ) {
		return UsedCss\error( 'optimised_partial', 'Some files remain or were regenerated during clearing. Check assets, page cache and preload before another action.', 503 );
	}
	return array(
		'site_url'      => $input['site_url'],
		'authority'     => $input['authority'],
		'files_before'  => $plan['files'],
		'local_files'   => 'verified_absent',
		'page_refresh'  => 'requested',
		'regeneration'  => 'not_verified',
		'public_result' => 'not_verified',
	);
}
