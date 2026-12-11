<?php
/**
 * Exercise the registered single-page ability in an isolated WordPress install.
 * The public test substitutes the vendor callbacks and uses real cache files.
 */

require '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

$provider = new class() {};
class_alias( get_class( $provider ), 'GeneratePress_AI_MCP' );
class_alias( get_class( $provider ), 'GeneratePress_AI_OAuth' );
$hosting = new class() {
	public static bool $managed = false;
	public static function vip(): bool {
		return self::$managed;
	}
};
class_alias( get_class( $hosting ), 'WPaaS\Plugin' );
define( 'GENERATEPRESS_AI_VERSION', '1.0.0' );
define( 'WP_ROCKET_VERSION', '3.24.1' );
define( 'WP_ROCKET_CACHE_PATH', '/tmp/cwc-public-cache/' );

function rocket_direct_filesystem() {
	return new WP_Filesystem_Direct( null );
}
function get_rocket_option( $key, $fallback = 0 ) {
	return $GLOBALS['cache_test_options'][ $key ] ?? $fallback;
}
function get_rocket_cache_query_string() {
	return apply_filters( 'rocket_cache_query_strings', array() );
}
function cache_check( $passed, string $label ): void {
	if ( ! $passed ) {
		throw new RuntimeException( 'Page cache regression: ' . $label );
	}
	$GLOBALS['cache_assertions'][] = $label;
}
function cache_seed( string $file ): void {
	$path = WP_ROCKET_CACHE_PATH . $file;
	wp_mkdir_p( dirname( $path ) );
	if ( strlen( $file ) !== file_put_contents( $path, $file ) ) {
		throw new RuntimeException( 'Cannot seed ' . $file );
	}
}
function cache_unchanged( array $files ): bool {
	foreach ( $files as $file ) {
		$path = WP_ROCKET_CACHE_PATH . $file;
		if ( ! is_file( $path ) || file_get_contents( $path ) !== $file ) {
			return false;
		}
	}
	return true;
}
function cache_error( $result, string $code ): bool {
	return is_wp_error( $result ) && $code === $result->get_error_code();
}

wp_set_current_user( 1 );
$original_cap                     = wp_get_current_user()->caps['rocket_manage_options'] ?? null;
$original_settings                = get_option( \ChurchWebsiteConnector\SETTINGS );
$original_permalink               = get_option( 'permalink_structure' );
$settings                         = \ChurchWebsiteConnector\settings();
$settings['generatepress_bridge'] = true;
update_option( \ChurchWebsiteConnector\SETTINGS, $settings );
$site      = \ChurchWebsiteConnector\bound_site();
$host      = wp_parse_url( $site, PHP_URL_HOST );
$slug      = '/news/';
$url       = $site . $slug;
$base      = $host . $slug;
$files     = array_map( static fn( $name ) => $base . $name, array( 'index.html', 'index-https.html', 'index-mobile-https-webp.html_gzip', 'index-https-cookie_variant.html', '.mobile-active', '.no-webp' ) );
$protected = array(
	$base . '#lang=fr/index-https.html',
	$base . '#q=service/index-https.html',
	$base . 'choir/index-https.html',
	$base . 'notes.txt',
	$host . '/calendar/index-https.html',
	$host . '/index-https.html',
	$host . '.org/news/index-https.html',
	str_replace( '.', '-', $host ) . '/news/index-https.html',
	$host . '-loggedin-secret/news/index-https.html',
);
$all       = array_merge( $files, $protected );
array_walk( $all, 'cache_seed' );

$native_allowed    = true;
$permission_inputs = array();
add_action(
	'wp_abilities_api_init',
	static function () use ( &$permission_inputs, &$native_allowed ) {
		wp_register_ability(
			'wp-rocket/clear-url-cache',
			array(
				'label'               => 'Vendor page cache',
				'description'         => 'Test the native permission contract.',
				'category'            => 'church-connector',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'url'     => array( 'type' => 'string' ),
						'context' => array( 'type' => 'string' ),
					),
				),
				'permission_callback' => static function ( $input ) use ( &$permission_inputs, &$native_allowed ) {
					$permission_inputs[] = $input;
					return $native_allowed && 'prepared' === ( $input['context'] ?? '' );
				},
				'execute_callback'    => static function () {
					throw new RuntimeException( 'The general vendor purge must never be executed.' );
				},
			)
		);
	}
);
$prepare_mode = 'allow';
add_filter(
	'wp_ability_normalize_input',
	static function ( $input, $name ) use ( &$prepare_mode, $site ) {
		if ( 'wp-rocket/clear-url-cache' === $name ) {
			if ( 'error' === $prepare_mode ) {
				return new WP_Error( 'fixture_prepare_denied', 'Cannot prepare this URL.' );
			}
			if ( 'rewrite' === $prepare_mode ) {
				$input['url'] = $site . '/calendar/';
			}
			$input['context'] = 'prepared';
		}
		return $input;
	},
	10,
	2
);
$one = wp_get_ability( 'church-connector/clear-page-cache' );
cache_check( null !== $one, 'Ability registered on the bound site' );
$clear = static fn( $address ) => $one->execute(
	array(
		'site_url' => $site,
		'url'      => $address,
	)
);
$hooks = array();
foreach ( array( 'before_rocket_clean_files', 'before_rocket_clean_file', 'after_rocket_clean_file', 'after_rocket_clean_files' ) as $name ) {
	add_action(
		$name,
		static function () use ( &$hooks, $name ) {
			$hooks[] = $name;
		}
	);
}
$calls = new class() {
	public array $requests = array();
	public function get( $id ) {
		return in_array( $id, array( 'varnish', 'cloudflare_subscriber', 'preload_subscriber' ), true ) ? $this : null;
	}
	public function purge( $url ) {
		$this->requests[] = array( 'varnish', $url ); }
	public function purge_url( $urls ) {
		$this->requests[] = array( 'cloudflare', $urls ); }
	public function clean_url( $url ) {
		$this->requests[] = array( 'preload', $url ); }
};
add_filter( 'rocket_container', static fn() => $calls );
$GLOBALS['cache_test_options'] = array(
	'manual_preload'     => 1,
	'do_cloudflare'      => 1,
	'varnish_auto_purge' => 1,
);
update_option( 'permalink_structure', '/%postname%/' );

wp_get_current_user()->remove_cap( 'rocket_manage_options' );
cache_check( is_wp_error( $clear( $url ) ) && ! $permission_inputs, 'Local capability required before native permission' );
wp_get_current_user()->add_cap( 'rocket_manage_options' );
wp_set_current_user( 0 );
cache_check( is_wp_error( $clear( $url ) ) && ! $permission_inputs, 'Anonymous caller refused' );
wp_set_current_user( 1 );
foreach ( array( 'error', 'rewrite' ) as $prepare_mode ) {
	cache_check( is_wp_error( $clear( $url ) ) && ! $permission_inputs, 'Native preparation stops on ' . $prepare_mode );
}
$prepare_mode   = 'allow';
$native_allowed = false;
cache_check(
	is_wp_error( $clear( $url ) ) && array(
		array(
			'url'     => $url,
			'context' => 'prepared',
		),
	) === $permission_inputs,
	'Native denial overrides a local grant for the exact prepared URL'
);
$native_allowed = true;
foreach ( array( $site . '.org/news/', $url . '?lang=fr', $url . '#fragment' ) as $invalid ) {
	cache_check( is_wp_error( $clear( $invalid ) ), 'Reject ' . $invalid );
}
cache_check(
	is_wp_error(
		$one->execute(
			array(
				'site_url' => $site . '.org',
				'url'      => $url,
			)
		)
	),
	'Reject mismatched site binding'
);
update_option( 'permalink_structure', '' );
cache_check( cache_error( $clear( $site . '/' ), 'church_connector_shared_cache_path' ), 'Plain permalink home is ambiguous' );
update_option( 'permalink_structure', '/%postname%/' );
$unavailable = static fn() => null;
add_filter( 'rocket_container', $unavailable, 20 );
cache_check( is_wp_error( $clear( $url ) ), 'Unavailable enabled integration stops before disk deletion' );
remove_filter( 'rocket_container', $unavailable, 20 );
$GLOBALS['cache_test_options']['sucury_waf_cache_sync'] = 1;
cache_check( cache_error( $clear( $url ), 'church_connector_cache_wider_flush' ), 'Sucuri synchronisation declines before purging' );
$GLOBALS['cache_test_options']['sucury_waf_cache_sync'] = 0;
\WPaaS\Plugin::$managed                                 = true;
cache_check( cache_error( $clear( $url ), 'church_connector_cache_wider_flush' ), 'Managed GoDaddy VIP declines before purging' );
\WPaaS\Plugin::$managed = false;
cache_check( cache_unchanged( $all ) && ! $calls->requests && ! $hooks, 'All denied requests preserve every file and issue zero purge calls' );

add_filter( 'rocket_cache_query_strings', static fn() => array( 'q' ) );
cache_check( array( 'q' ) === get_rocket_cache_query_string(), 'Nginx query setting active' );
$permission_inputs = array();
$result            = $clear( $url );
cache_check( ! is_wp_error( $result ) && 'clear_requested' === $result['status'], 'Nginx permits an exact page clear' );
cache_check(
	count( $permission_inputs ) >= 2 && array_all(
		$permission_inputs,
		static fn( $input ) => array(
			'url'     => $url,
			'context' => 'prepared',
		) === $input
	),
	'Native permission rechecked at execution'
);
cache_check( array_all( $files, static fn( $file ) => ! file_exists( WP_ROCKET_CACHE_PATH . $file ) ), 'Only selected public page variants removed' );
cache_check( cache_unchanged( $protected ), 'Queries, child, sibling, home, unrelated file, other hosts and logged-in cache preserved byte for byte' );
cache_check( array( array( 'varnish', $url ), array( 'cloudflare', array( $url ) ), array( 'preload', $url ) ) === $calls->requests && ! $hooks, 'Enabled provider services receive the single original URL without general purge hooks' );

$accent  = $site . '/caf%C3%A9/';
$encoded = $host . '/caf%c3%a9/index-https.html';
cache_seed( $encoded );
$child = $host . '/caf%c3%a9/choir/index-https.html';
cache_seed( $child );
$permission_inputs = array();
$result            = $clear( $accent );
cache_check( ! is_wp_error( $result ) && $accent === $result['url'] && ! file_exists( WP_ROCKET_CACHE_PATH . $encoded ), 'Uppercase encoded URL clears lowercase writer path' );
cache_check( $permission_inputs && array_all( $permission_inputs, static fn( $input ) => $accent === $input['url'] ) && cache_unchanged( array_merge( $protected, array( $child ) ) ), 'Encoded URL kept for permission and child preserved' );
cache_check( ! is_wp_error( $clear( $accent ) ) && ! $hooks, 'Repeated clear of missing page files is safe' );
$ambiguous = $host . '/calendar-as-file';
cache_seed( $ambiguous );
cache_check( cache_error( $clear( $site . '/calendar-as-file/' ), 'church_connector_cache_directory' ) && cache_unchanged( array( $ambiguous ) ), 'Unexpected cache layout is refused' );
add_filter( 'rocket_url_no_dots', '__return_true' );
$underscored = str_replace( '.', '_', $host ) . '/calendar/index-https.html';
cache_seed( $underscored );
cache_check( ! is_wp_error( $clear( $site . '/calendar/' ) ) && ! file_exists( WP_ROCKET_CACHE_PATH . $underscored ) && cache_unchanged( $protected ), 'No-dots writer setting selects only its exact public host' );

if ( null === $original_cap ) {
	wp_get_current_user()->remove_cap( 'rocket_manage_options' );
} else {
	wp_get_current_user()->add_cap( 'rocket_manage_options', $original_cap );
}
update_option( \ChurchWebsiteConnector\SETTINGS, $original_settings );
update_option( 'permalink_structure', $original_permalink );
file_put_contents(
	'/reports/page-cache.json',
	wp_json_encode(
		array(
			'wordpress'  => get_bloginfo( 'version' ),
			'php'        => PHP_VERSION,
			'checks'     => count( $GLOBALS['cache_assertions'] ),
			'assertions' => $GLOBALS['cache_assertions'],
		)
	)
);
