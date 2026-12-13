<?php
/** Portable traffic-light and selected-primary checks. No network or credentials. */
namespace ChurchWebsiteConnector {
 function settings(){return $GLOBALS['flags'];}
 function is_bound(){return $GLOBALS['bound'];}
 function feature_enabled($flag){return is_bound()&&true===($GLOBALS['flags'][$flag]??false);}
}
namespace ChurchWebsiteConnector\GeneratePressBridge {
 function connection_ready(){return $GLOBALS['provider_ready'] && $GLOBALS['adapter']['compatible'];}
 function supported_version($v){return version_compare($v,'1.0.0','>=')&&version_compare($v,'1.1.0','<');}
}
namespace ChurchWebsiteConnector\AdapterSetup {
 function status(){return $GLOBALS['adapter'] + ['level' => $GLOBALS['adapter']['compatible'] ? 'green' : 'red'];}
 function presentation(){return ['message'=>'Native adapter status'];}
}
namespace WPMedia\MCP\OAuth { class Bootstrap {} }
namespace ObjectCachePro\Caches {
 final class RedisObjectCache {
    public array $commands = [];
    public mixed $reply = 'PONG';
    public function connection(): self { return $this; }
    public function rawCommand(string $command): mixed {
        $this->commands[] = $command;
        if ($this->reply instanceof \Throwable) throw $this->reply;
        return $this->reply;
    }
 }
 final class ArrayObjectCache {}
}
namespace {
class WP_Object_Cache {
    public mixed $connected = true;
    public function redis_status(): mixed { return $this->connected; }
    public function redis_instance(): never { throw new RuntimeException('Unexpected client access'); }
    public function redis_version(): never { throw new RuntimeException('Unexpected version lookup'); }
}
$wp_object_cache = new WP_Object_Cache();
$external = true;
function wp_using_ext_object_cache(){return $GLOBALS['external'];}
define('ABSPATH',__DIR__);$flags=['generatepress_bridge'=>true,'codex'=>false];$bound=true;$provider_ready=true;$adapter=['compatible'=>true];$checks=0;define('WP_ROCKET_VERSION','3.24');
function add_action(...$args){}function add_filter(...$args){}function __($s,$domain=''){return $s;}
function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}function esc_html($s){return esc_attr($s);}
function esc_html__($s,$domain=''){return esc_html($s);}
function check($ok,$message){++$GLOBALS['checks'];if(!$ok)throw new \RuntimeException('STATUS: '.$message);}
$root=is_file(__DIR__.'/../includes/status.php')?dirname(__DIR__):dirname(__DIR__).'/church-website-connector';
require $root.'/includes/object-cache-status.php';
require $root.'/includes/maintenance.php';require $root.'/includes/status.php';
use ChurchWebsiteConnector\Maintenance as M;use ChurchWebsiteConnector\Status as S;
foreach([false,true] as $bound){foreach([false,true] as $provider_ready){foreach([false,true] as $bridge){foreach([false,true] as $codex){
 $flags=['generatepress_bridge'=>$bridge,'codex'=>$codex];$before=$flags;$p=M\primary_connection();
 check($p['selected']===($bridge?'generatepress':($codex?'separate_connections':'none')),'MCP route reflects both saved connection choices');
 $expected_state=!$bound?'website_review_required':($bridge?($provider_ready?'ready':'setup_required'):($codex?'separate_connections':'connections_disabled'));
 check($p['state']===$expected_state,'MCP state reflects the selected route and local readiness');
 check($p['level']===(!$bound||($bridge&&!$provider_ready)?'red':(!$bridge&&!$codex?'yellow':'green')),'Both disabled is yellow and unavailable selected connections are red');
 check($p['bridge_ready']===($bound&&$provider_ready&&$bridge),'Readiness matches effective bridge conditions');
 check(($p['state']==='website_review_required')===!$bound,'Moved or disabled websites report paused state');
 check(!$bridge||str_starts_with($p['label'],'GeneratePress'),'Unavailable selected GeneratePress is not relabelled as separate connections');
 check($flags===$before,'Readiness is read-only');
}}}}
$bound=true;$provider_ready=true;$flags=['generatepress_bridge'=>true,'codex'=>false];$adapter=['compatible'=>true];
$base=['dependencies'=>['wordpress_abilities'=>true,'generatepress_ai_version'=>'1.0.0','generatepress_license_cached_active'=>true,'generateblocks_version'=>'2.3.0','wp_rocket_version'=>'3.24','wp_rocket_oauth'=>true],
 'primary_connection'=>M\primary_connection(),'pdf_upload'=>['enabled'=>true,'current_user_can_upload'=>true,'max_bytes'=>10485760],
 'imagify_pdf_protection'=>['enabled'=>true,'state'=>'protected','message'=>'PDFs protected'],
 'redirection'=>['enabled'=>true,'compatible'=>true,'plugin_version'=>'5.10.1','message'=>'Ready'],
 'used_css'=>['enabled'=>true,'ready'=>true,'current_user_can_clear'=>true,'legacy_helpers_active'=>[],'message'=>'Ready'],
 'integrations'=>[['integration'=>'ws-form','label'=>'WS Form Pro','enabled'=>true,'compatible'=>true,'installed_version'=>'1.12.20','supported_versions'=>'>=1.12.20 <1.13']]];
check(count(array_filter(S\rows($base),fn($r)=>$r['level']!=='green'))===0,'All ready requirements and helpers are green');
// Read fresh provider state without invoking any cache key or configuration operations.
function check_cache_state(string $colour, string $message): void {
    $row = \ChurchWebsiteConnector\ObjectCacheStatus\status();
    check($row['level'] === $colour && str_contains($row['message'], $message), 'Cache result: '.$message);
    check(!str_contains(json_encode($row), 'SECRET'), 'Cache status does not leak provider data');
}
check_cache_state('green', 'Redis Object Cache (Redis)');
$wp_object_cache->connected = false;
check_cache_state('red', 'Connection failed');
$wp_object_cache->connected = 'SECRET';
check_cache_state('yellow', 'could not be verified');
$wp_object_cache->connected = true;
check_cache_state('green', 'Redis Object Cache (Redis)');
$external = false;
check_cache_state('yellow', 'No persistent object cache');
$external = true;
$wp_object_cache = null;
check_cache_state('yellow', 'could not be verified');
$wp_object_cache = new class {
    public function redis_status(): never { throw new RuntimeException('Unknown drop-in must not be called'); }
};
check_cache_state('yellow', 'could not be verified');
$wp_object_cache = new \ObjectCachePro\Caches\ArrayObjectCache();
check_cache_state('yellow', 'request memory only');
$wp_object_cache = new \ObjectCachePro\Caches\RedisObjectCache();
foreach (['SECRET', false, null, new RuntimeException('SECRET')] as $reply) {
    $wp_object_cache->reply = $reply;
    check_cache_state('yellow', 'could not be verified');
}
foreach (['PONG', '+PONG', true] as $reply) {
    $wp_object_cache->reply = $reply;
    check_cache_state('green', 'Object Cache Pro (Redis)');
}
check($wp_object_cache->commands === array_fill(0, 7, 'PING'), 'Only one read-only ping per status display');
$wp_object_cache = new WP_Object_Cache();
foreach(['wordpress_abilities','generatepress_ai_version','generatepress_license_cached_active','generateblocks_version'] as $key){$s=$base;$s['dependencies'][$key]=null;check(count(array_filter(S\rows($s),fn($r)=>$r['level']==='red'))>0,'A missing required dependency is red: '.$key);}
$s=$base;$s['integrations'][0]['installed_version']=null;$s['integrations'][0]['compatible']=false;check(S\rows($s)['ws-form']['level']==='yellow','Enabled optional helper without its plugin is yellow');
$s['integrations'][0]['enabled']=false;check(S\rows($s)['ws-form']['level']==='green'&&S\rows($s)['ws-form']['off'],'An intentional optional off choice is accurately labelled');
$s=$base;$s['integrations'][0]['compatible']=false;check(S\rows($s)['ws-form']['level']==='red','Unsupported installed optional integration is an important issue');
foreach(['imagify_inactive'=>'yellow','overridden'=>'red','hook_unavailable'=>'red','binding_paused'=>'red','protected'=>'green','disabled'=>'green'] as $state=>$level){$s=$base;$s['imagify_pdf_protection']['state']=$state;check(S\rows($s)['pdf_protection']['level']===$level,'PDF protection status has the correct light for '.$state);}
$optional = $base;
$optional['dependencies']['wp_rocket_version'] = null;
$optional['dependencies']['wp_rocket_oauth'] = false;
check(S\rows($optional)['rocket']['level']==='yellow' && S\rows($optional)['rocket_connection']['level']==='yellow','An intentionally absent alternative provider does not become a serious GeneratePress problem');
$optional['primary_connection']['selected'] = 'separate_connections';
check(S\rows($optional)['rocket']['level']==='red' && S\rows($optional)['rocket_connection']['level']==='red','A missing WP Rocket dependency remains serious when its route is selected');
$s=$base;$s['redirection']['plugin_version']=null;$s['redirection']['compatible']=false;check(S\rows($s)['redirection']['level']==='yellow','Missing optional Redirection is yellow');
$adapter['compatible']=false;check(S\rows($base)['adapter']['level']==='red','Missing or incompatible required adapter is red');$adapter['compatible']=true;
$s=$base;$s['pdf_upload']['current_user_can_upload']=false;check(S\rows($s)['uploads']['level']==='red','Missing upload permission is an important issue');
foreach(['green'=>'Ready','yellow'=>'Waiting','red'=>'Action needed'] as $level=>$label){$badge=S\badge($level);check(str_contains($badge,$label)&&str_contains($badge,'aria-hidden="true"'),'Every traffic light has visible text and a decorative dot');}
// WP Rocket's optional CSS optimisation setting can deliberately leave clearing dormant.
$s=$base;$s['used_css']['ready']=false;$s['used_css']['current_user_can_clear']=false;$s['used_css']['waiting_for_configuration']=true;
$before=$s;$row=S\rows($s)['used_css'];
check($row['level']==='yellow'&&!$row['off'],'WP Rocket Remove Unused CSS off waits in amber while the connector helper remains enabled');
check(str_contains($row['message'],'switched off for this website')&&str_contains($row['message'],'if you choose to enable'),'Waiting message explains the website configuration choice without demanding a change');
check($s===$before,'Waiting presentation never changes the website configuration');
ob_start();S\render($s);$waiting_html=ob_get_clean();preg_match('~<tr data-cwc-status="used_css">.*?</tr>~s',$waiting_html,$waiting_row);
check(str_contains($waiting_row[0],'cwc-status-yellow')&&str_contains($waiting_row[0],'Waiting')&&!str_contains($waiting_row[0],'Action needed'),'Rendered Used CSS row has an amber badge and visible Waiting label');
$s['used_css']['enabled']=false;check(S\rows($s)['used_css']['level']==='green'&&S\rows($s)['used_css']['off'],'Switching off the connector helper remains a green optional off state');
foreach(['Unsupported version','Missing WP Rocket interface','Wrong website'] as $problem){$s=$base;$s['used_css']['ready']=false;$s['used_css']['current_user_can_clear']=false;$s['used_css']['message']=$problem;$row=S\rows($s)['used_css'];check($row['level']==='red'&&$row['message']===$problem,'Important Used CSS problem stays red: '.$problem);}
$s=$base;$s['used_css']['current_user_can_clear']=false;check(S\rows($s)['used_css']['level']==='red','Ready services without clearing permission remain red');
$s['used_css']['ready']=false;$s['used_css']['legacy_helpers_active']=['earlier-helper'];check(S\rows($s)['used_css']['level']==='yellow','Existing legacy-helper waiting state is preserved');
// A configured helper is not advertised as ready while its MCP route is disabled.
$flags=['generatepress_bridge'=>false,'codex'=>false];$s=$base;$s['primary_connection']=M\primary_connection();$r=S\rows($s);
check($r['primary']['level']==='yellow'&&str_contains($r['primary']['message'],'No MCP route enabled'),'Both-off row warns about MCP tool access');
foreach(['uploads','redirection','used_css','ws-form'] as $id)check($r[$id]['level']==='yellow'&&str_contains($r[$id]['message'],'MCP access needs connection setup'),'Enabled '.$id.' waits for an MCP connection');
check($r['pdf_protection']['level']==='green'&&$r['generatepress']['level']==='green','PDF configuration and native plugin presence are independent of the MCP route');
check(str_contains($s['primary_connection']['message'],'Existing authorised connections are not revoked'),'Both-off warning does not claim to revoke existing sessions');
$s['integrations'][0]['enabled']=false;check(S\rows($s)['ws-form']['level']==='green'&&S\rows($s)['ws-form']['off'],'An intentionally disabled helper remains off, not waiting');
$s['dependencies']['generateblocks_version']=null;check(S\rows($s)['generateblocks']['level']==='red','A missing requirement remains red when both routes are disabled');
$flags=['generatepress_bridge'=>false,'codex'=>true];$adapter['compatible']=false;check(M\primary_connection()['state']==='setup_required'&&M\primary_connection()['level']==='red','Alternative sign-in selected with a missing adapter needs setup');
$adapter['compatible']=true;check(M\primary_connection()['state']==='separate_connections'&&M\primary_connection()['level']==='green','A locally ready alternative route is green');
$flags=['generatepress_bridge'=>true,'codex'=>false];
$before=$base;ob_start();S\render($base);$html=ob_get_clean();check(str_contains($html,'scope="row"')&&str_contains($html,'data-cwc-status="pdf_protection"')&&$base===$before,'Semantic Status table is read-only and contains the PDF result');
$seo = $base;
$seo['integrations'] = [
    ['integration' => 'rank-math', 'label' => 'Rank Math', 'enabled' => true, 'compatible' => false, 'installed_version' => null, 'supported_versions' => 'fixture'],
    ['integration' => 'seo-framework', 'label' => 'The SEO Framework', 'enabled' => true, 'compatible' => false, 'installed_version' => null, 'supported_versions' => 'fixture'],
];
check(S\rows($seo)['rank-math']['level'] === 'yellow' && S\rows($seo)['seo-framework']['level'] === 'yellow', 'Without an active SEO plugin each enabled helper waits');
foreach ([['rank-math', 'seo-framework'], ['seo-framework', 'rank-math']] as $index => [$active, $alternative]) {
    $case = $seo;
    $case['integrations'][$index]['installed_version'] = '1.2.3';
    check(S\rows($case)[$active]['level'] === 'red' && S\rows($case)[$alternative]['level'] === 'black', 'The inactive alternative does not hide an active plugin compatibility warning');
    $case['integrations'][$index]['compatible'] = true;
    check(S\rows($case)[$active]['level'] === 'green' && S\rows($case)[$alternative]['level'] === 'black', 'Only the unused SEO plugin is styled black in either direction');
    ob_start(); S\render($case); $output = ob_get_clean();
    preg_match('~<tr data-cwc-status="' . $alternative . '">.*?</tr>~s', $output, $row);
    $name = $case['integrations'][$index]['label'];
    check(str_contains($row[0], '<th scope="row" style="color:#000">') && str_contains($row[0], '<td style="color:#000">This site uses ' . $name . '.</td>'), 'Inactive plugin name and status use black text and identify the active plugin');
    check(!str_contains($row[0], '<span') && !str_contains($row[0], 'cwc-status-') && !str_contains($row[0], 'Alternative'), 'Inactive SEO row uses ordinary table text without a status badge');
}
$case['integrations'][0]['installed_version'] = '4.5.6';
$case['integrations'][0]['compatible'] = true;
check(S\rows($case)['rank-math']['level'] === 'green' && S\rows($case)['seo-framework']['level'] === 'green', 'Report actual readiness if both SEO plugins are active');
echo 'Status and primary connection checks passed ('.$checks.' checks).'.PHP_EOL;
}
