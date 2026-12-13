<?php
/** Portable setup authorisation and vendor-request boundary checks. No real credentials. */
namespace ChurchWebsiteConnector {
    function current_identity(): array { return $GLOBALS['identity']; }
    function is_bound(): bool { return $GLOBALS['bound']; }
}
namespace ChurchWebsiteConnector\RestTools {
    function conditional_delete(string $name, mixed $value): bool {
        if (($GLOBALS['options'][$name] ?? false) !== $value) return false;
        unset($GLOBALS['options'][$name]); return true;
    }
}
namespace {
    define('ABSPATH','/no-real-wordpress/');
    define('MINUTE_IN_SECONDS',60);
    class WP_Error {
        public function __construct(public $code,public $message='',public $data=null) {}
        public function get_error_code(){return $this->code;}
        public function get_error_message(){return $this->message;}
    }
    $options=[];$owner=1;$bound=true;$identity=['home'=>'https://church.example','wordpress'=>'https://church.example'];
    $capabilities=[1=>['manage_options'=>true,'install_plugins'=>true,'activate_plugins'=>true]];
    $file_mod_allowed=true;$requests=[];$response=[];$http_code=200;$checks=0;$routes=[];$hooks=[];$scheduled=['unrelated'=>true,'church_connector_expire_generatepress_pair'=>true];
    function __($text,$domain=''){return $text;}
    function add_action($hook,$callback,...$args){$GLOBALS['hooks'][$hook]=$callback;}
    function get_current_user_id(){return $GLOBALS['owner'];}
    function is_user_logged_in(){return $GLOBALS['owner']>0;}
    function user_can($id,$cap){return $GLOBALS['capabilities'][$id][$cap]??false;}
    function wp_is_file_mod_allowed($context){return $GLOBALS['file_mod_allowed'];}
    function get_option($name,$default=false){return $GLOBALS['options'][$name]??$default;}
    function wp_generate_uuid4(){return 'fixture-request';}
    function add_option($key,$value,...$args){
        if (isset($GLOBALS['options'][$key])) return false;
        $GLOBALS['options'][$key]=$value;
        return true;
    }
    function update_option($name,$value,...$args){$GLOBALS['options'][$name]=$value;return true;}
    function delete_option($name){unset($GLOBALS['options'][$name]);}
    function wp_unschedule_hook($hook){unset($GLOBALS['scheduled'][$hook]);}
    function rest_url($path){return 'https://church.example/wp-json/'.$path;}
    function is_wp_error($value){return $value instanceof WP_Error;}
    function get_bloginfo($field){return '7.1.4';}
    function wp_verify_nonce($nonce,$action){return $nonce==='fixture-nonce';}
    function wp_unslash($value){return stripslashes($value);}
    function untrailingslashit($url){return rtrim($url,'/');}
    function wp_safe_remote_post($url,$args){$GLOBALS['requests'][]=[$url,$args];return ['code'=>$GLOBALS['http_code'],'body'=>json_encode($GLOBALS['response'])];}
    function wp_tempnam($name){++$GLOBALS['temp_files'];return 'fixture-only.zip';}
    function wp_safe_remote_get($url,$args){
        $GLOBALS['downloads'][]=[$url,$args];
        return new WP_Error('stop_before_archive');
    }
    function remove_filter($hook,$callback){}
    function wp_delete_file($file){--$GLOBALS['temp_files'];}
    function wp_remote_retrieve_response_code($response){return $response['code'];}
    function wp_remote_retrieve_body($response){return $response['body'];}
    function register_rest_route($namespace,$route,$data){$GLOBALS['routes'][$namespace.$route]=$data;}
    function check($condition,$message){++$GLOBALS['checks'];if(!$condition)throw new \RuntimeException('FAILED: '.$message);}
    $source=dirname(__DIR__).'/church-website-connector/includes/generatepress-setup.php';
    if(!is_file($source))$source=dirname(__DIR__).'/includes/generatepress-setup.php';
    require $source;
    use ChurchWebsiteConnector\GeneratePressSetup as G;
    check(!isset($hooks['rest_api_init'],$hooks['admin_post_church_connector_pair_generatepress']), 'Helper route and authorisation action are no longer registered');
    check(!function_exists('ChurchWebsiteConnector\\GeneratePressSetup\\create_pairing') && !function_exists('ChurchWebsiteConnector\\GeneratePressSetup\\rest_setup'),'Helper issuing and consuming functions are removed');
    $options['church_connector_generatepress_pair']=['hash'=>'FAKE-HASH'];$options['native_licence']='DO-NOT-CHANGE';
    $owner=0;G\remove_legacy_authorisations();check(isset($options['church_connector_generatepress_pair']),'Anonymous cleanup rejected');$owner=1;
    G\remove_legacy_authorisations();G\remove_legacy_authorisations();
    check(!isset($options['church_connector_generatepress_pair'],$scheduled['church_connector_expire_generatepress_pair']),'Legacy authorisation and scheduled task are removed');
    check($options['native_licence']==='DO-NOT-CHANGE' && isset($scheduled['unrelated']) && !$requests,'Cleanup preserves unrelated data and never contacts the vendor');
    $origin='https://updates.generatepress.com';
    $downloads=[];$temp_files=0;
    $denied=[
        null, false, 443, [], '', 'http://updates.generatepress.com/a', '//updates.generatepress.com/a',
        'HTTPS://updates.generatepress.com/a', 'https://UPDATES.generatepress.com/a',
        'https://%75pdates.generatepress.com/a', $origin.'.example/a', $origin.'./a', $origin.'@other.example/a',
        'https://u:dummy@updates.generatepress.com/a', 'https://@updates.generatepress.com/a',
        $origin.':/a', $origin.':0443/a', $origin.':4430/a', $origin.':0/a', $origin.':80/a',
        $origin.':8443/a', $origin.':65536/a', $origin.':443@other.example/a', $origin.':443x/a',
        $origin.'/a#b', $origin.':443/a#', $origin.'/a b', $origin."/a\n", $origin."/a\0b", $origin."/a\x7f",
        $origin.'/a\\b', $origin.'/a%', $origin.':443/a?sig=%zz', $origin.'/café.zip',
    ];
    foreach($denied as $i=>$url){
        check(!G\package_url($url),'Invalid package rejected, case '.$i);
        $bad=G\install_release(['url'=>$url,'version'=>'1.0.0'],$identity);
        check(is_wp_error($bad)&&$bad->get_error_code()==='church_connector_gp_package_origin','Installer rechecks case '.$i);
    }
    check(!$downloads && !$temp_files,'Rejected addresses never reach the package client');
    check(G\package_url($origin.'/') && G\package_url($origin.':443/'),'Both approved origins accepted');
    check(G\package_url($origin.':443?token=FAKE'),'Query may immediately follow the authority');
    check(G\native_request_policy([], $origin.':443/')===[],'Package port exception does not change licensing');
    foreach(['1.0.0','1.0.1','1.0.999'] as $version)check(G\supported_version($version),'Reviewed version line accepted');
    foreach(['0.9.9','1.1.0','2.0.0','1.0.1-beta','evil'] as $version)check(!G\supported_version($version),'Unreviewed or unstable version rejected');
    $response=['slug'=>'generatepress-ai','new_version'=>'1.0.0','requires'=>'7.0','requires_php'=>'8.1','package'=>'https://updates.generatepress.com/?token=FAKE'];
    check(!is_wp_error(G\release('FAKE-LICENCE')),'Valid current metadata accepted');
    [$url,$args]=end($requests);check($url===G\STORE&&$args['body']['version']==='0.0.0'&&$args['body']['item_id']===2936664,'First-install fixed product request');
    check($args['sslverify']===true&&$args['redirection']===0&&$args['body']['url']==='https://church.example','HTTPS, no redirects and configured site');
    $good=$response;
    foreach(['',':443'] as $port){
        $signed=$origin.$port.'/caf%C3%A9.zip?sig=FAKE%2f%7e%2B+z&part=2&part=1&empty=&hash=%23';
        $response=$good;$response['package']=$signed;
        $release=G\release('FAKE-LICENCE');
        check(!is_wp_error($release)&&$release['url']===$signed,'Signed package survives metadata validation');
        $count=count($downloads);
        $stopped=G\install_release($release,$identity);
        check(is_wp_error($stopped)&&$stopped->get_error_code()==='church_connector_gp_download'
            && count($downloads)===$count+1 && !$temp_files,'One bounded attempt and cleanup');
        [$sent,$settings]=end($downloads);
        check($sent===$signed && $settings['sslverify']===true && $settings['redirection']===0
            && $settings['stream']===true && $settings['limit_response_size']===G\MAX_BYTES+1,
            'Safe HTTP receives the exact signed bytes with TLS verification and no redirects');
    }
    foreach([['slug','other'],['new_version','1.1.0'],['requires_php','99.0'],['requires','99.0'],['package','https://other.example/file.zip'],['package','']] as [$field,$value]){
        $response=$good;$response[$field]=$value;check(is_wp_error(G\release('FAKE-LICENCE')),'Invalid release metadata denied');
    }
    $http_code=302;check(is_wp_error(G\vendor_request('get_version','FAKE')),'Service redirects denied');$http_code=200;
    $before=count($requests);check(is_wp_error(G\vendor_request('deactivate_license','FAKE'))&&count($requests)===$before,'Setup cannot deactivate a licence');
    foreach(['invalid','missing','expired','disabled','revoked','no_activations_left','item_name_mismatch','site_inactive','license_unavailable','license_save_failed','SECRET-DO-NOT-ECHO'] as $reason)check(!str_contains(G\licence_failure($reason),'SECRET-DO-NOT-ECHO'),'Only safe fixed licence messages');
    $policy=G\native_request_policy(['redirection'=>5,'sslverify'=>false],rtrim(G\STORE,'/'));check($policy['redirection']===0&&$policy['sslverify']===true&&$policy['reject_unsafe_urls']===true,'Native licensing is constrained to verified HTTPS without redirects');
    check(G\native_request_policy(['keep'=>true],'https://other.example')===['keep'=>true],'Native policy does not change unrelated requests');
    $_SERVER['REQUEST_METHOD']='POST';
    $browser=['action'=>G\ADMIN_ACTION,'_wpnonce'=>'fixture-nonce','license_key'=>'FAKE-LICENCE'];
    $before=count($requests);
    foreach([['license_key',''],['license_key','wrong key!'],['license_key',[]],['_wpnonce','wrong'],['action','other']] as [$field,$value]){$input=$browser;$input[$field]=$value;check(is_wp_error(G\admin_request($input)),'Malformed browser setup denied');}
    $_SERVER['REQUEST_METHOD']='GET';check(is_wp_error(G\admin_request($browser)),'GET browser setup denied');$_SERVER['REQUEST_METHOD']='POST';
    $owner=0;check(is_wp_error(G\admin_request($browser)),'Anonymous browser setup denied');$owner=1;
    foreach(['manage_options','install_plugins','activate_plugins'] as $cap){$capabilities[1][$cap]=false;check(is_wp_error(G\admin_request($browser)),'Browser requires every installation permission');$capabilities[1][$cap]=true;}
    $bound=false;check(is_wp_error(G\admin_request($browser)),'Moved or disabled website cannot install');$bound=true;
    $file_mod_allowed=false;check(is_wp_error(G\admin_request($browser)),'Filesystem policy cannot be bypassed');$file_mod_allowed=true;
    $extra=$browser;$extra['url']='https://other.example';check(is_wp_error(G\admin_request($extra)),'Browser cannot select another destination');
    $options[G\LOCK]=['expires'=>'1','token'=>'other'];
    check(is_wp_error(G\admin_request($browser)) && $options[G\LOCK]===['expires'=>'1','token'=>'other'],'An invalid expiry cannot authorise setup');
    check(count($requests)===$before,'Denied browser form does not contact the licence service');
    echo 'GeneratePress setup boundary checks passed ('.$checks.' checks)'.PHP_EOL;
}
