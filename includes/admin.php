<?php
/**
 * Render connection status and handle administrator actions for the current installation.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/admin-request.php';

function admin_menu(): void {
	$page = add_menu_page( 'ChurchWeb Connector', 'ChurchWeb', 'manage_options', 'church-website-connector', __NAMESPACE__ . '\\admin_page', 'dashicons-admin-site-alt3' );
	if ( $page ) {
		Attribution\menu();
		add_action( 'load-' . $page, __NAMESPACE__ . '\\Updates\\check_on_settings_load' );
	}
}

function plugin_links( array $links ): array {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=church-website-connector' ) ) . '">' . esc_html__( 'Settings', 'church-website-connector' ) . '</a>' );
	return $links;
}

/**
 * Restrict local connection diagnostics to a signed-in administrator.
 *
 * @param mixed $input Optional ability argument. Authority comes from the current account.
 * @return true|\WP_Error Access decision for the current request.
 */
function status_permission( $input = null ): true|\WP_Error {
	return is_user_logged_in() && current_user_can( 'manage_options' ) ? true
		: new \WP_Error( 'church_connector_forbidden', 'An administrator must read connection status.', array( 'status' => 403 ) );
}

/**
 * Report unavailable dependencies using existing diagnostics where available.
 *
 * @param array|null $adapter     Adapter state from this report.
 * @param array|null $redirection Redirection state from this report.
 */
function dependency_issues( ?array $adapter = null, ?array $redirection = null ): array {
	$issues = array();
	if ( ! defined( 'GENERATEPRESS_AI_VERSION' ) || ! class_exists( '\GeneratePress_AI_MCP' ) ) {
		$issues['generatepress_ai'] = array(
			'message' => 'GeneratePress AI setup needs an administrator. Unattended connector updates do not install it or access 1Password. Open ChurchWeb Connector to authorise setup, or review the existing GeneratePress AI licence.',
			'url'     => admin_url( 'admin.php?page=church-website-connector#cwc-gp-setup' ),
			'action'  => 'Open GeneratePress AI setup',
		);
	}
	$adapter ??= AdapterSetup\status();
	if ( ! $adapter['compatible'] ) {
		$presentation          = AdapterSetup\presentation( $adapter );
		$issues['mcp_adapter'] = array(
			'message' => $presentation['message'],
			'level'   => $presentation['level'],
			'url'     => admin_url( 'admin.php?page=church-website-connector' ),
			'action'  => 'Set up MCP Adapter',
		);
	}
	if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_get_ability' ) || ! function_exists( 'wp_get_abilities' ) || ! function_exists( 'wp_register_ability_category' ) ) {
		$issues['wordpress'] = array(
			'message' => 'The WordPress Abilities API is unavailable or incomplete. Update WordPress to a supported release.',
			'url'     => admin_url( 'update-core.php' ),
			'action'  => 'WordPress updates',
		);
	}
	if ( ! defined( 'WP_ROCKET_VERSION' ) ) {
		$issues['wp_rocket'] = array(
			'message' => 'WP Rocket is missing or inactive. Install and activate your licensed WP Rocket plugin.',
			'url'     => admin_url( 'plugins.php' ),
			'action'  => 'Manage plugins',
		);
	} elseif ( ! class_exists( '\WPMedia\MCP\OAuth\Bootstrap' ) ) {
		$issues['wp_rocket_oauth'] = array(
			'message' => 'WP Rocket’s connection library is unavailable. Update WP Rocket or complete its MCP setup. The primary GeneratePress connection uses GeneratePress sign-in.',
			'url'     => admin_url( 'options-general.php?page=wprocket' ),
			'action'  => 'WP Rocket setup',
		);
	}
	if ( feature_enabled( 'redirection_tools' ) ) {
		$redirection ??= RedirectionTools\readiness();
		if ( ! $redirection['compatible'] ) {
			$issues['redirection'] = array(
				'message' => $redirection['message'],
				'url'     => admin_url( 'plugins.php' ),
				'action'  => 'Manage Redirection',
			);
		}
	}
	if ( feature_enabled( 'generatepress_bridge' ) && ! GeneratePressBridge\environment_ready() ) {
		$issues['generatepress_bridge'] = array(
			'message' => 'The optional GeneratePress OAuth tool bridge is paused. It requires GeneratePress AI 1.0.x and the native OAuth and MCP classes.',
			'url'     => admin_url( 'admin.php?page=church-website-connector' ),
			'action'  => 'Review the OAuth bridge',
		);
	}
	return $issues;
}

/**
 * Only a first activation creates this short-lived, per-administrator marker.
 */
function welcome_key(): string {
	return 'church_connector_welcome_' . get_current_user_id();
}

/**
 * A saved first-run flag alone says nothing about the current connection.
 *
 * @param array $status Local administrator status for the current website.
 */
function render_welcome( array $status ): void {
	if ( ! $status['enabled_on_current_site'] || get_transient( welcome_key() ) !== current_identity() ) {
		return;
	}
	$dependencies = $status['dependencies'];
	if ( 'green' === $status['primary_connection']['level'] && $dependencies['wordpress_abilities'] && $dependencies['mcp_adapter']
		&& $dependencies['generatepress_ai_version'] && true === $dependencies['generatepress_license_cached_active'] ) {
		return;
	}
	echo '<div class="notice notice-info inline is-dismissible" id="cwc-welcome" data-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( welcome_key() ) ) . '"><p><strong>' . esc_html__( 'Welcome to ChurchWeb Connector', 'church-website-connector' ) . '</strong></p><p>' . esc_html__( 'Check Status below for setup steps. You only need to save settings if you change them.', 'church-website-connector' ) . '</p></div>';
}

/** Remove only the current administrator’s welcome on this bound installation. */
function dismiss_welcome(): void {
	if ( ! AdminRequest\is_post() ) {
		wp_send_json_error( null, 405 );
	}
	if ( ! current_user_can( 'manage_options' ) || ! is_bound() || ! is_string( $_POST['nonce'] ?? null ) ) {
		wp_send_json_error( null, 403 );
	}
	$key = welcome_key();
	check_ajax_referer( $key, 'nonce' );
	if ( get_transient( $key ) === current_identity() && ! delete_transient( $key ) ) {
		wp_send_json_error( null, 500 );
	}
	wp_send_json_success();
}

add_action( 'wp_ajax_church_connector_dismiss_welcome', __NAMESPACE__ . '\\dismiss_welcome' );

/** Remember only this administrator's missing-Rocket warning choice on this website. */
const ROCKET_NOTICE = 'church_connector_dismissed_rocket_notice';

function rocket_notice_dismissed(): bool {
	return get_user_meta( get_current_user_id(), ROCKET_NOTICE, true ) === current_identity();
}

/** Dismissing a notice never changes readiness, feature settings or other users. */
function dismiss_rocket_notice(): void {
	if ( ! AdminRequest\is_post() ) {
		wp_send_json_error( array( 'message' => 'Use a POST request.' ), 405 );
	}
	if ( ! is_string( $_POST['nonce'] ?? null ) ) {
		wp_send_json_error( array( 'message' => __( 'Reload the page and try again.', 'church-website-connector' ) ), 403 );
	}
	check_ajax_referer( ROCKET_NOTICE, 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'An administrator must dismiss this warning.' ), 403 );
	}
	update_user_meta( get_current_user_id(), ROCKET_NOTICE, current_identity() );
	if ( ! rocket_notice_dismissed() ) {
		wp_send_json_error( array( 'message' => 'The dismissal could not be saved. The warning will appear again.' ), 500 );
	}
	wp_send_json_success();
}

add_action( 'wp_ajax_church_connector_dismiss_rocket_notice', __NAMESPACE__ . '\\dismiss_rocket_notice' );

/** Appears immediately after activation and clears when dependencies are available. */
function dependency_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$issues = dependency_issues();
	if ( isset( $issues['mcp_adapter'] ) ) {
		$adapter = $issues['mcp_adapter'];
		echo '<div data-cwc-adapter-notice class="notice notice-' . esc_attr( $adapter['level'] ) . '">';
		AdapterSetup\render( AdapterSetup\automatic_screen() );
		echo '</div>';
		unset( $issues['mcp_adapter'] );
	}
	if ( isset( $issues['wp_rocket'] ) ) {
		if ( ! rocket_notice_dismissed() ) {
			$rocket = $issues['wp_rocket'];
			echo '<div class="notice notice-warning is-dismissible" id="cwc-rocket-notice" data-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( ROCKET_NOTICE ) ) . '"><p><strong>ChurchWeb Connector needs setup</strong></p><p>' . esc_html( $rocket['message'] ) . ' <a href="' . esc_url( $rocket['url'] ) . '">' . esc_html( $rocket['action'] ) . '</a></p><p>' . esc_html__( 'WP Rocket is optional for the primary GeneratePress connection. Dismiss this warning for your account on this website if its absence is intentional.', 'church-website-connector' ) . '</p></div>';
		}
		unset( $issues['wp_rocket'] );
	}
	if ( ! $issues ) {
		return;
	}
	echo '<div class="notice notice-warning"><p><strong>ChurchWeb Connector needs setup</strong></p><ul>';
	foreach ( $issues as $issue ) {
		echo '<li>' . esc_html( $issue['message'] ) . ' <a' . ( 'Open GeneratePress AI setup' === $issue['action'] ? ' class="button button-primary"' : '' ) . ' href="' . esc_url( $issue['url'] ) . '">' . esc_html( $issue['action'] ) . '</a></li>';
	}
	echo '</ul><p><a href="' . esc_url( admin_url( 'admin.php?page=church-website-connector' ) ) . '">Open ChurchWeb Connector</a></p></div>';
}

function connection_details(): array {
	return array(
		'generatepress_mcp'            => rest_url( 'generatepress-ai/mcp' ),
		'generatepress_oauth_metadata' => rest_url( 'generatepress-ai/oauth/metadata/authorization-server' ),
		'wp_rocket_mcp'                => rest_url( 'mcp/mcp-oauth-server' ),
	);
}

/**
 * Report local readiness without licence keys, tokens, passwords or user audit data.
 *
 * @param mixed $input Optional ability argument. The current installation supplies the facts.
 * @return array|\WP_Error Local status or an administrator access refusal.
 */
function connection_status( $input = array() ): array|\WP_Error {
	$permission = status_permission();
	if ( is_wp_error( $permission ) ) {
		return $permission;
	}
	$license = null;
	if ( class_exists( '\GeneratePress_AI_License' ) ) {
		try {
			$instance = \GeneratePress_AI_License::get_instance();
			if ( is_callable( array( $instance, 'is_active_cached' ) ) ) {
				$license = (bool) $instance->is_active_cached();
			}
		} catch ( \Throwable $e ) {
			$license = null;
		}
	}
	$ready       = UsedCss\environment();
	$adapter     = AdapterSetup\status();
	$copy        = DuplicatePost\status();
	$redirection = RedirectionTools\readiness();
	return array(
		'plugin_version'                  => VERSION,
		'revision_cleanup'                => RevisionRetention\report(),
		'feature_errors'                  => FeatureErrors\collect( $adapter, $copy ),
		'privacy'                         => Privacy\summary(),
		'current_site_url'                => current_identity()['home'],
		'bound_site_url'                  => bound_site(),
		'enabled_on_current_site'         => is_bound(),
		'dependencies'                    => array(
			'wordpress_abilities'                 => function_exists( 'wp_register_ability' ) && function_exists( 'wp_get_ability' ),
			'mcp_adapter'                         => $adapter['compatible'],
			'mcp_adapter_version'                 => Maintenance\version( $adapter['version'] ),
			'mcp_adapter_minimum'                 => AdapterSetup\minimum_version(),
			'generatepress_ai_version'            => defined( 'GENERATEPRESS_AI_VERSION' ) ? GENERATEPRESS_AI_VERSION : null,
			'generatepress_license_cached_active' => $license,
			'generateblocks_version'              => defined( 'GENERATEBLOCKS_VERSION' ) ? GENERATEBLOCKS_VERSION : null,
			'wp_rocket_version'                   => defined( 'WP_ROCKET_VERSION' ) ? WP_ROCKET_VERSION : null,
			'wp_rocket_oauth'                     => class_exists( '\WPMedia\MCP\OAuth\Bootstrap' ),
		),
		'codex_client_allowed'            => feature_enabled( 'codex' ),
		'discovery_compatibility_enabled' => feature_enabled( 'compatibility' ),
		'rest_tools_enabled'              => feature_enabled( 'rest_tools' ),
		'pdf_upload'                      => array(
			'enabled'                 => feature_enabled( 'rest_tools' ),
			'current_user_can_upload' => ! is_wp_error( PdfUpload\permission() ),
			'max_bytes'               => min( PdfUpload\MAX_BYTES, wp_max_upload_size() ),
		),
		'public_discussion_disabled'      => feature_enabled( 'disable_comments' ),
		'imagify_pdf_protection'          => Configuration\pdf_protection_status(),
		'generatepress_oauth_bridge'      => GeneratePressBridge\status(),
		'primary_connection'              => Maintenance\primary_connection(),
		'redirection'                     => $redirection,
		'integrations'                    => array_map( '\ChurchWebsiteConnector\Integrations\status', array_keys( Integrations\FLAGS ) ),
		'yoast_duplicate_post'            => $copy,
		'used_css'                        => array(
			'enabled'                   => feature_enabled( 'used_css' ),
			'ready'                     => ! is_wp_error( $ready ),
			'waiting_for_configuration' => feature_enabled( 'used_css' ) && is_wp_error( $ready ) && 'church_connector_disabled' === $ready->get_error_code() && function_exists( 'get_rocket_option' ),
			'message'                   => is_wp_error( $ready ) ? $ready->get_error_message() : 'Native Used CSS services are ready.',
			'current_user_can_clear'    => ! is_wp_error( UsedCss\permission() ) && ! is_wp_error( $ready ),
			'legacy_helpers_active'     => legacy_used_css(),
		),
		'dependency_issues'               => array_map( static fn( array $issue ): string => $issue['message'], dependency_issues( $adapter, $redirection ) ),
		'connections'                     => connection_details(),
		'verification'                    => 'Local readiness only. Sign in and verify each connection from the intended AI client. Used CSS regeneration is a separate asynchronous process.',
	);
}

/** Read saved update evidence only after the native administrator and website checks. */
function mcp_connection_status( $input = array() ) {
	$status = connection_status( $input );
	if ( is_wp_error( $status ) ) {
		return $status;
	}
	if ( ! $status['enabled_on_current_site'] ) {
		return new \WP_Error( 'church_connector_site_binding', 'Review the website binding before reading update status.', array( 'status' => 403 ) );
	}

	$auto = Maintenance\auto_status( Updates\plugin_file() );

	$status['connector_auto_updates'] = array(
		'selected'  => $auto['selected'],
		'available' => $auto['available'],
		'policy'    => $auto['policy'],
	);
	$status['github_update_check']    = Maintenance\update_status();
	$status['serious_issues']         = array_keys(
		array_filter( Status\rows( $status ), static fn( array $row ): bool => 'red' === $row['level'] )
	);
	if ( 'red' === ObjectCacheStatus\status()['level'] ) {
		$status['serious_issues'][] = 'persistent_object_cache';
	}
	if ( defined( 'WP_ROCKET_VERSION' ) ) {
		$status['rocket_updates'] = RocketUpdates\policy();
	}
	$status['server_resources'] = Resources\snapshot();
	return $status;
}

function register_status_ability(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! is_bound() ) {
		return;
	}
	wp_register_ability(
		'church-connector/connection-status',
		array(
			'label'               => 'ChurchWeb Connector status',
			'description'         => 'Read website identity, feature_errors, readiness, shared RAM and swap, OPcache instance and PHP request diagnostics, connector automatic-update policy and recorded GitHub check times. Requires a bound website and an administrator.',
			'category'            => 'church-connector',
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
			),
			'permission_callback' => __NAMESPACE__ . '\\status_permission',
			'execute_callback'    => __NAMESPACE__ . '\\mcp_connection_status',
			'meta'                => array(
				'show_in_rest' => false,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'open_world'  => false,
				),
			),
		)
	);
}

function register_category(): void {
	if ( function_exists( 'wp_register_ability_category' ) ) {
		wp_register_ability_category(
			'church-connector',
			array(
				'label'       => 'ChurchWeb Connector',
				'description' => 'Connection readiness, protected cache operations and REST-backed metadata tools.',
			)
		);
	}
}

/**
 * Bind the confirmation nonce to both the saved and proposed installation addresses.
 *
 * @param array $saved   Previously saved feature choices and binding.
 * @param array $current Configured WordPress and home addresses.
 * @return string Empty when reconfirmation is unavailable.
 */
function rebind_action( array $saved, array $current ): string {
	$previous = array_intersect_key( $saved, $current );
	if ( 1 !== ( $saved['schema'] ?? null ) || true !== ( $saved['enabled'] ?? false ) || is_multisite()
		|| ! is_string( $previous['home'] ?? null ) || ! is_string( $previous['wordpress'] ?? null )
		|| ! valid_identity( $previous ) || ! valid_identity( $current )
		|| ( settings_match( $saved, $current ) && reviewed_identity( $saved ) === $current && empty( $saved['grant_cleanup_pending'] ) ) ) {
		return '';
	}
	return 'church_connector_rebind_' . hash( 'sha256', maybe_serialize( array( $saved, $current ) ) );
}

function render_rebind( array $saved ): void {
	$current = current_identity();
	$action  = rebind_action( $saved, $current );
	if ( '' === $action ) {
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<table class="widefat striped" style="overflow-wrap:anywhere"><caption>Review this website’s addresses</caption><thead><tr><th scope="col">Address</th><th scope="col">Previously saved</th><th scope="col">This installation</th></tr></thead><tbody>';
	$previous = reviewed_identity( $saved );
	if ( ! $previous ) {
		echo '<tr><td colspan="3">This older configuration has no verified record of the original addresses. Review this installation before resuming the saved helpers.</td></tr>';
	}
	$labels = array(
		'home'      => 'Site Address',
		'wordpress' => 'WordPress Address',
	);
	foreach ( $labels as $key => $label ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $previous[ $key ] ?? $saved[ $key ] ) . '</td><td>' . esc_html( $current[ $key ] ) . '</td></tr>';
	}
	echo '</tbody></table><p>Confirming resumes the saved helpers here. Previous Used CSS grants are cleared and the current eligible administrator can regain access.</p>';
	wp_nonce_field( $action, 'church_connector_rebind_nonce' );
	echo '<input type="hidden" name="action" value="church_connector_save"><input type="hidden" name="confirm_saved" value="1">';
	submit_button( __( 'Confirm this address and keep my settings', 'church-website-connector' ), 'primary' );
	echo '</form>';
}

/**
 * Bind a settings submission to the reviewed options and installation addresses.
 *
 * @return void Redirects on success and stops on a refused or conflicting save.
 */
function admin_save(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'An administrator must change connection settings.', 'church-website-connector' ), '', array( 'response' => 403 ) );
	}
	$nonce_field = isset( $_POST['confirm_saved'] ) ? 'church_connector_rebind_nonce' : '_wpnonce';
	AdminRequest\require_form( is_string( $_POST[ $nonce_field ] ?? null ) );
	$stored = get_option( SETTINGS, null );
	$review = settings_review_action( $stored, current_identity() );
	if ( isset( $_POST['confirm_saved'] ) ) {
		$flags  = is_array( $stored ) ? $stored : array();
		$action = rebind_action( $flags, current_identity() );
		if ( '' === $action ) {
			wp_die( esc_html__( 'Reload ChurchWeb Connector settings to review the current address.', 'church-website-connector' ), '', array( 'response' => 409 ) );
		}
		check_admin_referer( $action, 'church_connector_rebind_nonce' );
	} else {
		$submitted_review = $review;
		if ( isset( $_POST['church_connector_review'] ) ) {
			$submitted_review = is_string( $_POST['church_connector_review'] ) ? sanitize_text_field( wp_unslash( $_POST['church_connector_review'] ) ) : '';
			if ( $submitted_review !== $_POST['church_connector_review'] ) {
				$submitted_review = '';
			}
		}
		if ( ! preg_match( '/\Achurch_connector_save_[a-f0-9]{64}\z/', $submitted_review ) ) {
			wp_die( esc_html__( 'Reload ChurchWeb Connector settings to review the current choices.', 'church-website-connector' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $submitted_review );
		$review = $submitted_review;
		$flags  = array(
			'enabled'       => true,
			'setup_pending' => false,
		);
		foreach ( array( 'compatibility', 'codex', 'used_css', 'rest_tools', 'redirection_tools', 'yoast_duplicate_post', 'generatepress_bridge', 'tsf_tools', 'snippets_tools', 'wsform_tools', 'imagify_pdf_protection', 'disable_comments' ) as $key ) {
			$flags[ $key ] = isset( $_POST[ $key ] ) && '1' === $_POST[ $key ];
		}
		if ( isset( $_POST['plugin_policy_present'] ) ) {
			if ( isset( $_POST['plugin_review_key'] ) && is_string( $_POST['plugin_review_key'] ) ) {
				$flags['plugin_review_key'] = sanitize_text_field( wp_unslash( $_POST['plugin_review_key'] ) );
			}
			foreach ( array( 'plugin_deactivation', 'plugin_deletion' ) as $flag ) {
				$flags[ $flag ] = isset( $_POST[ $flag ] ) && '1' === $_POST[ $flag ];
			}
		}
		if ( isset( $_POST['rocket_policy_present'] ) && current_user_can( 'update_plugins' ) ) {
			$flags['rocket_patches'] = isset( $_POST['rocket_patches'] ) && '1' === $_POST['rocket_patches'];
		}
		if ( isset( $_POST['revision_days'] ) || isset( $_POST['revision_minimum'] ) || isset( $_POST['revision_retention'] ) ) {
			$flags['revision_retention'] = isset( $_POST['revision_retention'] ) && '1' === $_POST['revision_retention'];
			$flags['revision_days']      = AdminRequest\post_id( $_POST, 'revision_days' ) ?? 0;
			$flags['revision_minimum']   = AdminRequest\post_id( $_POST, 'revision_minimum' ) ?? 0;
		}
	}
	$result = configure( $flags, $review );
	if ( is_wp_error( $result ) ) {
		wp_die(
			esc_html( $result->get_error_message() ),
			'ChurchWeb Connector',
			array(
				'response'  => (int) AdminRequest\error_status( $result ),
				'back_link' => true,
			)
		);
	}
	$url     = admin_url( 'admin.php?page=church-website-connector' );
	$receipt = wp_generate_uuid4();
	if ( set_transient( 'church_connector_settings_result_' . get_current_user_id(), $receipt, 5 * MINUTE_IN_SECONDS ) ) {
		$url = add_query_arg( 'saved', $receipt, $url );
	}
	wp_safe_redirect( $url );
	exit;
}

/**
 * Render a labelled, read-only text field with an escaped value.
 *
 * @param string $id    Unique control ID.
 * @param string $label Visible label.
 * @param string $value Plain text to copy.
 */
function field( string $id, string $label, string $value ): void {
	echo '<p><label for="' . esc_attr( $id ) . '"><strong>' . esc_html( $label ) . '</strong></label><br>';
	echo '<input class="large-text" id="' . esc_attr( $id ) . '" type="text" readonly value="' . esc_attr( $value ) . '"></p>';
}

/** The copied message must make sense even when the WordPress status screen is out of view. */
function setup_prompt( array $status ): string {
	$route  = $status['primary_connection'];
	$deps   = $status['dependencies'];
	$urls   = $status['connections'];
	$intro  = 'ChurchWeb Connector ' . VERSION . ' on ' . $status['current_site_url'] . ".\n";
	$intro .= "Codex desktop is the tested client. ChatGPT web support is unverified. Keep passwords, tokens and licence keys out of chat.\n\n";

	if ( 'website_review_required' === $route['state'] ) {
		return $intro . 'The connector is paused for website review. Ask the administrator to open ChurchWeb and check both the Site Address and WordPress Address against the intended installation. If both are correct, use “Confirm this address and keep my settings” when offered, or review and save the settings on that page. If either address is unexpected, stop and report the mismatch. Then copy the updated message.';
	}
	if ( 'connections_disabled' === $route['state'] ) {
		return $intro . 'Both connection options are disabled. Before attempting new Codex access to the additional tools, ask whether the administrator wants to enable the single GeneratePress connection or the alternative WP Rocket connection in ChurchWeb. GeneratePress authoring is independent. Existing authorised connections are not revoked. After a change, copy the updated message.';
	}
	$primary = 'generatepress' === $route['selected'];
	if ( 'setup_required' === $route['state'] ) {
		if ( $primary ) {
			$step = match ( true ) {
				! $deps['wordpress_abilities'] => 'Check the WordPress Abilities API and the supported WordPress version.',
				! $deps['generatepress_ai_version'] => 'Complete GeneratePress AI installation and activation.',
				! GeneratePressBridge\supported_version( $deps['generatepress_ai_version'] ) => 'Review the supported GeneratePress AI version.',
				! $deps['mcp_adapter'] => 'Complete MCP Adapter setup.',
				false === $deps['generatepress_license_cached_active'] => 'Review the GeneratePress AI licence in WordPress.',
				default => 'Review the MCP Adapter compatibility and native GeneratePress server registration in Status.',
			};
		} else {
			$step = match ( true ) {
				! $deps['wp_rocket_version'] => 'Review WP Rocket installation and activation for the selected alternative connection.',
				! $deps['wp_rocket_oauth'] => 'Review the native WP Rocket connection library.',
				default => 'Complete setup of a compatible MCP Adapter for WP Rocket.',
			};
		}
		return $intro . 'The selected ' . ( $primary ? 'GeneratePress' : 'WP Rocket' ) . ' connection needs setup. ' . $step . ' Ask the administrator to check ChurchWeb, resolve the indicated issue, then copy the updated message. Keep the selected connection method.';
	}

	if ( $primary ) {
		$method = "Use the single primary connection for GeneratePress authoring, enabled connector features and available WP Rocket tools.\nGeneratePress MCP: " . $urls['generatepress_mcp'] . "\nAuthorization-server metadata: " . $urls['generatepress_oauth_metadata'] . "\nGeneratePress issues a non-expiring, revocable key. Keep it in macOS Keychain or the client’s secure credential store.";
	} else {
		$method = "This site selects the separate WP Rocket connection for connector and cache tools. Use this route if it is authorised for this project. If the project requires GeneratePress as its sole connection, report the difference and ask which setup to use. GeneratePress supplies its own authoring tools.\nWP Rocket MCP: " . $urls['wp_rocket_mcp'] . "\nGeneratePress MCP: " . $urls['generatepress_mcp'] . "\nGeneratePress authorization-server metadata: " . $urls['generatepress_oauth_metadata'];
	}
	return $intro . $method . "\n\n" . 'Reuse the existing connection for this exact website when available. For a new connection, let the user complete native OAuth sign-in and consent. On the selected connector route call church-connector/connection-status with {} and compare both returned site addresses with the intended website. Stop on a mismatch. Discover the tools needed for the task. After an update, refresh a stale tool list and verify again. For an authorised PDF upload, check church-connector/upload-pdf and its size limit, then return the public file URL. Metadata and Redirection edits require reviewed previews. Use read-only checks for setup. Report authentication errors without changing the site or broadening permissions.';
}

function admin_page(): void {
	if ( is_wp_error( status_permission() ) ) {
		wp_die( esc_html__( 'An administrator must open this page.', 'church-website-connector' ), '', array( 'response' => 403 ) );
	}
	$status          = connection_status();
	$stored          = get_option( SETTINGS, null );
	$saved           = is_array( $stored ) ? $stored : array();
	$review_identity = current_identity();
	$deps            = $status['dependencies'];
	$bridge_selected = 'generatepress' === $status['primary_connection']['selected'];
	$bridge_ready    = $status['primary_connection']['bridge_ready'];
	$mcp_disabled    = 'none' === $status['primary_connection']['selected'];
	$pdf_limit       = rtrim( rtrim( number_format( $status['pdf_upload']['max_bytes'] / 1048576, 2, '.', '' ), '0' ), '.' ) . ' MiB';

	echo '<div class="wrap"><h1>ChurchWeb Connector</h1>';
	CardMigration\notice();
	Updates\render_notice();
	Defaults\render_notice();
	GeneratePressSetup\render_callout( $status );
	echo '<section aria-labelledby="cwc-status-title"><h2 id="cwc-status-title">Status</h2>';
	FeatureErrors\render( $status['feature_errors'] );
	Maintenance\render_summary( $status );
	echo '<p>Connect your assistant to this website using the setup selected below. Reuse an existing connection for this website where available; a new connection needs native website sign-in and your consent.</p>';
	echo '<p><strong>Site Address:</strong> ' . esc_html( $review_identity['home'] ) . '<br><strong>WordPress Address:</strong> ' . esc_html( $review_identity['wordpress'] ) . '</p>';
	if ( isset( $_GET['saved'] ) ) {
		$key     = 'church_connector_settings_result_' . get_current_user_id();
		$receipt = get_transient( $key );
		if ( is_string( $receipt ) && $receipt === $_GET['saved'] && delete_transient( $key ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Website settings saved.', 'church-website-connector' ) . '</p></div>';
		}
	}
	if ( ! $status['enabled_on_current_site'] ) {
		echo '<div class="notice notice-warning"><p>The helpers are paused or this website address has changed. Review the settings below and save to enable them on this website.</p></div>';
		render_rebind( $saved );
	}
	if ( $status['used_css']['legacy_helpers_active'] ) {
		echo '<div class="notice notice-warning"><p>An older Used CSS helper is active. Its existing tools remain available. This plugin waits before adding its replacement clearing tools. Keep an administrator browser session open while deactivating the old helper, then save these settings to grant your replacement clearing permission. Do not delete the old helper until the replacement is verified.</p></div>';
	}
	if ( ! empty( $saved['setup_pending'] ) ) {
		render_welcome( $status );
	}
	if ( $mcp_disabled ) {
		echo '<div class="notice notice-warning" data-cwc-mcp-warning><p><strong>' . esc_html__( 'WordPress and plugin tools through MCP need a connection', 'church-website-connector' ) . '</strong></p><p>' . esc_html( $status['primary_connection']['message'] ) . ' <a href="#cwc-settings-title">' . esc_html__( 'Choose a connection in Settings', 'church-website-connector' ) . '</a></p></div>';
	} elseif ( $bridge_selected ) {
		echo $bridge_ready
			? '<p><strong>Current setup:</strong> A single primary GeneratePress connection provides GeneratePress authoring, the enabled ChurchWeb Connector features and WP Rocket tools. A separate WP Rocket sign-in is not needed for these tools.</p>'
			: '<p><strong>Current setup:</strong> GeneratePress is selected as the primary connection. Complete its setup or resolve the compatibility or website warning below before using the extra tools. The selection has not changed to separate connections.</p>';
	} else {
		echo '<p><strong>Current setup:</strong> ' . esc_html( $status['primary_connection']['message'] ) . ( 'green' !== $status['primary_connection']['level'] ? ' ' . esc_html__( 'Complete the WP Rocket and MCP Adapter setup shown in Status before using that connection.', 'church-website-connector' ) : '' ) . '</p>';
	}

	Status\render( $status );
	if ( $status['enabled_on_current_site'] ) {
		Resources\render( Resources\snapshot() );
	}
	echo '<p><a href="' . esc_url( admin_url( 'options-general.php?page=generatepress-ai' ) ) . '">Open GeneratePress AI setup</a> · <a href="' . esc_url( admin_url( 'options-general.php?page=wprocket' ) ) . '">Open WP Rocket</a> · <a href="' . esc_url( admin_url( 'plugin-install.php?s=mcp-adapter&tab=search&type=term' ) ) . '">Find MCP Adapter</a> · <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">Manage installed plugins</a></p>';

	echo '</section><section aria-labelledby="cwc-settings-title"><h2 id="cwc-settings-title">Settings</h2>';
	Defaults\render();
	echo '<form id="cwc-settings-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	$review = settings_review_action( $stored, $review_identity );
	wp_nonce_field( $review );
	echo '<input type="hidden" name="church_connector_review" value="' . esc_attr( $review ) . '">';
	echo '<input type="hidden" name="action" value="church_connector_save"><fieldset><legend class="screen-reader-text">ChurchWeb Connector settings</legend>';
	$options = array(
		'compatibility'        => 'Keep GeneratePress and WP Rocket sign-in discovery compatible',
		'codex'                => 'Allow official Codex sign-in through the alternative WP Rocket connection',
		'used_css'             => 'Enable protected Used CSS clearing for an authorised administrator',
		'rest_tools'           => 'Enable page, post and media details and PDF uploads through this website connection',
		'redirection_tools'    => 'Enable Redirection management through MCP (requires the Redirection plugin; changes use previews and approval)',
		'yoast_duplicate_post' => 'Enable the Yoast Duplicate Post connection (MCP and REST)',
		'tsf_tools'            => 'Enable The SEO Framework page/post and site-wide SEO tools (changes require approval)',
		'snippets_tools'       => 'Enable Code Snippets management (code execution requires explicit approval)',
		'wsform_tools'         => 'Enable WS Form Pro design and settings tools (submission records are excluded)',
		'generatepress_bridge' => 'Use one GeneratePress connection for the enabled connector and WP Rocket tools',
	);
	foreach ( $options as $key => $label ) {
		echo '<p><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1"';
		if ( 'codex' === $key ) {
			echo ' aria-describedby="cwc-codex-access"';
		} elseif ( 'generatepress_bridge' === $key ) {
			echo ' aria-describedby="cwc-gp-bridge-access"';
		}
		echo checked( true === ( $saved[ $key ] ?? in_array( $key, array( 'rest_tools', 'yoast_duplicate_post' ), true ) ), true, false ) . '> ' . esc_html( $label ) . '</label></p>';
	}
	echo '<input type="hidden" name="plugin_policy_present" value="1">';
	if ( current_user_can( 'activate_plugins' ) && current_user_can( 'delete_plugins' ) ) {
		echo '<p><label>' . esc_html__( 'Plugin review public key (Ed25519, 64 lowercase hexadecimal characters). Changes require signed reviews. Never enter a private key.', 'church-website-connector' ) . ' <input name="plugin_review_key" pattern="[a-f0-9]{64}" size="65" value="' . esc_attr( $saved['plugin_review_key'] ?? '' ) . '"></label></p>';
	}
	if ( current_user_can( 'activate_plugins' ) ) {
		echo '<p><label><input type="checkbox" name="plugin_deactivation" value="1" ' . checked( $saved['plugin_deactivation'] ?? false, true, false ) . '> ' . esc_html__( 'Allow reviewed plugin deactivation and recovery for authorised administrator clients', 'church-website-connector' ) . '</label></p>';
	}
	if ( current_user_can( 'delete_plugins' ) ) {
		echo '<p><label><input type="checkbox" name="plugin_deletion" value="1" ' . checked( $saved['plugin_deletion'] ?? false, true, false ) . '> ' . esc_html__( 'Allow permanent deletion of reviewed inactive plugins for authorised administrator clients. Requires separate approval and verified backups.', 'church-website-connector' ) . '</label></p>';
	}
	if ( current_user_can( 'update_plugins' ) ) {
		echo '<input type="hidden" name="rocket_policy_present" value="1">';
		echo '<p><label><input type="checkbox" name="rocket_patches" value="1" ' . checked( $saved['rocket_patches'] ?? true, true, false ) . '> ' . esc_html__( 'Allow WordPress background updates for WP Rocket within the same series (for example, 3.24.3 to 3.24.5). Changes to either of the first two numbers need approval.', 'church-website-connector' ) . '</label></p>';
		$rocket_policy = RocketUpdates\policy();
		if ( $rocket_policy['approval_required'] ) {
			echo '<p><strong>' . esc_html__( 'WP Rocket update awaiting approval', 'church-website-connector' ) . ' ' . esc_html( $rocket_policy['offered_version'] ) . '</strong></p>';
		}
	}
	Configuration\render();
	RevisionRetention\render();
	echo '</fieldset>';
	echo '<p id="cwc-codex-access">Optional alternative connection only: this permits Codex sign-in directly through WP Rocket. It adds no tools to the single GeneratePress connection. This helper applies to WP Rocket’s native client trust checks. The primary GeneratePress connection uses GeneratePress’s own sign-in. The official Codex identity represents the shared application. It does not grant access to everyone using Codex or restrict access to a particular person, device, project or chat. Each connection needs an authorised WordPress account and native sign-in/consent. Other chats with access to your authorised connection can use its permissions.</p>';
	echo '<p id="cwc-gp-bridge-access">The single GeneratePress method is enabled on a fresh installation. This checkbox shows the saved choice and takes effect when changed and saved. Existing websites retain their saved choice during updates. GeneratePress AI keys do not expire: protect them in your client’s secure credential store and revoke unused connections in Settings → GeneratePress AI. Enabling this adds the fixed connector and WP Rocket tool list to every authorised GeneratePress AI client on this website, including existing connections. Review those connections first. Native WordPress permissions and operation checks still apply. Disabling this checkbox removes the extra tools; it does not revoke native keys. Supported: GeneratePress AI 1.0.x.</p>';
	echo '<p>Saving applies these choices to the website address shown above. If the address changed, previous helper-specific clearing grants are removed and only the current eligible administrator is granted access again. The official Codex client still uses native sign-in, permission checks and your consent. To revoke existing connections, use the providers’ own connection controls; switching off a helper does not revoke previously issued access.</p>';
	submit_button( __( 'Save website settings', 'church-website-connector' ) );
	echo '</form></section><h2>' . ( $mcp_disabled ? 'Choose a connection for WordPress and plugin tools' : ( $bridge_selected ? 'Use the primary GeneratePress connection' : 'Set up the website connections' ) ) . '</h2>';
	echo $mcp_disabled ? '<p>' . esc_html( $status['primary_connection']['message'] ) . '</p>' : ( $bridge_selected
		? '<p>Use the GeneratePress address below as the single primary connection for GeneratePress, enabled connector features (including PDF uploads when enabled) and WP Rocket tools. Reuse an existing connection for this website where possible. Its native key stays valid until revoked; keep it in your client’s secure credential store. The WP Rocket address is an alternative for clients using a separate WP Rocket connection.</p>'
		: '<p>Use separate GeneratePress and WP Rocket connections. GeneratePress supplies authoring tools; the WP Rocket connection supplies its cache tools and enabled connector features, including PDF uploads. Resolve any setup warnings in Status, reuse existing connections where available and use each provider’s native website sign-in.</p>' );
	$urls = $status['connections'];
	field( 'cwc-gp-url', $bridge_selected ? 'Primary MCP server — GeneratePress' : 'GeneratePress MCP server', $urls['generatepress_mcp'] );
	field( 'cwc-gp-oauth', 'GeneratePress OAuth metadata', $urls['generatepress_oauth_metadata'] );
	field( 'cwc-rocket-url', $mcp_disabled ? 'WP Rocket MCP server — Codex sign-in option is disabled' : ( $bridge_selected ? 'Alternative WP Rocket MCP server' : 'WP Rocket MCP server (separate connection)' ), $urls['wp_rocket_mcp'] );
	echo '<p><label for="cwc-setup-prompt"><strong>Copy this message into your website project chat</strong></label></p><textarea class="large-text" id="cwc-setup-prompt" rows="12" readonly>' . esc_textarea( setup_prompt( $status ) ) . '</textarea>';
	echo '<p>The tested client is native Codex desktop. The Codex trust helper above applies to the separate WP Rocket route; the primary connection uses GeneratePress’s native sign-in. Other clients must support the selected provider’s OAuth flow. This page checks local readiness, not completed sign-in, tool discovery or a successful upload.</p>';
	echo '<h2 id="cwc-update-check">Automatic updates</h2><p>Updates are available from the connector’s published GitHub releases. To receive them automatically, open <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">Installed Plugins</a> and review the auto-update setting for ChurchWeb Connector. New installations select it once when website policy permits. Your website’s update policy and schedule apply.</p>';
	Updates\render_check();
	echo '<h2>Optional plugin integrations</h2><p>The SEO Framework, Code Snippets and WS Form Pro each have a separate switch above. New setups select all three; missing or incompatible plugins leave their helper waiting. Updates preserve existing choices. After changing a switch or activating its plugin, refresh your connection and start with integration-capabilities. Read the item, review a preview, then apply only after approval. Code-executing changes require a separate acknowledgement. WS Form tools cover form design and selected settings; submission records and notification credentials are excluded.</p>';
	echo '<h2>Page, post and media details</h2><p>Use the selected website connection to inspect supported details, featured images, categories and existing media descriptions or alt text. Changes to existing details require a reviewed preview belonging to the signed-in account, and are rejected if the item changed. GeneratePress handles block content and draft authoring. WordPress permissions still apply; no separate REST connection or password is needed.</p>';
	echo '<h2>PDF uploads</h2><p>Give your assistant a PDF file and ask it to upload it through this website connection. The current website limit is <strong>' . esc_html( $pdf_limit ) . ' per PDF</strong>; client request limits may be lower. The connected account must have permission to upload files, and the page, post and media details and PDF uploads checkbox must be enabled.</p>';
	echo '<p>PDFs are stored as public Media Library files. You can supply a title, caption and description, or ask to attach the file to a page or post your account can edit. The assistant returns the file’s public address for linking. A new upload creates an attachment directly when requested; it does not use a metadata preview token or publish a page. If an upload result is uncertain, check the Media Library before retrying to avoid a duplicate.</p>';
	echo '<h2>Redirection (optional)</h2><p>Use stable Redirection 5.11.0 or later with its native REST and matching interfaces. Tested on 5.11.0. Direct Redirection abilities stay private in REST and MCP discovery while this Connector is active, including when this helper is off. Check other clients before upgrading. New installations enable this helper by default; existing settings, including disabled or missing legacy choices, are preserved on upgrade and reactivation. The separate Redirection plugin is required. When enabled, it checks equivalent plain sources and bounded local redirect chains before previewing and applying a change. Regex/conditional rules, other plugins, server redirects and other domain aliases are outside those checks. Large or complex rule sets may need the native Redirection editor.</p>';
	echo '<p>Metadata and Redirection previews expire after 15 minutes and belong to the signed-in WordPress user. The assistant must obtain approval within your task. An approval flag is a client acknowledgement, not a separate confirmation clicked by you on this website. Permanent redirect deletion has no undo.</p>';
	echo '<h2>Used CSS</h2><p>A page clear includes matching query variants. If the page cannot be isolated, check your authorisation and confirm whole-site scope separately. WP Rocket regenerates CSS asynchronously after clearing.</p>';
	if ( $status['used_css']['current_user_can_clear'] ) {
		echo '<p><a class="button" href="' . esc_url( admin_url( 'tools.php?page=church-connector-used-css' ) ) . '">Open Used CSS tool</a></p>';
	}
	RoutineNotices\render_settings();
	Maintenance\render_diagnostics();
	echo '<p>Used CSS clearing requires stable WP Rocket 3.24 or later. The Connector checks the services it needs before clearing. No content or cache is changed by opening this page.</p></div>';
}

add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_status_ability' );
add_action( 'wp_abilities_api_categories_init', __NAMESPACE__ . '\\register_category' );
