<?php
/** Runs only inside isolated WordPress, with local HTTP fixtures and a synthetic future ZIP. */
define( 'DOING_CRON', 'mcp_checks' !== '__UPGRADE_PHASE__' );
require_once '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/update.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
use ChurchWebsiteConnector\Updates as U;
wp_set_current_user( 1 );
$checks = 0;
function updater_check( $condition, $message ) { global $checks; ++$checks; if ( ! $condition ) { throw new RuntimeException( 'WORDPRESS UPDATER CHECK FAILED: ' . $message ); } }
$zip = '/update-fixtures/future.zip';
$phase = '__UPGRADE_PHASE__';
if ( 'read_back' === $phase ) {
	$report = json_decode( file_get_contents( '/reports/github-updates.json' ), true, 512, JSON_THROW_ON_ERROR );
	updater_check( '__FUTURE_VERSION__' === ChurchWebsiteConnector\VERSION, 'A fresh WordPress request loads the upgraded connector after shutdown' );
	if ( class_exists( 'ZipArchive' ) ) {
		$archive = new ZipArchive();
		updater_check( true === $archive->open( $zip ) && $archive->numFiles > 0, 'The approved update archive is readable' );
		$entries = array();
		for ( $i = 0; $i < $archive->numFiles; ++$i ) {
			$entries[] = array( 'filename' => $archive->getNameIndex( $i ), 'content' => $archive->getFromIndex( $i ) );
		}
		$archive->close();
	} else {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$archive = new PclZip( $zip );
		$entries = $archive->extract( PCLZIP_OPT_EXTRACT_AS_STRING );
		updater_check( is_array( $entries ) && count( $entries ) > 0, 'The approved update archive is readable' );
	}
	foreach ( $entries as $entry ) {
		$name = $entry['filename'];
		$bytes = $entry['content'];
		updater_check( is_string( $bytes ) && $bytes === file_get_contents( WP_PLUGIN_DIR . '/' . $name ), 'Installed bytes match the update archive for ' . $name );
	}
	$report['installed_files_verified'] = count( $entries );
	$report['verified_after_shutdown'] = true;
	$report['checks'] += $checks;
	file_put_contents( '/reports/github-updates.json', wp_json_encode( $report ) );
	return;
}
$metadata = [ 'version' => '__FUTURE_VERSION__', 'requires' => '7.2', 'requires_php' => '8.5', 'tested' => '7.2', 'sha256' => hash_file( 'sha256', $zip ) ];
if ( is_file( '/update-fixtures/candidate.json' ) ) {
	$metadata = json_decode( file_get_contents( '/update-fixtures/candidate.json' ), true, 512, JSON_THROW_ON_ERROR );
}
$minimum_wordpress = $metadata['requires'];
$release = [ 'tag_name' => 'v__FUTURE_VERSION__', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-11-13T12:00:00Z', 'html_url' => U\REPOSITORY . '/releases/tag/v__FUTURE_VERSION__', 'body' => 'Synthetic future release used only in isolated testing.', 'assets' => [] ];
foreach ( [ 'zip', 'json' ] as $extension ) { $release['assets'][] = [ 'name' => U\SLUG . '-__FUTURE_VERSION__.' . $extension, 'state' => 'uploaded', 'browser_download_url' => U\asset_url( '__FUTURE_VERSION__', $extension ) ]; }
$release['assets'][0]['digest'] = 'sha256:' . $metadata['sha256'];
$tampered = false; $requests = [];
$mock = static function( $pre, $args, $url ) use ( &$tampered, &$requests, $release, &$metadata, $zip ) {
    $requests[] = $url;
    $body = null;
    if ( $url === U\API . 'latest' || $url === U\API . 'tags/v__FUTURE_VERSION__' ) { $body = wp_json_encode( $release ); }
    elseif ( $url === U\asset_url( '__FUTURE_VERSION__', 'json' ) ) { $body = wp_json_encode( $metadata ); }
    elseif ( $url === U\asset_url( '__FUTURE_VERSION__', 'zip' ) ) { $body = $tampered ? 'incorrect bytes' : file_get_contents( $zip ); }
    elseif ( str_contains( $url, 'api.wordpress.org/plugins/update-check/' ) ) { $body = '{"plugins":{},"no_update":{},"translations":[]}'; }
    if ( $body === null ) { return new WP_Error( 'fixture_network_disabled', 'External requests are disabled for this isolated updater test.' ); }
    if ( ! empty( $args['stream'] ) ) { file_put_contents( $args['filename'], $body ); $body = ''; }
    return [ 'headers' => [], 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => $body, 'cookies' => [] ];
};
add_filter( 'pre_http_request', $mock, 10, 3 );
delete_transient( U\CACHE . 'latest' ); delete_transient( U\CACHE . '__FUTURE_VERSION__' );
// Earlier integration cases can leave the optional bridge disabled. This installation
// scenario exercises an administrator who has enabled it on the bound fixture site.
if ( 'install' === $phase && function_exists( 'ChurchWebsiteConnector\UpdateTools\install' ) ) {
	$bridge_settings = ChurchWebsiteConnector\settings();
	$bridge_settings['generatepress_bridge'] = true;
	update_option( ChurchWebsiteConnector\SETTINGS, $bridge_settings );
}
$settings_before = get_option( ChurchWebsiteConnector\SETTINGS );
$roles_before = wp_roles()->roles;
$grants_before = get_option( ChurchWebsiteConnector\UsedCss\GRANTEE );
$auto_before = get_site_option( 'auto_update_plugins', [] );
$active_before = get_option( 'active_plugins' );
$plugin = 'church-website-connector/church-website-connector.php';
if ( 'mcp_checks' === $phase ) {
	$site = ChurchWebsiteConnector\bound_site();
	$input = array( 'site_url' => $site );
	$selected = $input + array( 'version' => '__FUTURE_VERSION__' );
	$settings = $settings_before;
	$settings['generatepress_bridge'] = true;
	update_option( ChurchWebsiteConnector\SETTINGS, $settings );
	$provider = new class() {};
	class_alias( get_class( $provider ), 'GeneratePress_AI_MCP' );
	class_alias( get_class( $provider ), 'GeneratePress_AI_OAuth' );
	define( 'GENERATEPRESS_AI_VERSION', '1.0.0' );
	$check = wp_get_ability( 'church-connector/check-connector-update' );
	$install = wp_get_ability( 'church-connector/install-connector-update' );
	$ids = apply_filters( 'generatepress_ai_mcp_ability_ids', array() );
	updater_check( $check && $install && in_array( $check->get_name(), $ids, true ) && in_array( $install->get_name(), $ids, true ), 'Both native tools are discovered through the GeneratePress allowlist' );
	wp_set_current_user( 0 );
	updater_check( is_wp_error( $check->execute( $input ) ) && is_wp_error( $install->execute( $selected ) ), 'Signed-out account cannot check or install' );
	$editor = wp_insert_user( array( 'user_login' => 'connector-mcp-update-editor', 'role' => 'editor', 'user_pass' => 'test-only' ) );
	wp_set_current_user( $editor );
	updater_check( is_wp_error( $check->execute( $input ) ) && is_wp_error( $install->execute( $selected ) ), 'Editor cannot check or install' );
	wp_get_current_user()->add_cap( 'manage_options' );
	updater_check( is_wp_error( $check->execute( $input ) ) && is_wp_error( $install->execute( $selected ) ), 'Manage options alone does not authorise either action' );
	wp_set_current_user( 1 );
	$wrong = array( 'site_url' => 'https://other.example' );
	updater_check( is_wp_error( $check->execute( $wrong ) ) && is_wp_error( $install->execute( $wrong + array( 'version' => '__FUTURE_VERSION__' ) ) ), 'Both tools reject the wrong bound site' );
	updater_check( is_wp_error( $install->execute( $input ) ) && is_wp_error( $check->execute( $selected ) ) && is_wp_error( $install->execute( $selected + array( 'package' => '/tmp/example.zip' ) ) ), 'Check cannot request installation and installer takes only the exact site and version' );
	updater_check( empty( $requests ), 'Denied operations do not contact GitHub' );
	$settings['generatepress_bridge'] = false;
	update_option( ChurchWebsiteConnector\SETTINGS, $settings );
	updater_check( is_wp_error( $check->execute( $input ) ) && is_wp_error( $install->execute( $selected ) ), 'Disabling the bridge invalidates already discovered tools' );
	$settings['generatepress_bridge'] = true;
	update_option( ChurchWebsiteConnector\SETTINGS, $settings );
	$updates = (object) array( 'last_checked' => 123, 'response' => array( 'other/keep.php' => (object) array( 'new_version' => '2.0.0' ) ) );
	set_site_transient( 'update_plugins', $updates );
	$first = $check->execute( $input );
	$second = $check->execute( $input );
	updater_check( $first === $second && 'available' === $first['status'] && '__CURRENT_VERSION__' === $first['installed_version'] && '__FUTURE_VERSION__' === $first['version'] && $site === $first['site_url'], 'Check returns the exact website, installed version and fresh release' );
	updater_check( 2 === count( array_keys( $requests, U\API . 'latest', true ) ) && ! in_array( U\asset_url( '__FUTURE_VERSION__', 'zip' ), $requests, true ), 'Two manual checks bypass the cache and never download a ZIP' );
	$stored = get_site_transient( 'update_plugins' );
	updater_check( 123 === $stored->last_checked && '2.0.0' === $stored->response['other/keep.php']->new_version && $auto_before === get_site_option( 'auto_update_plugins', array() ), 'Check preserves other offers, schedule and the persistent preference' );
	$wrong_version = $install->execute( $input + array( 'version' => '__CURRENT_VERSION__' ) );
	updater_check( is_wp_error( $wrong_version ) && 'church_connector_update_changed' === $wrong_version->get_error_code(), 'A changed or unselected release is not installed' );
	WP_Upgrader::create_lock( 'auto_updater' );
	$busy = $install->execute( $selected );
	WP_Upgrader::release_lock( 'auto_updater' );
	updater_check( is_wp_error( $busy ) && 'church_connector_update_busy' === $busy->get_error_code(), 'Concurrent automatic update holds the native lock' );
	$offline = static fn() => new WP_Error( 'fixture_offline', 'GitHub unavailable in fixture.' );
	add_filter( 'pre_http_request', $offline, 20 );
	$stale = $install->execute( $selected );
	remove_filter( 'pre_http_request', $offline, 20 );
	updater_check( is_wp_error( $stale ) && 'church_connector_release_unavailable' === $stale->get_error_code(), 'Installation requires a successful fresh GitHub response even with a cached offer' );
	$required_php = $metadata['requires_php'];
	$metadata['requires_php'] = '99.0';
	$blocked = $install->execute( $selected );
	updater_check( 'incompatible' === $blocked['status'] && ! in_array( U\asset_url( '__FUTURE_VERSION__', 'zip' ), $requests, true ), 'Incompatible release cannot start a package download' );
	$metadata['requires_php'] = $required_php;
	$tampered = true;
	$damaged = $install->execute( $selected );
	updater_check( is_wp_error( $damaged ) && 'church_connector_package_integrity' === $damaged->get_error_code(), 'The MCP install rejects a mismatched ZIP checksum through the real WordPress upgrader' );
	updater_check( '__CURRENT_VERSION__' === get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin, false, false )['Version'] && is_plugin_active( $plugin ), 'All checks and refusals preserve installed files and activation' );
	// Exercise the native policy with synthetic version metadata and no vendor plugin.
	define( 'WP_ROCKET_VERSION', '3.24.3' );
	$rocket_file = ChurchWebsiteConnector\RocketUpdates\PLUGIN;
	$active = static fn( $plugins ) => array_merge( $plugins, array( $rocket_file ) );
	add_filter( 'option_active_plugins', $active );
	add_filter( 'wp_doing_cron', '__return_true' );
	$vendor_block = static fn( $choice, $item ) => $rocket_file === $item->plugin ? false : $choice;
	add_filter( 'auto_update_plugin', $vendor_block, 10, 2 );
	foreach ( array( '3.24.5' => true, '3.24.5.1' => true, '3.25.0' => false, '3.25.1' => false, '4.24.4' => false, '3.24.5-beta' => false, '3.24.2' => false ) as $target => $expected ) {
		$item = (object) array( 'plugin' => $rocket_file, 'new_version' => $target );
		updater_check( $expected === apply_filters( 'auto_update_plugin', false, $item ), 'WP Rocket patch decision for ' . $target );
	}
	remove_filter( 'auto_update_plugin', $vendor_block, 10 );
	remove_filter( 'wp_doing_cron', '__return_true' );
	remove_filter( 'option_active_plugins', $active );
	update_option( ChurchWebsiteConnector\SETTINGS, $settings_before );
	file_put_contents( '/reports/connector-update-tools.json', wp_json_encode( array( 'checks' => $checks ) ) );
	return;
}
if ( 'reject_header' === $phase ) {
	delete_site_transient( 'update_plugins' );
	wp_update_plugins();
	$wrong_header = static function ( $source ) {
		$main = trailingslashit( $source ) . U\SLUG . '.php';
		file_put_contents( $main, str_replace( 'Version: __FUTURE_VERSION__', 'Version: __CURRENT_VERSION__', file_get_contents( $main ) ) );
		return $source;
	};
	add_filter( 'upgrader_source_selection', $wrong_header, 20 );
	$source_guard = null;
	$observe_source = static function ( $value ) use ( &$source_guard ) { $source_guard = $value; return $value; };
	add_filter( 'upgrader_source_selection', $observe_source, PHP_INT_MAX );
	$offer = get_site_transient( 'update_plugins' )->response[ $plugin ];
	update_site_option( 'auto_update_plugins', array_values( array_unique( array_merge( (array) $auto_before, [ $plugin ] ) ) ) );
	$header_result = ( new WP_Automatic_Updater() )->update( 'plugin', $offer );
	update_site_option( 'auto_update_plugins', $auto_before );
	updater_check( true !== $header_result && is_wp_error( $source_guard ) && 'church_connector_package_version' === $source_guard->get_error_code(), 'A verified ZIP with the wrong unpacked header is refused' );
	file_put_contents( '/reports/rejected-update-header', '__CURRENT_VERSION__' );
	return; // Core completes its rollback at shutdown before the next request retries.
}
updater_check( '__CURRENT_VERSION__' === file_get_contents( '/reports/rejected-update-header' ) && '__CURRENT_VERSION__' === ChurchWebsiteConnector\VERSION && '__CURRENT_VERSION__' === get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin )['Version'], 'A fresh request still loads the previous plugin after the rejected update' );
require_once ABSPATH.'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH.'wp-admin/includes/screen.php';
require_once ABSPATH.'wp-admin/includes/class-wp-list-table.php';
require_once ABSPATH.'wp-admin/includes/class-wp-plugins-list-table.php';
set_current_screen('plugins');
function connector_plugin_row(){
 global $status,$page,$s,$totals;$status='all';$page=1;$s='';$totals=[];
 $table=new WP_Plugins_List_Table(['screen'=>'plugins']);$table->prepare_items();
 foreach($table->items as $file=>$data){if($file===U\plugin_file()){ob_start();$table->single_row([$file,$data]);return ob_get_clean();}}
 throw new RuntimeException('Connector missing from native plugin list');
}
$empty_updates=(object)['last_checked'=>time(),'checked'=>[],'response'=>[],'no_update'=>[]];
set_site_transient('update_plugins',$empty_updates);
update_site_option('auto_update_plugins',[$plugin,'other/keep.php']);
remove_filter('all_plugins','ChurchWebsiteConnector\\Updates'.'\\supported_plugin');
$before_fix=connector_plugin_row();
updater_check(!str_contains($before_fix,'toggle-auto-update'),'Reproduced missing native control without update information');
add_filter('all_plugins','ChurchWebsiteConnector\\Updates\\supported_plugin');
$html=connector_plugin_row();
updater_check( str_contains( $html, '<strong>ChurchWeb Connector</strong>' ) && $plugin === U\plugin_file() && 'https://github.com/krystoflp/church-website-connector' === get_plugins()[ $plugin ]['UpdateURI'], 'Installed Plugins shows ChurchWeb Connector under the original plugin file and update source' );
updater_check(str_contains($html,'Disable auto-updates')&&str_contains($html,'data-wp-action="disable"'),'Native plugin row offers disabling before a successful GitHub check');
updater_check(empty(get_site_transient('update_plugins')->response)&&empty(get_site_transient('update_plugins')->no_update),'Displaying the control does not invent release offers');
update_site_option('auto_update_plugins',['other/keep.php']);$html=connector_plugin_row();
updater_check(str_contains($html,'Enable auto-updates')&&str_contains($html,'data-wp-action="enable"'),'Native plugin row offers enabling after preference is disabled');
updater_check(get_site_option('auto_update_plugins')===['other/keep.php'],'Rendering never restores default or changes another plugin preference');
$force_off=static fn($decision,$item)=>($item->plugin??'')===$plugin?false:$decision;add_filter('auto_update_plugin',$force_off,20,2);$html=connector_plugin_row();
updater_check(!str_contains($html,'toggle-auto-update')&&str_contains($html,'Auto-updates disabled'),'Native per-plugin policy still controls availability');remove_filter('auto_update_plugin',$force_off,20);
update_site_option('auto_update_plugins',$auto_before);

// Check the actual top-level menu and load hook.
ChurchWebsiteConnector\admin_menu();
$entries = array_filter( $GLOBALS['menu'], static fn( $row ) => U\SLUG === $row[2] );
$entry = reset( $entries );
updater_check( 1 === count( $entries ) && 'ChurchWeb' === $entry[0] && 'manage_options' === $entry[1], 'Single administrator ChurchWeb menu' );
updater_check( ! in_array( U\SLUG, array_column( $GLOBALS['submenu']['options-general.php'] ?? array(), 2 ), true ), 'No duplicate under Settings' );
updater_check( in_array( 'churchweb-attribution', array_column( $GLOBALS['submenu'][ U\SLUG ], 2 ), true ), 'Attribution submenu' );
updater_check( str_contains( ChurchWebsiteConnector\plugin_links( array() )[0], 'admin.php?page=church-website-connector' ), 'Installed Plugins links to ChurchWeb' );
$settings_load = 'load-' . get_plugin_page_hookname( U\SLUG, '' );
updater_check( 'load-toplevel_page_church-website-connector' === $settings_load, 'The fixture dispatches the native ChurchWeb page load hook' );

function installed_connector_row() {
    ob_start();
    ChurchWebsiteConnector\Maintenance\render_summary( ChurchWebsiteConnector\connection_status() );
    $summary = ob_get_clean();
    if ( ! preg_match( '~<tr><th scope="row">Installed connector</th><td>(.*?)</td></tr>~s', $summary, $row ) ) {
        throw new RuntimeException( 'Installed connector status row missing from settings' );
    }
    return $row[1];
}

delete_option( U\CHECK_STATUS );
delete_transient( U\CACHE . 'latest' );
$requests_before = count( $requests );
do_action( 'load-settings_page_unrelated' );
ChurchWebsiteConnector\mcp_connection_status();
ChurchWebsiteConnector\Maintenance\diagnostic_report();
updater_check( str_contains( installed_connector_row(), 'cwc-status-yellow' ) && count( $requests ) === $requests_before, 'An unchecked version is unconfirmed; rendering summaries, diagnostics and unrelated screens does not poll GitHub' );
foreach ( [ 'manage_options', 'update_plugins' ] as $denied_cap ) {
    $deny_cap = static function( $caps ) use ( $denied_cap ) { $caps[ $denied_cap ] = false; return $caps; };
    add_filter( 'user_has_cap', $deny_cap );
    do_action( $settings_load );
    remove_filter( 'user_has_cap', $deny_cap );
    updater_check( count( $requests ) === $requests_before && false === get_option( U\CHECK_STATUS ), 'Settings cannot start a release lookup without ' . $denied_cap );
}

$other_updates = clone $empty_updates;
$other_updates->response['other/keep.php'] = (object) [ 'new_version' => '8.0' ];
$other_updates->translations = [ [ 'slug' => 'other', 'language' => 'en_GB' ] ];
set_site_transient( 'update_plugins', $other_updates );
$reference_updates = serialize( get_site_transient( 'update_plugins' ) );
update_site_option( 'auto_update_plugins', [ 'other/keep.php' ] );
do_action( $settings_load );
$row = installed_connector_row();
updater_check( [ U\API . 'latest', U\asset_url( '__FUTURE_VERSION__', 'json' ) ] === array_slice( $requests, $requests_before ), 'First authorised settings load checks only the stable release and its metadata' );
updater_check( str_contains( $row, 'cwc-status-yellow' ) && str_contains( $row, 'Update available' ) && str_contains( $row, '__CURRENT_VERSION__' ) && str_contains( $row, '__FUTURE_VERSION__' ), 'A newer stable release makes the installed version amber and names both versions' );
$requests_before = count( $requests );
do_action( $settings_load );
updater_check( count( $requests ) === $requests_before && get_option( '_transient_timeout_' . U\CACHE . 'latest' ) >= time() + 12 * HOUR_IN_SECONDS - 10, 'Repeated settings loads share the successful 12-hour release cache' );
delete_transient( U\CACHE . 'latest' );
do_action( $settings_load );
updater_check( count( $requests ) === $requests_before, 'A successful check limits page refreshes even if the release transient is evicted early' );
updater_check( serialize( get_site_transient( 'update_plugins' ) ) === $reference_updates && get_option( ChurchWebsiteConnector\SETTINGS ) === $settings_before && get_site_option( 'auto_update_plugins', [] ) === [ 'other/keep.php' ], 'Checking with automatic updates off preserves other offers, translations, schedule, settings and update preferences' );

$saved_check = get_option( U\CHECK_STATUS );
foreach ( [ '__CURRENT_VERSION__', '0.1.0' ] as $known_stable ) {
    update_option( U\CHECK_STATUS, array_merge( $saved_check, [ 'latest' => $known_stable ] ) );
    $row = installed_connector_row();
    updater_check( str_contains( $row, 'cwc-status-green' ) && str_contains( $row, '__CURRENT_VERSION__' ) && ! str_contains( $row, 'Update available' ), 'A verified equal or older release does not call for an update: ' . $known_stable );
}
$aged_check = $saved_check;
$aged_check['last_success'] = time() - 12 * HOUR_IN_SECONDS - 1;
$aged_check['last_attempt'] = $aged_check['last_success'];
update_option( U\CHECK_STATUS, $aged_check );
updater_check( str_contains( installed_connector_row(), 'cwc-status-yellow' ) && str_contains( installed_connector_row(), '__FUTURE_VERSION__' ) && ! str_contains( installed_connector_row(), 'Update available' ), 'Stale successful evidence retains a warning without claiming a newly confirmed update' );

$offline = static fn( $response, $args, $url ) => U\API . 'latest' === $url ? new WP_Error( 'offline', 'Fixture outage' ) : $response;
add_filter( 'pre_http_request', $offline, 20, 3 );
delete_transient( U\CACHE . 'latest' );
do_action( $settings_load );
$history = ChurchWebsiteConnector\Maintenance\update_status();
updater_check( count( $requests ) === $requests_before + 1 && 'failed' === $history['result'] && '__FUTURE_VERSION__' === $history['latest'] && str_contains( installed_connector_row(), 'cwc-status-yellow' ), 'On expiry, a failed lookup keeps the last known newer release and never shows the installed version as OK' );
do_action( $settings_load );
updater_check( count( $requests ) === $requests_before + 1 && get_option( '_transient_timeout_' . U\CACHE . 'latest' ) <= time() + 15 * MINUTE_IN_SECONDS && get_option( '_transient_timeout_' . U\CACHE . 'latest' ) >= time() + 15 * MINUTE_IN_SECONDS - 10, 'A failed check is cached for 15 minutes across page loads' );
delete_transient( U\CACHE . 'latest' );
do_action( $settings_load );
updater_check( count( $requests ) === $requests_before + 1, 'Eviction of the failed release transient does not start another page check during the backoff' );
remove_filter( 'pre_http_request', $offline, 20 );
$history['last_attempt'] = time() - 15 * MINUTE_IN_SECONDS - 1;
update_option( U\CHECK_STATUS, $history );
do_action( $settings_load );
updater_check( count( $requests ) === $requests_before + 3 && 'success' === ChurchWebsiteConnector\Maintenance\update_status()['result'], 'The settings screen retries automatically when the failure cache expires' );

delete_option( U\CHECK_STATUS );
$listed = clone $other_updates;
$listed->response[$plugin] = (object) [ 'id' => U\REPOSITORY, 'new_version' => '__FUTURE_VERSION__' ];
set_site_transient( 'update_plugins', $listed );
$row = installed_connector_row();
updater_check( str_contains( $row, 'cwc-status-yellow' ) && str_contains( $row, 'Update listed' ) && str_contains( $row, '__FUTURE_VERSION__' ), 'An official WordPress offer remains visible even when the saved release history is missing' );
$listed->response[$plugin]->id = 'https://other.example/another-plugin';
set_site_transient( 'update_plugins', $listed );
updater_check( ! str_contains( installed_connector_row(), '__FUTURE_VERSION__' ) && count( $requests ) === $requests_before + 3, 'An unrelated source cannot supply the displayed update version' );
update_site_option( 'auto_update_plugins', $auto_before );
delete_transient( U\CACHE . 'latest' );

updater_check( get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin )['UpdateURI'] === U\REPOSITORY, 'Plugin header selects exact GitHub update source' );
delete_site_transient( 'update_plugins' ); wp_update_plugins();
$updates = get_site_transient( 'update_plugins' );
updater_check( isset( $updates->response[ $plugin ] ) && $updates->response[ $plugin ]->new_version === '__FUTURE_VERSION__', 'Core update check discovers a newer published release' );
$offer = $updates->response[ $plugin ];
updater_check( $offer->package === U\asset_url( '__FUTURE_VERSION__', 'zip' ) && $offer->requires_php === '8.5' && $offer->requires === $minimum_wordpress, 'Core receives exact package and compatibility requirements' );
updater_check( ! isset( $offer->autoupdate ), 'Offer does not force automatic updates' );
updater_check( get_option( ChurchWebsiteConnector\SETTINGS ) === $settings_before && get_site_option( 'auto_update_plugins', [] ) === $auto_before, 'Update discovery preserves settings and automatic update preferences' );
// Exercise the immediate check with real WordPress permissions, nonces and transients.
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST['_wpnonce'] = wp_create_nonce( 'church_connector_check_updates' );
$updates->response['other/other.php'] = (object) [ 'new_version' => '9.0' ];
$updates->translations = [ [ 'slug' => 'other', 'language' => 'en_GB' ] ];
set_site_transient( 'update_plugins', $updates );
$unchanged_last_checked = $updates->last_checked;
set_transient( U\CACHE . 'latest', [], 12 * HOUR_IN_SECONDS );
$request_count = count( $requests );
$manual = U\check_now();
updater_check( $manual === [ 'status' => 'available', 'version' => '__FUTURE_VERSION__' ] && count( $requests ) === $request_count + 2, 'Manual nonce-protected check bypasses cache and recent core check' );
$updates = get_site_transient( 'update_plugins' );
updater_check( $updates->response[$plugin]->new_version === '__FUTURE_VERSION__' && $updates->response[$plugin]->package === $offer->package, 'Manual refresh offers exact verified release in native WordPress updates' );
updater_check( $updates->response['other/other.php']->new_version === '9.0' && $updates->translations === [ [ 'slug' => 'other', 'language' => 'en_GB' ] ] && $updates->last_checked === $unchanged_last_checked, 'Unrelated plugin information and schedule survive manual check' );
updater_check( get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin )['Version'] === '__CURRENT_VERSION__' && get_option( ChurchWebsiteConnector\SETTINGS ) === $settings_before && get_site_option( 'auto_update_plugins', [] ) === $auto_before, 'Manual check does not install, save settings or alter update policy' );
$_POST['_wpnonce'] = 'wrong'; $request_count = count( $requests );
updater_check( U\check_now()->get_error_code() === 'church_connector_update_nonce' && count( $requests ) === $request_count, 'Invalid native nonce denied before HTTP' );
$_POST['_wpnonce'] = wp_create_nonce( 'church_connector_check_updates' ); $_SERVER['REQUEST_METHOD'] = 'GET';
updater_check( U\check_now()->get_error_code() === 'church_connector_update_request', 'GET denied even with valid native nonce' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$editor = wp_insert_user( [ 'user_login' => 'updater-editor', 'user_pass' => 'local-fixture-only', 'role' => 'editor' ] );
wp_set_current_user( $editor );
updater_check( U\check_now()->get_error_code() === 'church_connector_update_denied', 'Editor cannot check updates' );
ob_start(); U\render_notice(); U\render_check(); $hidden = ob_get_clean();
updater_check( $hidden === '', 'Update control hidden from users without update permissions' );
wp_set_current_user( 1 ); $_POST['_wpnonce'] = wp_create_nonce( 'church_connector_check_updates' );
set_transient( 'church_connector_update_notice_1', $manual, 120 );
ob_start(); U\render_notice(); U\render_check(); $html = ob_get_clean();
updater_check( str_contains( $html, 'Check for updates now' ) && str_contains( $html, 'name="_wpnonce"' ) && str_contains( $html, 'method="post"' ) && str_contains( $html, 'Version __FUTURE_VERSION__ is available' ), 'Settings control renders native POST, nonce and available result' );
updater_check( get_transient( 'church_connector_update_notice_1' ) === false, 'Result notice consumed once for current user' );
// Reproduce the refreshed settings page for every update-check outcome.
foreach ( [
    'available' => [ 'notice-warning', 'Version __FUTURE_VERSION__ is available.' ],
    'current' => [ 'notice-success', 'You are up to date.' ],
    'ahead' => [ 'notice-success', 'Your installed connector is newer' ],
    'incompatible' => [ 'notice-warning', 'it requires a newer WordPress or PHP version' ],
    'failed' => [ 'notice-error', 'The update check failed.' ],
    'offer_not_saved' => [ 'notice-warning', 'WordPress could not retain the matching result' ],
] as $notice_status => [ $notice_type, $notice_text ] ) {
    set_transient( 'church_connector_update_notice_1', [ 'status' => $notice_status, 'version' => '__FUTURE_VERSION__' ], 120 );
    ob_start(); ChurchWebsiteConnector\admin_page(); $page = ob_get_clean();
    $heading_end = strpos( $page, '</h1>' ); $result_at = strpos( $page, $notice_text ); $intro_at = strpos( $page, 'Connect your assistant to this website' );
    updater_check( $heading_end !== false && $result_at !== false && $intro_at !== false && $heading_end < $result_at && $result_at < $intro_at && str_contains( substr($page,$heading_end,$intro_at-$heading_end), $notice_type ), 'Refreshed page shows ' . $notice_status . ' notice immediately after heading' );
    updater_check( substr_count($page,$notice_text) === 1 && strpos($page,'id="cwc-update-check"') < strpos($page,'Check for updates now') && get_transient('church_connector_update_notice_1') === false, 'Result shown once at top; button remains under Automatic updates' );
}
$http_failure = static function( $pre, $args, $url ) { return $url === U\API . 'latest' ? new WP_Error('offline','Fixture outage') : $pre; };
add_filter( 'pre_http_request', $http_failure, 20, 3 );
$before_failure = serialize( get_site_transient('update_plugins') );
updater_check( is_wp_error( U\check_now() ) && serialize( get_site_transient('update_plugins') ) === $before_failure, 'GitHub failure preserves cached WordPress offers' );
$old_updates = get_site_transient( 'update_plugins' );
$expired = clone $old_updates;
$expired->last_checked = 0;
set_site_transient( 'update_plugins', $expired );
wp_update_plugins();
updater_check( ( get_site_transient( 'update_plugins' )->response[$plugin]->new_version ?? null ) === '__FUTURE_VERSION__', 'Native scheduled refresh retains a recently verified connector offer during a GitHub outage' );
$expired_history = get_option( U\CHECK_STATUS );
$expired_history['last_success'] = time() - 25 * HOUR_IN_SECONDS;
update_option( U\CHECK_STATUS, $expired_history );
updater_check( false === U\update_offer( false, array( 'UpdateURI' => U\REPOSITORY ), $plugin, array() ), 'An outage cannot continue offering a result more than 24 hours old' );
set_site_transient( 'update_plugins', $old_updates );
remove_filter( 'pre_http_request', $http_failure, 20 );
$omit_offer = static function ( $updates ) use ( $plugin ) {
    unset( $updates->response[ $plugin ] );
    return $updates;
};
add_filter( 'pre_set_site_transient_update_plugins', $omit_offer );
updater_check( 'offer_not_saved' === U\check_now()['status'] && ! isset( get_site_transient( 'update_plugins' )->response[$plugin] ), 'A checked release cannot report a retained WordPress offer when another update manager removed it' );
remove_filter( 'pre_set_site_transient_update_plugins', $omit_offer );
$wrong_url = static function ( $updates ) use ( $plugin ) {
    $updates->response[ $plugin ]->package = U\asset_url( '__CURRENT_VERSION__', 'zip' );
    return $updates;
};
add_filter( 'pre_set_site_transient_update_plugins', $wrong_url );
updater_check( 'offer_not_saved' === U\check_now()['status'], 'A genuine official package for a different version is refused during the update check' );
$installer = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
$download_guard = null;
$observe_download = static function ( $value ) use ( &$download_guard ) { $download_guard = $value; return $value; };
add_filter( 'upgrader_pre_download', $observe_download, PHP_INT_MAX );
$wrong_result = $installer->upgrade( $plugin, [ 'clear_update_cache' => false ] );
remove_filter( 'upgrader_pre_download', $observe_download, PHP_INT_MAX );
updater_check( true !== $wrong_result && is_wp_error( $download_guard ) && 'church_connector_package_release' === $download_guard->get_error_code() && '__CURRENT_VERSION__' === get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin )['Version'], 'The native upgrader refuses an older official ZIP before touching the installed plugin' );
remove_filter( 'pre_set_site_transient_update_plugins', $wrong_url );
U\check_now();
// Cached exact-version data cannot conceal a changed or incompatible latest release.
$metadata['requires_php'] = '99.0';
updater_check( U\check_now()['status'] === 'incompatible' && get_site_transient('update_plugins')->response[$plugin]->disable_autoupdate, 'Manual check re-fetches metadata and reports incompatible update' );
$metadata['requires_php'] = '8.5';
U\check_now();
$updates = get_site_transient('update_plugins'); unset( $updates->response['other/other.php'] ); $updates->translations = []; set_site_transient('update_plugins',$updates);
$details = plugins_api( 'plugin_information', (object) [ 'slug' => U\SLUG ] );
updater_check( ! is_wp_error( $details ) && 'ChurchWeb Connector' === $details->name && 'church-website-connector' === $details->slug && $details->version === '__FUTURE_VERSION__', 'Native version details use GitHub release metadata' );
update_site_option( 'auto_update_plugins', array_values( array_diff( (array) $auto_before, [ $plugin ] ) ) );
$automatic = new WP_Automatic_Updater();
updater_check( $automatic->should_update( 'plugin', $offer, WP_PLUGIN_DIR ) === false, 'Core refuses automatic installation without administrator opt-in' );
update_site_option( 'auto_update_plugins', array_values( array_unique( array_merge( (array) $auto_before, [ $plugin ] ) ) ) );
updater_check( $automatic->should_update( 'plugin', $offer, WP_PLUGIN_DIR ) === true, 'Core permits automatic installation after administrator opt-in' );
$unsupported = clone $offer; $unsupported->requires_php = '99.0';
updater_check( $automatic->should_update( 'plugin', $unsupported, WP_PLUGIN_DIR ) === false, 'Core blocks incompatible PHP requirements' );
$metadata['requires'] = '99.0';
delete_transient( U\CACHE . 'latest' ); delete_transient( U\CACHE . '__FUTURE_VERSION__' );
$unsupported = (object) U\update_offer( false, [ 'UpdateURI' => U\REPOSITORY ], $plugin, [] ); $unsupported->plugin = $plugin;
updater_check( $automatic->should_update( 'plugin', $unsupported, WP_PLUGIN_DIR ) === false, 'Updater disables automatic installation for incompatible WordPress requirements' );
updater_check( U\verified_download( false, $offer->package, null, [] )->get_error_code() === 'church_connector_package_requirements', 'Incompatible release is also blocked before download' );
$metadata['requires'] = $minimum_wordpress;
delete_transient( U\CACHE . 'latest' ); delete_transient( U\CACHE . '__FUTURE_VERSION__' );
$tampered = true;
$bad = apply_filters( 'upgrader_pre_download', false, $offer->package, null, [ 'plugin' => $plugin ] );
updater_check( is_wp_error( $bad ) && $bad->get_error_code() === 'church_connector_package_integrity', 'Native download hook rejects changed package bytes' );
updater_check( get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin )['Version'] === '__CURRENT_VERSION__', 'Rejected package leaves installed version intact' );
$tampered = false;
$mirror = 'https://mirror.example/cache/connector.zip';
updater_check( $zip === U\verified_download( $zip, $mirror, null, array( 'plugin' => $plugin ) ), 'A mirrored connector update can use a previously downloaded file matching the official release hash' );
$bad_mirror = wp_tempnam( 'connector-mirror-test' );
file_put_contents( $bad_mirror, 'incomplete fixture' );
updater_check( 'church_connector_package_integrity' === U\verified_download( $bad_mirror, $mirror, null, array( 'plugin' => $plugin ) )->get_error_code() && is_file( $bad_mirror ), 'An altered package from an update cache is refused and caller-owned files are preserved' );
updater_check( $bad_mirror === U\verified_download( $bad_mirror, $mirror, null, array( 'plugin' => 'other/other.php' ) ), 'An unrelated mirrored plugin remains the responsibility of its own updater' );
updater_check( $zip === U\verified_download( false, $zip, null, array( 'plugin' => $plugin ) ), 'A directly supplied local package path from a managed update cache gets the same checksum verification' );
$late_mirror = static fn() => $bad_mirror;
add_filter( 'upgrader_pre_download', $late_mirror, 98 );
$filtered = apply_filters( 'upgrader_pre_download', false, $mirror, null, array( 'plugin' => $plugin ) );
remove_filter( 'upgrader_pre_download', $late_mirror, 98 );
updater_check( is_wp_error( $filtered ) && 'church_connector_package_integrity' === $filtered->get_error_code(), 'A later-priority download manager still passes through the final checksum check' );
wp_delete_file( $bad_mirror );
$expected_preferences = get_site_option( 'auto_update_plugins', array() );
if ( function_exists( 'ChurchWebsiteConnector\UpdateTools\install' ) ) {
	$install = wp_get_ability( 'church-connector/install-connector-update' );
	$selected = array( 'site_url' => ChurchWebsiteConnector\bound_site(), 'version' => '__FUTURE_VERSION__' );
	// Exercise the administrator action outside cron with scheduled auto-updates disabled.
	add_filter( 'wp_doing_cron', '__return_false' );
	$expected_preferences = array( 'another/plugin.php' );
	update_site_option( 'auto_update_plugins', $expected_preferences );
	$result = $install->execute( $selected );
	updater_check( ! is_wp_error( $result ) && 'installed' === $result['status'] && '__FUTURE_VERSION__' === $result['installed_version'], 'MCP installs the selected stable release with the native upgrader' . ( is_wp_error( $result ) ? ': ' . $result->get_error_message() : '' ) );
	updater_check( $expected_preferences === get_site_option( 'auto_update_plugins' ), 'Immediate installation preserves disabled scheduling and other plugin preferences' );
	remove_filter( 'wp_doing_cron', '__return_false' );
} else {
	// The real previous release uses its existing WordPress updater to acquire the MCP tools.
	$upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
	updater_check( true === $upgrader->upgrade( $plugin, array( 'clear_update_cache' => false ) ), 'Native WordPress upgrader installs the verified candidate' );
}
updater_check( ! is_file( WP_PLUGIN_DIR . '/generatepress-ai/generatepress-ai.php' ), 'Unattended connector upgrade never installs GeneratePress AI' );
updater_check( get_option( 'church_connector_generatepress_setup', false ) === false && get_option( 'church_connector_generatepress_pair', false ) === false, 'Unattended upgrade creates no installer job or licence authorisation' );
updater_check( ! in_array( 'generatepress-ai/generatepress-ai.php', (array) get_site_option( 'auto_update_plugins', [] ), true ), 'Unattended upgrade does not opt an absent GeneratePress AI installation into updates' );
wp_clean_plugins_cache( false );
updater_check( get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin )['Version'] === '__FUTURE_VERSION__', 'Installed plugin header contains the new version' );
updater_check( get_option( ChurchWebsiteConnector\SETTINGS ) === $settings_before, 'Native upgrade preserves saved connection and feature choices' );
updater_check( wp_roles()->roles === $roles_before && get_option( ChurchWebsiteConnector\UsedCss\GRANTEE ) === $grants_before, 'Native upgrade preserves roles and recorded grants' );
updater_check( get_option( 'active_plugins' ) === $active_before, 'Native upgrade preserves active plugin list' );
updater_check( $expected_preferences === get_site_option( 'auto_update_plugins', array() ), 'Native upgrade preserves the original administrator and other plugin preferences' );
update_site_option( 'auto_update_plugins', $auto_before );
remove_filter( 'pre_http_request', $mock, 10 );
file_put_contents( '/reports/github-updates.json', wp_json_encode( [ 'checks' => $checks, 'source' => U\REPOSITORY, 'synthetic_future_version' => '__FUTURE_VERSION__', 'native_core_discovery' => true, 'native_auto_update_control_without_release_data' => true, 'existing_policy_and_preferences_preserved' => true, 'cached_settings_load' => true, 'installed_version_badge' => true, 'immediate_check' => true, 'immediate_check_only' => true, 'result_notice_at_top' => true, 'all_result_notice_types_verified' => true, 'immediate_failure_preserves_offers' => true, 'native_upgrade_completed' => true, 'tampered_package_rejected' => true, 'settings_and_grants_preserved' => true, 'administrator_opt_in_respected' => true, 'live_websites_contacted' => false ] ) );
echo 'WORDPRESS GITHUB UPDATER CHECKS PASSED ' . $checks;
