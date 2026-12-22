<?php
/** Clear the page cache for one address on the bound site through GeneratePress MCP. */
declare(strict_types=1);

namespace ChurchWebsiteConnector\PageCache;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\CacheVariants;
use ChurchWebsiteConnector\UsedCss;

defined( 'ABSPATH' ) || exit;

const OPTIMISED_VERSION = '3.24.4';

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
	$provider = $container?->get( $service );
	// Keep the standard callback for providers without a separate Used CSS method.
	if ( 'clean_url_after_usedcss_cleared' === $method && is_object( $provider ) && ! method_exists( $provider, $method ) ) {
		$method = 'clean_url';
	}
	$callback = array( $provider, $method );
	if ( ! is_callable( $callback ) ) {
		throw new \UnexpectedValueException( 'WP Rocket page cache service unavailable.' );
	}
	return $callback;
}

/**
 * Check for integrations that require a broader flush.
 *
 * @return bool
 */
function requires_wide_flush(): bool {
	return ! function_exists( 'get_rocket_option' ) || get_rocket_option( 'sucury_waf_cache_sync', 0 ) || ( is_callable( array( '\WPaaS\Plugin', 'vip' ) ) && \WPaaS\Plugin::vip() );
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
	if ( $input_site !== $site || ! $parts || ! UsedCss\public_cache_url( $url, $parts )
		|| str_starts_with( trailingslashit( $url ), admin_url() ) || wp_login_url() === $url ) {
		return new \WP_Error( 'church_connector_cache_url', __( 'Choose one public page address on the verified website.', 'church-website-connector' ), array( 'status' => 400 ) );
	}
	require_once __DIR__ . '/cache-variants.php';
	try {
		$plan = CacheVariants\plan( $url );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( ! Connector\is_bound() || Connector\bound_site() !== $site || true !== permission( $input ) ) {
			return UsedCss\error( 'cache_denied', 'Recheck identity and WP Rocket permissions.', 403 );
		}
		CacheVariants\execute( $plan );
	} catch ( \Throwable $error ) {
		return new \WP_Error( 'church_connector_cache_incomplete', __( 'The page purge was interrupted. Check the named page before retrying.', 'church-website-connector' ), array( 'status' => 503 ) );
	}
	return array(
		'site_url'     => $site,
		'url'          => $url,
		'status'       => 'clear_requested',
		'public_files' => 'verified_absent',
		'addresses'    => count( $plan['urls'] ),
		'regeneration' => 'not_verified',
	);
}

function register(): void {
	if ( ! available() || ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	if ( defined( 'WP_ROCKET_VERSION' ) && OPTIMISED_VERSION === WP_ROCKET_VERSION ) {
		require_once __DIR__ . '/optimised-files.php';
		Connector\OptimisedFiles\register();
	}
	wp_register_ability(
		'church-connector/clear-page-cache',
		array(
			'label'               => __( 'Clear one page cache', 'church-website-connector' ),
			'description'         => __( 'Clear WP Rocket’s public page files for one URL on this verified site. Include desktop, mobile and same-page query variants. Use the canonical URL. Other WordPress targets, children and signed-in caches are excluded. Use an existing website-project standing authorisation when it covers the task. Check the page after clearing. Preload and regeneration run separately.', 'church-website-connector' ),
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
