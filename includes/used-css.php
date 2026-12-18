<?php
/**
 * Manage Used CSS grants, cooldowns and cache clearing through the supported WP Rocket interfaces.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\UsedCss;

use ChurchWebsiteConnector\AdminRequest;
use ChurchWebsiteConnector\CacheVariants;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/admin-request.php';

function site(): string {
	return \ChurchWebsiteConnector\bound_site();
}

const CAP        = 'church_connector_clear_used_css';
const LOG        = 'church_connector_used_css_log';
const LOCK       = 'church_connector_used_css_lock';
const LAST       = 'church_connector_used_css_last_clear';
const GRANTEE    = 'church_connector_used_css_grantee';
const GRANT_LOCK = 'church_connector_used_css_grant_lock';
const COOLDOWN   = 60;

function error( string $code, string $message, int $status = 400 ): \WP_Error {
	return new \WP_Error( 'church_connector_' . $code, $message, array( 'status' => $status ) );
}

/**
 * Require both the direct clearing grant and the native WordPress and WP Rocket capabilities.
 *
 * @param mixed $input Optional ability argument. Authority comes from the current account.
 * @return true|\WP_Error Access decision for the current request.
 */
function permission( $input = null ): true|\WP_Error {
	if ( ! is_user_logged_in() || ! current_user_can( CAP ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'rocket_remove_unused_css' ) ) {
		return error( 'forbidden', 'This account is not authorised to clear Church Website Used CSS.', 403 );
	}
	return true;
}

function environment() {
	if ( ! \ChurchWebsiteConnector\is_bound() ) {
		return error( 'wrong_site', 'Enable the connection helpers for this exact website in Settings → ChurchWeb Connector.', 403 );
	}
	if ( ! \ChurchWebsiteConnector\feature_enabled( 'used_css' ) ) {
		return error( 'disabled', 'Used CSS clearing is switched off in Settings → ChurchWeb Connector.', 503 );
	}
	if ( \ChurchWebsiteConnector\legacy_used_css() ) {
		return error( 'legacy_helper', 'An earlier Used CSS helper is active. Keep an administrator session open, deactivate that helper, then save ChurchWeb Connector settings.', 503 );
	}
	if ( ! defined( 'WP_ROCKET_VERSION' ) || version_compare( WP_ROCKET_VERSION, '3.24', '<' ) || version_compare( WP_ROCKET_VERSION, '3.25', '>=' ) ) {
		return error( 'unsupported_version', 'This release requires WP Rocket 3.24.x. Recheck compatibility after a major/minor update.', 503 );
	}
	if ( ! function_exists( 'get_rocket_option' ) || ! get_rocket_option( 'remove_unused_css', 0 ) ) {
		return error( 'disabled', 'WP Rocket Remove Unused CSS is not enabled.', 503 );
	}
	if ( ! function_exists( 'rocket_clean_domain' ) ) {
		return error( 'unavailable', 'The WP Rocket cache functions are unavailable.', 503 );
	}
	try {
		$container = apply_filters( 'rocket_container', null );
		if ( ! is_object( $container ) || ! is_callable( array( $container, 'get' ) ) ) {
			return error( 'unavailable', 'The WP Rocket service container is unavailable.', 503 );
		}
		$services = array(
			'subscriber' => $container->get( 'rucss_admin_subscriber' ),
			'controller' => $container->get( 'rucss_used_css_controller' ),
			'query'      => $container->get( 'rucss_used_css_query' ),
		);
		foreach ( array( array( 'subscriber', 'truncate' ), array( 'controller', 'clear_url_usedcss' ), array( 'query', 'get_rows_by_url' ), array( 'query', 'get_completed_count' ) ) as $required ) {
			if ( ! is_callable( array( $services[ $required[0] ], $required[1] ) ) ) {
				return error( 'unavailable', 'A verified WP Rocket Used CSS interface is unavailable.', 503 );
			}
		}
		return $services;
	} catch ( \Throwable $e ) {
		return error( 'unavailable', 'The WP Rocket Used CSS services could not be loaded.', 503 );
	}
}

/** Read the single physical capabilities row. WordPress normally stores one per user and site. */
function direct_capabilities( \WP_User $user ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT umeta_id, meta_value FROM %i WHERE user_id = %d AND meta_key = %s LIMIT 2', $wpdb->usermeta, $user->ID, $user->cap_key ) );
	if ( $wpdb->last_error || ! is_array( $rows ) || count( $rows ) > 1 ) {
		return error( 'grant_storage', 'The account permissions could not be read unambiguously. Review the account and try again.', 500 );
	}
	if ( ! $rows ) {
		return null;
	}
	$row       = $rows[0];
	$row->caps = maybe_unserialize( $row->meta_value );
	return is_array( $row->caps ) ? $row : error( 'grant_storage', 'WordPress has no usable capability list for this account.', 500 );
}

/** Merge one direct permission using the exact stored bytes, including on case-insensitive databases. */
function change_direct_capability( \WP_User $user, bool $grant ): true|\WP_Error {
	global $wpdb;
	$failure = error( 'grant_storage', 'WordPress could not save the Used CSS permission change. Review the account and try again.', 500 );
	try {
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			wp_cache_delete( $user->ID, 'user_meta' );
			$user->for_site();
			$row = direct_capabilities( $user );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			// The permission check and the conditional write must see the same account state.
			if ( null !== $row && $user->caps !== $row->caps ) {
				continue;
			}
			if ( $grant && ( ! $user->has_cap( 'manage_options' ) || ! $user->has_cap( 'rocket_remove_unused_css' ) ) ) {
				return error( 'forbidden', 'The account no longer has permission to activate Used CSS clearing.', 403 );
			}
			if ( null === $row ) {
				return $grant ? $failure : true;
			}
			if ( ! empty( $row->caps[ CAP ] ) === $grant || ( $grant && $user->has_cap( CAP ) ) ) {
				return true;
			}
			$next = $row->caps;
			if ( $grant ) {
				$next[ CAP ] = true;
			} else {
				unset( $next[ CAP ] );
			}
			if ( sanitize_meta( $user->cap_key, $next, 'user', get_object_subtype( 'user', $user->ID ) ) !== $next ) {
				return $failure;
			}
			// Preserve the native user-metadata veto and notifications for this conditional write.
			$check = apply_filters( 'update_user_metadata', null, $user->ID, $user->cap_key, $next, $row->caps );
			if ( null === $check ) {
				do_action( 'update_user_meta', (int) $row->umeta_id, $user->ID, $user->cap_key, $next );
				$written = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET meta_value = %s WHERE umeta_id = %d AND user_id = %d AND meta_key = %s AND HEX(meta_value) = %s',
						$wpdb->usermeta,
						maybe_serialize( $next ),
						$row->umeta_id,
						$user->ID,
						$user->cap_key,
						strtoupper( bin2hex( $row->meta_value ) )
					)
				);
				if ( false === $written ) {
					return $failure;
				}
				if ( 0 === $written ) {
					continue;
				}
				wp_cache_delete( $user->ID, 'user_meta' );
				do_action( 'updated_user_meta', (int) $row->umeta_id, $user->ID, $user->cap_key, $next );
			} elseif ( ! $check ) {
				return $failure;
			}
			$saved = direct_capabilities( $user );
			return ! is_wp_error( $saved ) && ! empty( $saved->caps[ CAP ] ) === $grant ? true : $failure;
		}
		return $failure;
	} finally {
		wp_cache_delete( $user->ID, 'user_meta' );
		$user->for_site();
	}
}

function activate(): true|\WP_Error {
	$ready = environment();
	if ( is_wp_error( $ready ) ) {
		return $ready;
	}
	if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'rocket_remove_unused_css' ) ) {
		return error( 'forbidden', 'Only an administrator with WP Rocket Used CSS permission can activate this helper.', 403 );
	}
	$lock = acquire_lock( GRANT_LOCK );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		$user = wp_get_current_user();
		wp_cache_delete( $user->ID, 'user_meta' );
		$user->for_site();
		if ( $user->has_cap( CAP ) && empty( $user->caps[ CAP ] ) ) {
			// A permission supplied by a role or a filter belongs to that provider.
			return true;
		}
		$grantees = array_map( 'intval', (array) get_option( GRANTEE, array() ) );
		if ( ! in_array( $user->ID, $grantees, true ) ) {
			$grantees[] = $user->ID;
			update_option( GRANTEE, $grantees, false );
			if ( get_option( GRANTEE ) !== $grantees ) {
				return error( 'grant_storage', 'WordPress could not record the Used CSS permission. Review settings and try again.', 500 );
			}
		}
		return change_direct_capability( $user, true );
	} finally {
		release_lock( $lock, GRANT_LOCK );
	}
}

/** Include direct connector grants left untracked by older versions. Role grants belong to their provider. */
function revoke_grants(): true|\WP_Error {
	global $wpdb;
	$lock = acquire_lock( GRANT_LOCK );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		$direct = get_users(
			array(
				'capability' => CAP,
				'fields'     => 'ID',
			)
		);
		if ( $wpdb->last_error ) {
			return error( 'grant_storage', 'WordPress could not read the Used CSS permissions. Check settings and try again.', 500 );
		}
		$users = array_unique( array_merge( $direct, (array) get_option( GRANTEE, array() ) ) );
		foreach ( $users as $user_id ) {
			$user = get_current_user_id() === (int) $user_id ? wp_get_current_user() : get_user_by( 'id', (int) $user_id );
			if ( ! $user ) {
				continue;
			}
			$removed = change_direct_capability( $user, false );
			if ( is_wp_error( $removed ) ) {
				return $removed;
			}
		}
		delete_option( GRANTEE );
		return false === get_option( GRANTEE, false ) ? true : error( 'grant_storage', 'WordPress could not remove the Used CSS permission records.', 500 );
	} finally {
		release_lock( $lock, GRANT_LOCK );
	}
}

function register_abilities(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! \ChurchWebsiteConnector\feature_enabled( 'used_css' ) || \ChurchWebsiteConnector\legacy_used_css() ) {
		return;
	}
	$meta = array(
		'show_in_rest' => false,
		'mcp'          => array( 'public' => true ),
	);
	wp_register_ability(
		'church-connector/used-css-status',
		array(
			'label'               => 'Church Website Used CSS status',
			'description'         => 'Read-only readiness, site identity and cooldown check for Church Website Used CSS clearing.',
			'category'            => 'church-connector',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => new \stdClass(),
				'additionalProperties' => false,
			),
			'permission_callback' => __NAMESPACE__ . '\\permission',
			'execute_callback'    => __NAMESPACE__ . '\\status',
			'meta'                => array_merge(
				$meta,
				array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
					),
				)
			),
		)
	);
	wp_register_ability(
		'church-connector/clear-used-css',
		array(
			'label'               => 'Clear Church Website Used CSS',
			'description'         => 'Clear Used CSS and page cache for a published page/post ID, including mobile, desktop and same-page query variants. Require authorisation. For substantial visitor display problems likely fixed by this clear, applicable standing approval covers a separate whole-site request after shared_cache_path unless the user explicitly limited scope. Recheck both site addresses, readiness, permissions, lock and cooldown. Use scope=site, confirm_site=true and omit post_id. Never widen on other failures. Verify signed-out display and regeneration separately.',
			'category'            => 'church-connector',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'site_url'     => array(
						'type' => 'string',
						'enum' => array( site() ),
					),
					'scope'        => array(
						'type' => 'string',
						'enum' => array( 'page', 'site' ),
					),
					'post_id'      => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'confirm_site' => array(
						'type'        => 'boolean',
						'description' => 'Explicit acknowledgement of whole-site scope; this is not authentication or proof of human approval.',
					),
				),
				'required'             => array( 'site_url', 'scope' ),
				'additionalProperties' => false,
			),
			'permission_callback' => __NAMESPACE__ . '\\permission',
			'execute_callback'    => __NAMESPACE__ . '\\clear',
			'meta'                => array_merge(
				$meta,
				array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
				)
			),
		)
	);
}

function status( $input = array() ) {
	$allowed = permission();
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$ready = environment();
	return array(
		'site_url'                   => site(),
		'ready'                      => ! is_wp_error( $ready ),
		'message'                    => is_wp_error( $ready ) ? $ready->get_error_message() : 'Ready. Use applicable client approval and honour explicit scope limits.',
		'wp_rocket_version'          => defined( 'WP_ROCKET_VERSION' ) ? WP_ROCKET_VERSION : null,
		'cooldown_seconds_remaining' => max( 0, COOLDOWN - ( time() - (int) get_option( LAST, 0 ) ) ),
		'regeneration'               => 'Separate asynchronous WP Rocket process; a clear does not prove regeneration completed.',
	);
}

/**
 * Resolve a bound page or a separately confirmed site-wide request.
 *
 * @param mixed $input Requested site, scope and page ID or explicit confirmation.
 * @return array|\WP_Error Validated cache target or a refusal before any cache operation.
 */
function target( $input ) {
	if ( ! is_array( $input ) || array_diff( array_keys( $input ), array( 'site_url', 'scope', 'post_id', 'confirm_site' ) ) ) {
		return error( 'invalid_input', 'Only site_url, scope, post_id and confirm_site are accepted.' );
	}
	if ( ( $input['site_url'] ?? null ) !== site() ) {
		return error( 'wrong_site', 'The request must explicitly identify the configured website.', 403 );
	}
	if ( ( $input['scope'] ?? null ) === 'site' ) {
		if ( ( $input['confirm_site'] ?? false ) !== true || array_key_exists( 'post_id', $input ) ) {
			return error( 'confirmation_required', 'Whole-site scope requires confirm_site=true and no post_id.' );
		}
		return array(
			'scope'   => 'site',
			'post_id' => null,
			'url'     => site(),
		);
	}
	if ( ( $input['scope'] ?? null ) !== 'page' || ( array_key_exists( 'confirm_site', $input ) && false !== $input['confirm_site'] ) || ! isset( $input['post_id'] ) || ! is_int( $input['post_id'] ) || $input['post_id'] < 1 ) {
		return error( 'invalid_input', 'Page scope requires a positive integer post_id.' );
	}
	$post = get_post( $input['post_id'] );
	if ( ! $post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) || 'publish' !== $post->post_status || '' !== $post->post_password ) {
		return error( 'invalid_page', 'Choose an existing, published, non-password-protected page or post.' );
	}
	$url   = get_permalink( $post->ID );
	$parts = $url ? wp_parse_url( $url ) : false;
	if ( ! $parts || ! public_cache_url( $url, $parts ) ) {
		return error( 'invalid_page', 'The canonical page address must belong to the configured website.' );
	}
	return array(
		'scope'   => 'page',
		'post_id' => $post->ID,
		'url'     => $url,
	);
}

/**
 * Keep the approved spelling. Only encode non-ASCII bytes for the RFC parser.
 * The cache planner separately checks the canonical target and its variants.
 *
 * @param string $url   Unmodified input or WordPress permalink.
 * @param array  $parts WordPress components of the same address.
 * @return bool
 */
function public_cache_url( string $url, array $parts ): bool {
	$site = site();
	$path = $parts['path'] ?? '/';
	if ( ! preg_match( '//u', $url ) || ( $site !== $url && ! str_starts_with( $url, $site . '/' ) )
		|| ( $parts['scheme'] ?? '' ) !== 'https' || ( $parts['host'] ?? '' ) !== wp_parse_url( $site, PHP_URL_HOST )
		|| array_diff( array_keys( $parts ), array( 'scheme', 'host', 'path', 'query' ) )
		|| ! canonical_path_allowed( $path ) ) {
		return false;
	}
	$ascii = preg_replace_callback( '/[\x80-\xff]+/', static fn( $bytes ) => rawurlencode( $bytes[0] ), $url );
	$uri   = \Uri\Rfc3986\Uri::parse( $ascii );
	if ( ! $uri || $uri->getRawHost() !== $parts['host'] || null !== $uri->getRawUserInfo() || null !== $uri->getPort()
		|| null !== $uri->getRawFragment() || $uri->getRawQuery() !== ( $parts['query'] ?? null )
		|| 'https://' . $parts['host'] . $uri->getRawPath() . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ) !== $ascii ) {
		return false;
	}
	$wordpress = \ChurchWebsiteConnector\current_identity()['wordpress'];
	$decoded   = 'https://' . $parts['host'] . rawurldecode( $path );
	return ! str_starts_with( trailingslashit( $decoded ), $wordpress . '/wp-admin/' )
		&& untrailingslashit( $decoded ) !== $wordpress . '/wp-login.php';
}

function canonical_path_allowed( string $path ): bool {
	$base    = wp_parse_url( site(), PHP_URL_PATH );
	$base    = $base ? $base : '';
	$decoded = rawurldecode( $path );
	if ( str_contains( $path, '//' ) || preg_match( '~%(?:2f|5c|25)|%(?![0-9a-f]{2})~i', $path )
		|| preg_match( '~(?:^|/)(?:\.|\.\.)(?:/|$)~', $decoded ) || preg_match( '~[%*?#\\\\\x00-\x20\x7f]~', $decoded ) ) {
		return false;
	}
	return '' === $base || $path === $base || str_starts_with( $path, $base . '/' );
}

/**
 * Release only this request's lock, including during standalone uninstall.
 *
 * @param string $value Exact encoded holder obtained from acquire_lock().
 * @param string $name  Execution or grant lock option.
 */
function release_lock( string $value, string $name = LOCK ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND HEX(option_value) = HEX(%s)", $name, $value ) );
	wp_cache_delete( $name, 'options' );
}

/**
 * Keep the grant ledger and cache operations available independently during uninstall.
 *
 * @param string $name Execution or grant lock option.
 * @return string|\WP_Error Exact holder, storage failure or contention.
 */
function acquire_lock( string $name = LOCK ): string|\WP_Error {
	global $wpdb;
	$value   = wp_json_encode(
		array(
			'expires' => time() + 120,
			'token'   => wp_generate_uuid4(),
		)
	);
	$written = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
	if ( 0 === $written ) {
		$previous = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( $wpdb->last_error ) {
			return error( 'lock_storage', 'WordPress could not read the Used CSS lock. Check the database and retry.', 503 );
		}
		$decoded = is_string( $previous ) ? json_decode( $previous, true ) : null;
		if ( is_int( $decoded['expires'] ?? null ) && $decoded['expires'] < time()
			&& is_string( $decoded['token'] ?? null ) && '' !== $decoded['token'] ) {
			$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND HEX(option_value) = HEX(%s)", $value, $name, $previous ) );
		}
	}
	if ( 1 === $written ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $value;
	}
	return false === $written ? error( 'lock_storage', 'WordPress could not store the Used CSS lock. Check the database and retry.', 503 ) : error( 'busy', 'Another Used CSS operation is running. Try again shortly.', 429 );
}

function audit( array $record ): void {
	$entry = array(
		'time_utc' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'user_id'  => get_current_user_id(),
	);
	\ChurchWebsiteConnector\RestTools\append_audit( LOG, array_merge( $entry, $record ) );
}

function clear( $input ) {
	$allowed = permission();
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$target = target( $input );
	if ( is_wp_error( $target ) ) {
		return $target;
	}
	$services = environment();
	if ( is_wp_error( $services ) ) {
		return $services;
	}
	$lock = acquire_lock();
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		$remaining = COOLDOWN - ( time() - (int) get_option( LAST, 0 ) );
		if ( $remaining > 0 ) {
			return error( 'cooldown', 'Wait ' . $remaining . ' seconds before another Used CSS clear.', 429 );
		}
		$plan = null;
		if ( 'page' === $target['scope'] ) {
			require_once __DIR__ . '/cache-variants.php';
			$plan = CacheVariants\plan( $target['url'], $target['post_id'], $services );
			if ( is_wp_error( $plan ) ) {
				if ( 'church_connector_shared_cache_path' === $plan->get_error_code() ) {
					return error( 'shared_cache_path', 'WP Rocket cannot isolate this page (shared_cache_path). Nothing was cleared. For a substantial visitor display problem likely fixed by Used CSS, follow applicable standing approval unless explicitly restricted. Recheck site identity, status, permissions, lock and cooldown before a separate scope=site, confirm_site=true request without post_id.', 409 );
				}
				return $plan;
			}
		}
		if ( target( $input ) !== $target || true !== permission() || ! \ChurchWebsiteConnector\feature_enabled( 'used_css' ) ) {
			return error( 'changed', 'Recheck the website, target and permissions before retrying.', 409 );
		}
		// Reserve the cooldown before any side effect, including partially failing operations.
		$reserved = time();
		update_option( LAST, $reserved, false );
		if ( (int) get_option( LAST, 0 ) !== $reserved ) {
			return error( 'cooldown_storage', 'WordPress could not reserve the Used CSS cooldown. Check the database and retry.', 503 );
		}
		if ( 'site' === $target['scope'] ) {
			$result = $services['subscriber']->truncate( array() );
			if ( ! is_array( $result ) || ( $result['status'] ?? null ) !== 'success' || (int) $services['query']->get_completed_count() !== 0 ) {
				throw new \RuntimeException( 'Site-wide Used CSS clearing could not be verified.' );
			}
			rocket_clean_domain();
		} elseif ( is_array( $plan ) ) {
			CacheVariants\execute( $plan, $services );
			$target['url'] = untrailingslashit( $target['url'] );
		}
		$result = array_merge(
			$target,
			array(
				'site_url'     => site(),
				'status'       => 'cleared',
				'page_cache'   => 'clear_requested',
				'regeneration' => 'not_verified',
				'message'      => 'Used CSS cleared. WP Rocket regenerates it separately through visits/preloading; regeneration is not yet verified.',
			)
		);
		if ( is_array( $plan ) ) {
			$result['public_files'] = 'verified_absent';
			$result['addresses']    = count( $plan['urls'] );
			$result['css_rows']     = array_sum( $plan['records'] );
		}
		audit( array_merge( $target, array( 'status' => 'cleared' ) ) );
		return $result;
	} catch ( \Throwable $e ) {
		audit( array_merge( $target, array( 'status' => 'error' ) ) );
		return error( 'clear_failed', 'The clear did not complete cleanly. Some cache data may already have been cleared. Check the dashboard before retrying.', 500 );
	} finally {
		release_lock( $lock );
	}
}

function admin_menu(): void {
	add_management_page( 'Church Website Used CSS', 'Church Website Used CSS', CAP, 'church-connector-used-css', __NAMESPACE__ . '\\admin_page' );
}

function admin_page(): void {
	if ( is_wp_error( permission() ) ) {
		wp_die( esc_html__( 'You are not authorised to use this tool.', 'church-website-connector' ) );
	}
	$status = status();
	echo '<div class="wrap"><h1>Church Website Used CSS</h1><p>Site: ' . esc_html( site() ) . '</p>';
	echo '<p><strong>' . esc_html( $status['message'] ) . '</strong></p>';
	echo '<p>WP Rocket: ' . esc_html( (string) $status['wp_rocket_version'] ) . '. Cooldown remaining: ' . esc_html( (string) $status['cooldown_seconds_remaining'] ) . ' seconds.</p>';
	echo '<p>MCP abilities: <code>church-connector/used-css-status</code> (read-only) and <code>church-connector/clear-used-css</code> (write). Only an eligible administrator activating or saving ChurchWeb Connector settings receives the additional clearing permission. Use applicable client approval. Page clearing includes matching query variants. Check authorisation and confirm whole-site scope separately if the page cannot be isolated.</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'church_connector_used_css' );
	echo '<input type="hidden" name="action" value="church_connector_used_css"><p><label for="ct-scope">Scope</label> <select id="ct-scope" name="scope"><option value="page">One published page or post</option><option value="site">Whole website</option></select></p>';
	echo '<p><label for="ct-post">Page/post ID (for one-page scope)</label> <input id="ct-post" name="post_id" type="number" min="1" step="1"></p>';
	echo '<p><label><input type="checkbox" name="confirm_site" value="1"> I explicitly request whole-site clearing (required only for whole-site scope).</label></p>';
	submit_button( 'Clear Used CSS' );
	echo '</form><h2>Recent activity</h2><table class="widefat striped"><caption class="screen-reader-text">Last 50 Used CSS clearing requests</caption><thead><tr><th scope="col">Time (UTC)</th><th scope="col">User ID</th><th scope="col">Scope</th><th scope="col">Address</th><th scope="col">Result</th></tr></thead><tbody>';
	foreach ( (array) get_option( LOG, array() ) as $row ) {
		echo '<tr>';
		foreach ( array( 'time_utc', 'user_id', 'scope', 'url', 'status' ) as $key ) {
			echo '<td>' . esc_html( (string) ( $row[ $key ] ?? '' ) ) . '</td>';
		}
		echo '</tr>';
	}
	echo '</tbody></table></div>';
}

/**
 * Validate the submitted scope and page ID before reserving a cooldown or calling WP Rocket.
 *
 * @return void Redirects after clearing and stops on invalid input or a vendor refusal.
 */
function admin_clear(): void {
	if ( is_wp_error( permission() ) ) {
		wp_die( esc_html__( 'You are not authorised to use this tool.', 'church-website-connector' ), '', array( 'response' => 403 ) );
	}
	AdminRequest\require_form( is_string( $_POST['_wpnonce'] ?? null ) );
	check_admin_referer( 'church_connector_used_css' );
	$scope = isset( $_POST['scope'] ) && is_string( $_POST['scope'] ) ? wp_unslash( $_POST['scope'] ) : '';
	$input = array(
		'site_url' => site(),
		'scope'    => $scope,
	);
	if ( 'page' === $scope ) {
		$id = AdminRequest\post_id( $_POST, 'post_id' );
		if ( ! $id ) {
			wp_die( esc_html__( 'Enter a valid page/post ID.', 'church-website-connector' ), '', array( 'response' => 400 ) );
		}
		$input['post_id'] = $id;
	} else {
		$input['confirm_site'] = isset( $_POST['confirm_site'] ) && '1' === $_POST['confirm_site'];
	}
	$result = clear( $input );
	if ( is_wp_error( $result ) ) {
		wp_die(
			esc_html( $result->get_error_message() ),
			'Used CSS action',
			array(
				'response'  => 400,
				'back_link' => true,
			)
		);
	}
	wp_safe_redirect( admin_url( 'tools.php?page=church-connector-used-css' ) );
	exit;
}

if ( defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	return;
}

add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_abilities' );
add_action( 'admin_menu', __NAMESPACE__ . '\\admin_menu' );
add_action( 'admin_post_church_connector_used_css', __NAMESPACE__ . '\\admin_clear' );
