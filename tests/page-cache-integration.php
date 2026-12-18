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
define( 'WP_ROCKET_CACHE_PATH', WP_CONTENT_DIR . '/cache/cwc-public-cache/' );

function rocket_direct_filesystem() {
	return new WP_Filesystem_Direct( null );
}
function get_rocket_option( $key, $fallback = 0 ) {
	return $GLOBALS['cache_test_options'][ $key ] ?? $fallback;
}
function get_rocket_parse_url( $url ) {
	return apply_filters( 'rocket_parse_url', wp_parse_url( $url ) );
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
$files[] = $base . '#lang=fr/index-https.html';
$files[] = $base . '#q=service/index-mobile-https.html_gzip';
$files[] = $host . '/news#q=music/index.html';
$protected = array(
	$base . '#p=456/index-https.html',
	$base . '#page_id=45/index-https.html',
	$base . '#q=service/notes.txt',
	$base . '#q=service/child/index.html',
	$host . '/newsletter#q=music/index.html',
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
			if ( 'error' === $prepare_mode || ( 'variant' === $prepare_mode && str_contains( $input['url'], '?' ) ) ) {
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

// WP_Ability::execute reports WP_Error permission failures as incorrect usage.
$denied = static fn() => $one->check_permissions( array( 'site_url' => $site, 'url' => $url ) );
wp_get_current_user()->remove_cap( 'rocket_manage_options' );
cache_check( true !== $denied() && is_wp_error( \ChurchWebsiteConnector\PageCache\clear( array( 'site_url' => $site, 'url' => $url ) ) ) && ! $permission_inputs, 'Local capability required before native permission' );
wp_get_current_user()->add_cap( 'rocket_manage_options' );
wp_set_current_user( 0 );
cache_check( true !== $denied() && is_wp_error( \ChurchWebsiteConnector\PageCache\clear( array( 'site_url' => $site, 'url' => $url ) ) ) && ! $permission_inputs, 'Anonymous caller refused' );
wp_set_current_user( 1 );
foreach ( array( 'error', 'rewrite' ) as $prepare_mode ) {
	cache_check( true !== $denied() && is_wp_error( \ChurchWebsiteConnector\PageCache\clear( array( 'site_url' => $site, 'url' => $url ) ) ) && ! $permission_inputs, 'Native preparation stops on ' . $prepare_mode );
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
$changed_host = static fn( $parts ) => array( 'host' => 'another.example' ) + $parts;
add_filter( 'rocket_parse_url', $changed_host );
cache_check( cache_error( $clear( $url ), 'church_connector_cache_unavailable' ) && cache_unchanged( $all ) && ! $calls->requests, 'A provider remap cannot change the receiving host' );
remove_filter( 'rocket_parse_url', $changed_host );
$prepare_mode = 'variant';
cache_check( cache_error( $clear( $url ), 'church_connector_cache_denied' ) && cache_unchanged( $all ) && ! $calls->requests, 'One denied variant blocks the entire selection' );
$prepare_mode = 'allow';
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
	count( $permission_inputs ) >= 5 && array_all(
		$permission_inputs,
		static fn( $input ) => in_array( $input['url'], array( $url, $url.'?lang=fr', $url.'?q=service', $site.'/news?q=music' ), true ) && 'prepared' === $input['context']
	),
	'Native permission rechecked at execution'
);
cache_check( array_all( $files, static fn( $file ) => ! file_exists( WP_ROCKET_CACHE_PATH . $file ) ), 'Only selected public page variants removed' );
cache_check( cache_unchanged( $protected ), 'Other resources, child, sibling, home, unrelated files, other hosts and logged-in cache preserved byte for byte' );
$expected_urls = array( $url, $url.'?lang=fr', $url.'?q=service', $site.'/news?q=music' );
$sent = array_column( array_slice( $calls->requests, 0, 4 ), 1 );
cache_check( count( $sent )===4 && !array_diff($expected_urls,$sent) && $calls->requests[4]===array('cloudflare',$sent) && $calls->requests[5]===array('preload',$url) && !$hooks, 'Only preflighted addresses sent and one canonical preload requested' );
cache_check( 'verified_absent'===$result['public_files'] && $result['addresses']===4, 'Verified page result covers both query directory layouts' );

// Use a real published WordPress plain permalink, with desktop and mobile variants.
global $wp_rewrite;
update_option( 'permalink_structure', '' );
$wp_rewrite->init();
$plain_id = wp_insert_post( array( 'post_title' => 'Cache isolation fixture', 'post_status' => 'publish' ) );
$plain = get_permalink( $plain_id );
cache_check( $plain === $site . '/?p=' . $plain_id, 'Native WordPress plain permalink ' . $plain . ' at ' . $site );
$selected = array( $host . '/#p=' . $plain_id . '/index.html', $host . '/#q=one&p=' . $plain_id . '/index-mobile-https.html_gzip' );
$untouched = array_merge( $protected, array( $host . '/#p=' . ( $plain_id + 1 ) . '/index.html', $host . '/#page_id=' . $plain_id . '/index.html', $host . '/#q=one/index.html' ) );
array_walk( $selected, 'cache_seed' );
array_walk( $untouched, 'cache_seed' );
$conflict = $host . '/#p=' . $plain_id . '&page_id=20/index.html';
cache_seed( $conflict );
$calls->requests = array();
cache_check( cache_error( $clear( $plain ), 'church_connector_shared_cache_path' ) && cache_unchanged( array_merge( $untouched, $selected, array( $conflict ) ) ) && ! $calls->requests, 'Conflicting selectors halt before changes' );
unlink( WP_ROCKET_CACHE_PATH . $conflict );
rmdir( dirname( WP_ROCKET_CACHE_PATH . $conflict ) );
$result = $clear( $plain );
cache_check( ! is_wp_error( $result ) && 2 === $result['addresses'] && array_all( $selected, static fn( $file ) => ! file_exists( WP_ROCKET_CACHE_PATH . $file ) ) && cache_unchanged( $untouched ), 'Only the requested post and matching reordered query selector cleared' );
cache_check( ! in_array( 'preload', array_column( $calls->requests, 0 ), true ), 'Plain permalink never preloads the home page' );
wp_delete_post( $plain_id, true );
cache_check( is_wp_error( $clear( $plain ) ), 'Missing plain permalink refused' );
$wp_rewrite->set_permalink_structure( '/%postname%/' );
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
// The public home and WordPress directory can differ on the same host.
$parish  = $site . '/parish';
$home    = static fn() => $parish;
$install = static fn() => $parish . '/wp';
add_filter( 'pre_option_home', $home );
add_filter( 'pre_option_siteurl', $install );
cache_check( true === \ChurchWebsiteConnector\configure( $settings ) && $parish === \ChurchWebsiteConnector\bound_site() && \ChurchWebsiteConnector\is_bound(), 'Bind the isolated subdirectory fixture' );
$single = static fn( $address ) => $one->execute( array( 'site_url' => $parish, 'url' => $address ) );
$target = $host . '/parish/News/index-https.html';
$selected_query = $host . '/parish/News/#q=1/index-https.html';
cache_seed($selected_query);
$keep   = array( $host . '/parishioner/News/index-https.html', $host . '/parishioner/News/#q=1/index-https.html', $host . '/parish/News/child/index-https.html', $host . '/parish/other/index-https.html' );
cache_seed( $target );
$case_variant = $host . '/parish/news/index-https.html';
if ( ! file_exists( WP_ROCKET_CACHE_PATH . $case_variant ) ) {
	$keep[] = $case_variant;
}
array_walk( $keep, 'cache_seed' );
cache_check( cache_unchanged( array_merge( $keep, array( $target ) ) ), 'Subdirectory fixtures isolated before invalid attempts' );
$calls->requests = array();
foreach ( array( '/parishioner/News/', '/parish/wp/wp-admin/', '/parish/wp/wp-login.php', '/parish/News/?', '/parish/News/#', '/parish/news/%2e%2E/News/', '/parish/News%2Fchild', '/parish//News/', '/parish/News%252Fchild', '/parish/bad%xx' ) as $invalid ) {
	cache_check( is_wp_error( $single( $site . $invalid ) ), 'Refuse ambiguous subdirectory URL ' . $invalid );
}
cache_check( ! $calls->requests && ! $hooks, 'Invalid subdirectory targets issue no provider requests' );
foreach ( array_merge( $keep, array( $target ) ) as $untouched ) {
	cache_check( cache_unchanged( array( $untouched ) ), 'Subdirectory file unchanged ' . $untouched );
}
$permission_inputs = array();
$approved          = $parish . '/News/';
$result            = $single( $approved );
cache_check( ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_code() : 'Approved subdirectory clear accepted' );
clearstatcache();
cache_check( ! file_exists( WP_ROCKET_CACHE_PATH . $target ) && ! file_exists( WP_ROCKET_CACHE_PATH . $selected_query ) && cache_unchanged( $keep ), 'Only the approved subdirectory file is removed' );
cache_check( $permission_inputs && array_all( $permission_inputs, static fn( $input ) => in_array( $input['url'],array($approved,$approved.'?q=1'),true ) ), 'Native subdirectory permission receives original URL' );
cache_check( array( array( 'varnish', $approved ), array( 'varnish', $approved.'?q=1' ), array( 'cloudflare', array( $approved, $approved.'?q=1' ) ), array( 'preload', $approved ) ) === $calls->requests && ! $hooks, 'Exact subdirectory service inputs' );
remove_filter( 'pre_option_home', $home );
remove_filter( 'pre_option_siteurl', $install );
update_option( \ChurchWebsiteConnector\SETTINGS, $settings );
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
