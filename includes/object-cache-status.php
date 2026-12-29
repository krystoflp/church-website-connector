<?php
/**
 * Read the active WordPress drop-in without changing cache keys or configuration.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\ObjectCacheStatus;

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/dependency-versions.php';

const MINIMUM = '2.4.0';
const PLUGIN  = 'object-cache-4-everyone/object-cache-4-everyone.php';

/**
 * Accept stable releases at or above the minimum, without pinning a test ZIP.
 *
 * @param mixed $version Loaded version.
 */
function supported( mixed $version ): bool {
	return \ChurchWebsiteConnector\DependencyVersions\accepts( $version, MINIMUM );
}

/** Only assess the running Object Cache 4 everyone adapter. Never initialise a client. */
function issue(): ?array {
	if ( ! defined( 'OC4EVERYONE_PREDEFINED_SERVER' ) || ! wp_using_ext_object_cache() ) {
		return null;
	}
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$file      = WP_PLUGIN_DIR . '/' . PLUGIN;
	$installed = is_readable( $file );
	$version   = $installed ? get_file_data( $file, array( 'version' => 'Version' ) )['version'] : '';
	$dropin    = defined( 'OC4EVERYONE_DROPIN_VERSION' ) ? OC4EVERYONE_DROPIN_VERSION : null;
	$reason    = match ( true ) {
		! $installed => 'plugin_missing',
		! is_plugin_active( PLUGIN ) => 'plugin_inactive',
		! supported( $version ) => '',
		! defined( 'OC4EVERYONE_VERSION' ) || OC4EVERYONE_VERSION !== $version => 'provider_mismatch',
		$dropin !== $version => 'dropin_mismatch',
		default => null,
	};
	if ( null === $reason ) {
		return null;
	}
	$impact = match ( $reason ) {
		'plugin_missing' => 'A cache drop-in is loaded without a readable management plugin. Review the installation.',
		'plugin_inactive' => 'The management plugin is inactive but its cache drop-in is still loaded. Review the installation.',
		'provider_mismatch' => 'The active plugin and installed files disagree. Reload after the update.',
		default => 'Check the plugin and its object-cache.php drop-in, then reload.',
	};
	$error                   = \ChurchWebsiteConnector\FeatureErrors\problem( 'Memcached status', 'Object Cache 4 everyone', $version, MINIMUM, null, $reason, $impact );
	$error['dropin_version'] = supported( $dropin ) ? $dropin : null;
	return $error;
}

/**
 * Describe only the outcome. Never return client data, endpoints or exceptions.
 *
 * @param string    $provider Known provider and backend.
 * @param bool|null $connected True for verified, false for failed, null for unknown.
 * @return array{level: string, message: string}
 */
function connection( string $provider, ?bool $connected ): array {
	$message = match ( $connected ) {
		true  => __( 'Connected.', 'church-website-connector' ),
		false => __( 'Connection failed. No working persistent fallback detected.', 'church-website-connector' ),
		null  => __( 'WordPress loaded the cache, but the connection could not be verified.', 'church-website-connector' ),
	};
	return array(
		'level'   => match ( $connected ) {
			true => 'green', false => 'red', null => 'yellow',
		},
		'message' => trim( $provider . ' ' . $message ),
	);
}

/**
 * Use only the active client’s local result and this request’s drop-in state.
 *
 * @param object $cache  Active drop-in.
 * @param object $client Active Memcached client.
 * @param string $server Server selected by the drop-in, used only to match its response.
 * @return bool|null Whether the selected server responded, or null for ambiguous results.
 */
function memcached_status( object $cache, object $client, string $server ): ?bool {
	$servers = $client->getServerList();
	if ( ! is_array( $servers ) || 1 !== count( $servers ) || ! is_string( $servers[0]['host'] ?? null ) || ! is_int( $servers[0]['port'] ?? null )
		|| $server !== $servers[0]['host'] . ':' . $servers[0]['port'] ) {
		return null;
	}
	$code = $client->getResultCode();
	if ( in_array(
		$code,
		array(
			\Memcached::RES_CONNECTION_FAILURE,
			\Memcached::RES_HOST_LOOKUP_FAILURE,
			\Memcached::RES_TIMEOUT,
			\Memcached::RES_SERVER_MARKED_DEAD,
			\Memcached::RES_SERVER_TEMPORARILY_DISABLED,
		),
		true
	) ) {
		return false;
	}
	// A new client also reports success. The drop-in populates its local alloptions
	// entry after a successful multi-get or store. Never fetch it from the server.
	if ( ! in_array( $code, array( \Memcached::RES_SUCCESS, \Memcached::RES_NOTFOUND ), true )
		|| \Memcached::RES_SUCCESS !== $client->getLastErrorCode() || ! is_array( $cache->cache ?? null ) ) {
		return null;
	}
	$key = $cache->buildKey( 'alloptions', 'options' );
	return is_string( $key ) && is_array( $cache->cache[ $key ] ?? null ) && $cache->cache[ $key ] ? true : null;
}

/**
 * Identify the running implementation before consulting any plugin inventory.
 *
 * @param object $cache Current WordPress object cache.
 * @return array{level: string, message: string}
 */
function active( object $cache ): array {
	$class    = $cache::class;
	$provider = '';
	try {
		if ( str_starts_with( $class, 'ObjectCachePro\\' ) || str_starts_with( $class, 'RedisCachePro\\' ) ) {
			if ( str_ends_with( $class, '\\ArrayObjectCache' ) ) {
				return array(
					'level'   => 'yellow',
					'message' => __( 'Object Cache Pro is using request memory only. Check the Redis connection.', 'church-website-connector' ),
				);
			}
			$provider = 'Object Cache Pro (Redis)';
			$client   = is_callable( array( $cache, 'connection' ) ) ? $cache->connection() : null;
			$reply    = is_object( $client ) && is_callable( array( $client, 'rawCommand' ) ) ? $client->rawCommand( 'PING' ) : null;
			return connection( $provider, in_array( $reply, array( true, 'PONG', '+PONG' ), true ) ? true : null );
		}
		if ( 'WP_Object_Cache' === $class && method_exists( $cache, 'redis_status' )
			&& method_exists( $cache, 'redis_instance' ) && method_exists( $cache, 'redis_version' ) ) {
			$provider = 'Redis Object Cache (Redis)';
			$status   = $cache->redis_status();
			return connection( $provider, is_bool( $status ) ? $status : null );
		}
		if ( 'WP_Object_Cache' === $class && defined( 'OC4EVERYONE_PREDEFINED_SERVER' ) ) {
			$server = constant( 'OC4EVERYONE_PREDEFINED_SERVER' );
			if ( '' === $server && class_exists( 'ObjectCacheDisk', false ) && ( $cache->diskcached ?? null ) instanceof \ObjectCacheDisk ) {
				return array(
					'level'   => 'yellow',
					'message' => __( 'Object Cache 4 everyone is using disk fallback. Restore the Memcached connection.', 'church-website-connector' ),
				);
			}
			$issue = issue();
			if ( $issue ) {
				return array(
					'level'   => 'red',
					'message' => $issue['message'],
				);
			}
			$client = $cache->m ?? null;
			if ( is_string( $server ) && '' !== $server && $client instanceof \Memcached ) {
				$provider  = 'Object Cache 4 everyone (Memcached)';
				$connected = memcached_status( $cache, $client, $server );
				if ( true === $connected ) {
					return array(
						'level'   => 'green',
						'message' => $provider . ' ' . __( 'Responded during this request.', 'church-website-connector' ),
					);
				}
				return connection( $provider, $connected );
			}
		}
	} catch ( \Throwable ) {
		// Optional client APIs vary. An exception alone cannot establish an outage.
		return connection( $provider, null );
	}
	return connection( $provider, null );
}

/**
 * Read fresh evidence on each status request, independent of the selected MCP route.
 *
 * @return array{level: string, message: string}
 */
function status(): array {
	global $wp_object_cache;
	if ( wp_using_ext_object_cache() ) {
		return is_object( $wp_object_cache ) ? active( $wp_object_cache ) : connection( '', null );
	}
	$message = __( 'No persistent object cache detected.', 'church-website-connector' );
	if ( defined( 'WP_PLUGIN_DIR' ) && function_exists( 'is_plugin_active' ) ) {
		$plugins = array(
			PLUGIN                                  => 'Object Cache 4 everyone',
			'object-cache-pro/object-cache-pro.php' => 'Object Cache Pro',
			'redis-cache/redis-cache.php'           => 'Redis Object Cache',
		);
		foreach ( $plugins as $file => $name ) {
			if ( is_file( WP_PLUGIN_DIR . '/' . $file ) && ! is_plugin_active( $file ) ) {
				/* translators: %s: Name of an installed cache plugin. */
				$message = sprintf( __( '%s is installed but inactive. No persistent object cache detected.', 'church-website-connector' ), $name );
				break;
			}
		}
	}
	return array(
		'level'   => 'yellow',
		'message' => $message,
	);
}
