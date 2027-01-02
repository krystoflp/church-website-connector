<?php
declare(strict_types=1);

namespace ChurchWebsiteConnector\GeneratePressBridge;

defined( 'ABSPATH' ) || exit;

/** Existing MCP abilities only; never expose every future third-party ability. */
const ABILITIES = array(
	'church-connector/connection-status',
	'church-connector/list-active-plugins',
	'church-connector/list-site-inventory',
	'church-connector/inspect-plugin',
	'church-connector/preview-plugin-change',
	'church-connector/apply-plugin-change',
	'church-connector/get-plugin-change-status',
	'church-connector/verify-plugin-change',
	'church-connector/get-privacy-status',
	'church-connector/inspect-privacy-sources',
	'church-connector/preview-privacy-change',
	'church-connector/apply-privacy-change',
	'church-connector/get-privacy-change-status',
	'church-connector/discard-privacy-change',
	'church-connector/get-search-health',
	'church-connector/manage-search-index',
	'church-connector/check-connector-update',
	'church-connector/install-connector-update',
	'church-connector/check-rocket-update',
	'church-connector/install-rocket-update',
	'church-connector/lookup-css-selector',
	'church-connector/used-css-status',
	'church-connector/clear-used-css',
	'church-connector/clear-page-cache',
	'church-connector/preview-optimised-files-clear',
	'church-connector/apply-optimised-files-clear',
	'church-connector/upload-pdf',
	'church-connector/upload-xlsx',
	'church-connector/preview-media-replacement',
	'church-connector/preview-media-removal',
	'church-connector/apply-media-removal',
	'church-connector/rest-capabilities',
	'church-connector/category-removal',
	'church-connector/audit-crawler-restrictions',
	'church-connector/get-item-details',
	'church-connector/preview-item-update',
	'church-connector/apply-item-update',
	'church-connector/discard-item-update',
	'church-connector/get-post-workflow',
	'church-connector/preview-pdf-replacement',
	'church-connector/preview-draft-date',
	'church-connector/apply-post-edit',
	'church-connector/preview-routine-notice',
	'church-connector/apply-routine-notice',
	'church-connector/preview-draft-publish',
	'church-connector/apply-draft-publish',
	'church-connector/search-media-library',
	'church-connector/search-editorial-posts',
	'church-connector/get-publication-workflow',
	'church-connector/get-details-blocks',
	'church-connector/get-legacy-block-migration',
	'church-connector/prepare-card-migration',
	'church-connector/get-legacy-block-migration-result',
	'church-connector/preview-legacy-block-migration',
	'church-connector/get-legacy-block-inventory',
	'church-connector/preview-details-create',
	'church-connector/preview-flyer-create',
	'church-connector/preview-flyer-poster',
	'church-connector/preview-details-summary',
	'church-connector/preview-draft-block-edit',
	'church-connector/preview-block-field-edit',
	'church-connector/preview-page-body-transfer',
	'church-connector/preview-page-publication',
	'church-connector/preview-publication-schedule',
	'church-connector/preview-cancel-schedule',
	'church-connector/apply-publication-schedule',
	'church-connector/preview-unpublish',
	'church-connector/apply-unpublish',
	'church-connector/compare-post-revision',
	'church-connector/preview-revision-restore',
	'church-connector/apply-revision-restore',
	'church-connector/get-navigation-menu',
	'church-connector/preview-navigation-menu-edit',
	'church-connector/apply-navigation-menu-edit',
	'church-connector/get-footer-copyright',
	'church-connector/preview-footer-copyright-update',
	'church-connector/apply-footer-copyright-update',
	'church-connector/discard-footer-copyright-update',
	'church-connector/list-element-display-rules',
	'church-connector/get-hook-source',
	'church-connector/preview-site-action',
	'church-connector/apply-site-action',
	'church-connector/get-post-expiry',
	'church-connector/inspect-hook-tracking',

	'church-connector/list-design-items',
	'church-connector/get-design-item',
	'church-connector/get-element-rule-options',
	'church-connector/get-design-usage',
	'church-connector/preview-design-change',
	'church-connector/apply-design-change',
	'church-connector/redirection-capabilities',
	'church-connector/list-redirections',
	'church-connector/get-redirection',
	'church-connector/list-redirection-groups',
	'church-connector/preview-page-redirect',
	'church-connector/preview-redirection-change',
	'church-connector/apply-redirection-change',
	'church-connector/discard-redirection-change',
	'church-connector/search-redirection-rules',
	'church-connector/export-plain-redirection-rules',
	'church-connector/get-redirection-group-details',
	'church-connector/get-redirection-log-count',
	'church-connector/get-redirection-404-report',
	'church-connector/get-redirection-rule-defaults',
	'church-connector/preview-redirection-admin',
	'church-connector/apply-redirection-admin',
	'church-connector/integration-capabilities',
	'church-connector/list-integration-items',
	'church-connector/get-integration-item',
	'church-connector/preview-integration-change',
	'church-connector/apply-integration-change',
	'church-connector/discard-integration-change',
	'church-connector/yoast-duplicate-post-status',
	'church-connector/get-yoast-copy',
	'church-connector/apply-yoast-copy',
	'church-connector/apply-yoast-start-rewrite',
	'church-connector/preview-yoast-republish',
	'church-connector/apply-yoast-republish',
	'church-connector/diagnose-yoast-discard',
	'church-connector/preview-yoast-cancel-or-discard',
	'church-connector/apply-yoast-unlink-copy',
	'wp-rocket/get-options',
	'wp-rocket/set-option',
	'wp-rocket/get-insights-scores',
	'wp-rocket/add-page-insights',
	'wp-rocket/retest-page-insights',
	'wp-rocket/remove-page-insights',
	'wp-rocket/get-recommendations',
	'wp-rocket/get-page-insights-score',
	'wp-rocket/clear-url-cache',
	'wp-rocket/clear-website-cache',
	'wp-rocket/get-cache-status',
	'wp-rocket/get-cache-health',
);

function supported_version( string $version ): bool {
	return version_compare( $version, '1.0.0', '>=' ) && version_compare( $version, '1.1.0', '<' );
}

function environment_ready(): bool {
	return defined( 'GENERATEPRESS_AI_VERSION' ) && supported_version( (string) GENERATEPRESS_AI_VERSION )
		&& class_exists( '\GeneratePress_AI_MCP' ) && class_exists( '\GeneratePress_AI_OAuth' )
		&& function_exists( 'wp_get_ability' );
}

/**
 * Ask the provider to probe its REST route and adapter registry only on diagnostics.
 * Registration itself calls ability_ids() before the provider's route exists.
 */
function connection_ready(): bool {
	if ( ! environment_ready() || ! \ChurchWebsiteConnector\AdapterSetup\status()['compatible'] || ! is_callable( array( '\GeneratePress_AI_MCP', 'get_instance' ) ) ) {
		return false;
	}
	try {
		$provider = \GeneratePress_AI_MCP::get_instance();
		if ( ! is_callable( array( $provider, 'get_registration_status' ) ) ) {
			return false;
		}
		$registration = $provider->get_registration_status( true );
		return true === ( $registration['ready'] ?? false );
	} catch ( \Throwable $exception ) {
		return false;
	}
}

/**
 * Skip an incomplete or incompatible registration without hiding other tools.
 *
 * @param mixed $ability Entry from the live WordPress registry.
 */
function public_ability( mixed $ability ): bool {
	if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_meta' ) ) {
		return false;
	}
	try {
		if ( ! ( new \ReflectionMethod( $ability, 'get_meta' ) )->isPublic() ) {
			return false;
		}
		$meta = $ability->get_meta();
		return is_array( $meta ) && is_array( $meta['mcp'] ?? null ) && true === ( $meta['mcp']['public'] ?? null );
	} catch ( \Throwable $exception ) {
		return false;
	}
}

/** Use the provider's public extension filter; retain each native callback. */
function ability_ids( $ids ) {
	if ( ! is_array( $ids ) || ! \ChurchWebsiteConnector\feature_enabled( 'generatepress_bridge' ) || ! environment_ready() ) {
		return $ids;
	}
	$registered = function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array();
	foreach ( ABILITIES as $name ) {
		if ( ! in_array( $name, $ids, true ) && public_ability( $registered[ $name ] ?? null ) ) {
			$ids[] = $name;
		}
	}
	return $ids;
}

/** Repair a sparse WP Rocket enum without changing values or callbacks. */
function option_schema_args( $args, $name ) {
	if ( 'wp-rocket/set-option' !== $name || ! is_array( $args )
		|| ! \ChurchWebsiteConnector\feature_enabled( 'generatepress_bridge' ) || ! environment_ready()
		|| ! defined( 'WP_ROCKET_VERSION' ) || ! \ChurchWebsiteConnector\RocketUpdates\supported( WP_ROCKET_VERSION ) ) {
		return $args;
	}
	$enum = $args['input_schema']['properties']['option_name']['enum'] ?? null;
	if ( ! is_array( $enum ) || ! $enum || array_is_list( $enum ) ) {
		return $args;
	}
	foreach ( $enum as $key => $value ) {
		if ( ! is_int( $key ) || $key < 0 || ! is_string( $value ) || '' === $value ) {
			return $args;
		}
	}
	// array_diff() removed a read-only option but retained the original keys.
	// Only reindex: never add/remove options or replace native permission checks.
	$args['input_schema']['properties']['option_name']['enum'] = array_values( $enum );
	return $args;
}

function status(): array {
	return array(
		'enabled'                    => \ChurchWebsiteConnector\feature_enabled( 'generatepress_bridge' ),
		'compatible'                 => environment_ready(),
		'supported_generatepress_ai' => '>=1.0.0 <1.1.0',
		'credential_lifetime'        => 'GeneratePress AI issues a non-expiring key, valid until revoked or its administrator loses access.',
		'permissions'                => 'Only registered, MCP-public abilities in a fixed allowlist are added. Native account permissions, previews and operation checks remain in force.',
		'scope'                      => 'Enabling this adds the selected connector and WP Rocket tools to the GeneratePress AI endpoint for every authorised GeneratePress AI client on this website.',
		'revocation'                 => 'Use Settings → GeneratePress AI to revoke issued connections. Switching this helper off removes its extra tools without revoking the native key.',
	);
}

add_filter( 'generatepress_ai_mcp_ability_ids', __NAMESPACE__ . '\\ability_ids' );
add_filter( 'wp_register_ability_args', __NAMESPACE__ . '\\option_schema_args', 10, 2 );
