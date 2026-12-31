<?php
/**
 * One plugin per review, one outstanding outcome per site.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\PluginManagement;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\RestTools as R;

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/plugin-inspection.php';

const JOURNAL = 'church_connector_pm_state';
const AUDIT   = 'church_connector_pm_audit';
const TOOLS   = array(
	'inspect-plugin'           => 'Inspect dependencies, stored references, effects and gaps for one installed plugin. Never infer consent.',
	'preview-plugin-change'    => 'Review one action against an independently verified package, explicit authority and external checks. Requires a separate apply.',
	'apply-plugin-change'      => 'Apply one explicitly approved unchanged preview. Permanent deletion can erase data. Never retry an uncertain result.',
	'get-plugin-change-status' => 'Read the last site operation and current plugin state in a fresh request.',
	'verify-plugin-change'     => 'Record independent public and functional verification after fresh read-back. Never attest to missing checks.',
);

/** Unique to this request, including when a client batches tool calls. */
function request_id(): string {
	static $id = null;
	$id      ??= wp_generate_uuid4();
	return $id;
}

/**
 * Schema shared by discovery and direct callback validation.
 *
 * @param string $tool Local tool name.
 */
function fields( string $tool ): array {
	$text  = array(
		'type'      => 'string',
		'minLength' => 1,
		'maxLength' => 512,
	);
	$token = array(
		'type'    => 'string',
		'pattern' => '^[a-f0-9]{64}$',
	);
	$ref   = array(
		'type'    => 'string',
		'pattern' => '^[A-Za-z0-9][A-Za-z0-9._:/-]{5,95}$',
	);
	$proof = array(
		'type'    => 'string',
		'pattern' => '^[a-f0-9]{128}$',
	);
	$base  = array(
		'site_url'        => $text,
		'native_endpoint' => $text,
		'plugin'          => $text,
	);
	if ( 'verify-plugin-change' === $tool ) {
		return $base + array(
			'receipt'          => $token,
			'proof'            => $proof,
			'public_check_ref' => $ref,
		);
	}
	if ( ! in_array( $tool, array( 'preview-plugin-change', 'apply-plugin-change' ), true ) ) {
		return $base;
	}
	$base += array(
		'operation'        => array(
			'type' => 'string',
			'enum' => array( 'deactivate', 'delete', 'reactivate' ),
		),
		'version'          => $text,
		'package_sha256'   => $token,
		'approval_ref'     => $ref,
		'usage_ref'        => $ref,
		'recovery_ref'     => $ref,
		'effects_ref'      => $ref,
		'preservation_ref' => $ref,
	);
	if ( 'apply-plugin-change' === $tool ) {
		$base += array(
			'expires' => array( 'type' => 'integer' ),
			'review'  => $token,
			'proof'   => $proof,
		);
	}
	return $base;
}

/**
 * Check an independent operator signature. No private key is supplied to WordPress.
 *
 * @param string $stage Review or verification.
 * @param string $digest Server-issued digest.
 * @param array  $args Exact inputs.
 */
function authorised( string $stage, string $digest, array $args ): bool {
	$key = C\settings()['plugin_review_key'] ?? '';
	if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{64}$/D', $key ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
		return false;
	}
	$message = implode( "\n", array( 'church-plugin-v1', $stage, $digest, $args['site_url'], $args['native_endpoint'], $args['plugin'], $args['operation'] ?? '', $args['version'] ?? '', $args['package_sha256'] ?? '', $args['approval_ref'] ?? '', $args['usage_ref'] ?? '', $args['effects_ref'] ?? '', $args['preservation_ref'] ?? '', $args['recovery_ref'] ?? '', $args['public_check_ref'] ?? '' ) );
	return sodium_crypto_sign_verify_detached( hex2bin( $args['proof'] ), $message, hex2bin( $key ) );
}

/**
 * Require a fresh capability decision for this exact action.
 *
 * @param string $action Native change.
 * @param string $file Allowlisted plugin.
 */
function allowed( string $action, string $file ): bool {
	return match ( $action ) {
		'delete' => C\feature_enabled( 'plugin_deletion' ) && current_user_can( 'delete_plugins' ) && wp_is_file_mod_allowed( 'delete_plugins' ),
		'deactivate' => C\feature_enabled( 'plugin_deactivation' ) && current_user_can( 'deactivate_plugin', $file ),
		'reactivate' => C\feature_enabled( 'plugin_deactivation' ) && current_user_can( 'activate_plugin', $file ),
		default => false,
	};
}

/**
 * Check the request against the current journal and rebuild every piece of evidence.
 *
 * @param array $args Reviewed request.
 * @param array $last Most recent operation.
 */
function review( array $args, array $last ): array|\WP_Error {
	$file   = $args['plugin'];
	$action = $args['operation'];
	$denied = R\error( 'plugin_review', 'Check permission, recovery, package, evidence and pending operations. Obtain a fresh review.', 409 );
	if ( wp_is_recovery_mode() || empty( C\settings()['plugin_review_key'] ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! isset( TARGETS[ $file ] ) || ! allowed( $action, $file ) || count( array_unique( array( $args['approval_ref'], $args['usage_ref'], $args['effects_ref'], $args['preservation_ref'], $args['recovery_ref'] ) ) ) !== 5 ) {
		return $denied;
	}
	$report  = inspect( $file );
	$recover = 'reactivate' === $action;
	if ( $recover && ( ! in_array( $last['phase'] ?? '', array( 'verified', 'awaiting_verification' ), true ) || ! observed( $last ) || $last['native_endpoint'] !== $args['native_endpoint'] ) ) {
		return $denied;
	}
	if ( ( $last && 'verified' !== $last['phase'] && ! $recover ) ||
	( $recover && ( ! $last || 'deactivate' !== $last['operation'] || $file !== $last['plugin'] || $args['package_sha256'] !== $last['package_sha256'] || $last['time'] + 86400 < time() || request_id() === $last['request'] || get_current_user_id() !== $last['actor'] || $last['site_url'] !== $args['site_url'] ) ) ) {
		return $denied;
	}
	if ( $report['blocks'] || $args['package_sha256'] !== $report['package']['fingerprint'] || $args['version'] !== $report['version'] ||
	( 'deactivate' === $action ? 'active' : 'inactive' ) !== $report['state'] ) {
		return $denied;
	}
	if ( 'delete' === $action ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! wp_is_file_mod_allowed( 'plugins' ) || 'direct' !== get_filesystem_method( array(), WP_PLUGIN_DIR ) || ! wp_is_writable( WP_PLUGIN_DIR ) || ! wp_is_writable( WP_PLUGIN_DIR . '/' . dirname( $file ) ) ) {
			return $denied;
		}
	}
	return $report;
}

/**
 * Consume the signed review by changing the site journal before any third-party hook.
 *
 * @param string|null $before Original journal bytes.
 * @param array       $row Next state.
 */
function record( ?string $before, array $row ): bool {
	$bytes = wp_json_encode( $row );
	if ( ! $bytes ) {
		return false;
	}
	$changed = null === $before ? R\insert_lock( JOURNAL, $bytes ) : 1 === R\replace_option_bytes( JOURNAL, $before, $bytes );
	return $changed && R\append_audit( AUDIT, $row, 100 );
}

/**
 * Compare the current physical installation to the intended result.
 *
 * @param array $row Stored operation.
 */
function observed( array $row ): bool {
	$file = $row['plugin'];
	wp_clean_plugins_cache( false );
	$plugins = get_plugins();
	$active  = get_option( 'active_plugins' );
	if ( ! is_array( $active ) || maybe_serialize( $active ) !== R\option_bytes( 'active_plugins' ) || $row['active_after'] !== $active ) {
		return false;
	}
	$dir = WP_PLUGIN_DIR . '/' . dirname( $file );
	clearstatcache( true );
	if ( 'delete' === $row['operation'] ) {
		return ! isset( $plugins[ $file ] ) && ! file_exists( $dir ) && ! is_link( $dir ) && is_readable( WP_PLUGIN_DIR );
	}
	return ( $plugins[ $file ]['Version'] ?? null ) === $row['version'] && tree( $dir )['fingerprint'] === $row['package_sha256'];
}

/**
 * Native core actions. Block interactive credential prompts and guard last-minute target changes.
 *
 * @throws \RuntimeException If the target changes before deletion.
 * @param array $row Pending record.
 * @param array $lock Current lock holder.
 */
function change( array $row, array $lock ): bool {
	$file = $row['plugin'];
	if ( 'reactivate' === $row['operation'] ) {
		return null === activate_plugin( $file, '', false, false );
	}
	if ( 'deactivate' === $row['operation'] ) {
		deactivate_plugins( $file, false, false );
		return true;
	}
	$guard   = static function ( $target ) use ( $file, $row, $lock ) {
		global $wp_filesystem;
		if ( $target !== $file || ! held( $lock ) || R\option_bytes( 'active_plugins' ) !== maybe_serialize( $row['active_after'] ) ||
		is_plugin_active( $file ) || ! allowed( 'delete', $file ) ||
		! is_object( $wp_filesystem ) || \WP_Filesystem_Direct::class !== get_class( $wp_filesystem ) || untrailingslashit( $wp_filesystem->wp_plugins_dir() ) !== WP_PLUGIN_DIR ||
		tree( WP_PLUGIN_DIR . '/' . dirname( $file ) )['fingerprint'] !== $row['package_sha256'] ) {
			throw new \RuntimeException();
		}
	};
	$protect = static fn( $path ) => is_string( $path ) && str_starts_with( $path, WPMU_PLUGIN_DIR . '/' ) ? '' : $path;
	if ( 'health-check/health-check.php' === $file && troubleshooting() ) {
		return false;
	}
	if ( defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		return false;
	}
	$credentials = static fn() => true;
	add_action( 'pre_uninstall_plugin', $guard, PHP_INT_MAX );
	add_action( 'delete_plugin', $guard, PHP_INT_MAX );
	add_filter( 'wp_delete_file', $protect, PHP_INT_MAX );
	add_filter( 'request_filesystem_credentials', $credentials, PHP_INT_MAX );
	try {
		return true === delete_plugins( array( $file ) );
	} finally {
		remove_filter( 'request_filesystem_credentials', $credentials, PHP_INT_MAX );
		remove_filter( 'wp_delete_file', $protect, PHP_INT_MAX );
		remove_action( 'pre_uninstall_plugin', $guard, PHP_INT_MAX );
		remove_action( 'delete_plugin', $guard, PHP_INT_MAX );
	}
}

/**
 * Sign the exact review including previous consumption state, or execute once.
 *
 * @param string      $tool Operation stage.
 * @param array       $input Validated arguments.
 * @param string|null $before Last journal bytes.
 * @param array       $last Last journal entry.
 * @param array       $lock Current holder.
 */
function process( string $tool, array $input, ?string $before, array $last, array $lock ): array|\WP_Error {
	$args   = array_diff_key( $input, array_flip( array( 'expires', 'review', 'proof' ) ) );
	$report = review( $args, $last );
	if ( is_wp_error( $report ) ) {
		return $report;
	}
	$expires = $input['expires'] ?? time() + 600;
	$actor   = get_current_user_id();
	ksort( $args );
	$signature = hash_hmac( 'sha256', maybe_serialize( array( C\VERSION, $args, $actor, $expires, $report, $before, C\settings() ) ), wp_salt() );
	if ( 'preview-plugin-change' === $tool ) {
		return array(
			'target'  => $report,
			'request' => $args,
			'expires' => $expires,
			'review'  => $signature,
		);
	}
	if ( ! hash_equals( $signature, $input['review'] ) || time() >= $expires || ! held( $lock ) || ! authorised( 'apply', $signature, $input ) ) {
		return R\error( 'plugin_stale', 'Preview expired, used or changed.', 409 );
	}
	$active = get_option( 'active_plugins' );
	if ( 'deactivate' === $args['operation'] ) {
		// Core unsets the matching entry and preserves the remaining numeric keys.
		$active = array_diff( $active, array( $args['plugin'] ) );
	}
	if ( 'reactivate' === $args['operation'] ) {
		$active[] = $args['plugin'];
		sort( $active );
	}
	$row       = $args + array(
		'actor'        => $actor,
		'time'         => time(),
		'request'      => request_id(),
		'phase'        => 'started',
		'id'           => wp_generate_uuid4(),
		'active_after' => $active,
	);
	$uncertain = R\error( 'plugin_uncertain', 'Stop and read the site journal and installed files independently. Never replay.', 409 );
	if ( ! record( $before, $row ) ) {
		return $uncertain;
	}
	$pending = wp_json_encode( $row );
	if ( inspect( $args['plugin'] ) !== $report || time() >= $expires || ! held( $lock ) || ! allowed( $args['operation'], $args['plugin'] ) || 'complete' !== C\PluginInventory\inventory_state( C\Resources\snapshot(), false ) ) {
		return $uncertain;
	}
	if ( R\option_bytes( JOURNAL ) !== $pending ) {
		return $uncertain;
	}
	$success      = change( $row, $lock );
	$row['phase'] = $success && observed( $row ) ? 'awaiting_verification' : 'uncertain';
	if ( ! record( $pending, $row ) || 'uncertain' === $row['phase'] ) {
		return $uncertain;
	}
	return array(
		'id'    => $row['id'],
		'phase' => $row['phase'],
	);
}

/**
 * Enforce a separate read and operator verification. Missing outcomes stay outstanding.
 *
 * @param string      $tool Stage.
 * @param array       $args Validated inputs.
 * @param string|null $before Journal bytes.
 * @param array       $last Last site action.
 */
function status( string $tool, array $args, ?string $before, array $last ): array|\WP_Error {
	$verify = 'verify-plugin-change' === $tool;
	if ( ! $last || $args['plugin'] !== $last['plugin'] || $last['site_url'] !== $args['site_url'] || $last['native_endpoint'] !== $args['native_endpoint'] ) {
		return $verify ? R\error( 'plugin_receipt', 'No matching operation.', 409 ) : array(
			'pending'     => $last && 'verified' !== $last['phase'],
			'last_plugin' => $last['plugin'] ?? null,
		);
	}
	$result            = array_intersect_key( $last, array_flip( array( 'id', 'plugin', 'version', 'actor', 'time', 'operation', 'phase' ) ) );
	$result['matches'] = observed( $last );
	if ( ! $result['matches'] || 'awaiting_verification' !== $last['phase'] || request_id() === $last['request'] || get_current_user_id() !== $last['actor'] ) {
		return $verify ? R\error( 'plugin_state', 'Check the installation independently in a fresh request.', 409 ) : $result;
	}
	$receipt = hash_hmac( 'sha256', $before, wp_salt() );
	if ( ! $verify ) {
		return $result + array( 'receipt' => $receipt );
	}
	if ( ! hash_equals( $receipt, $args['receipt'] ) || ! authorised( 'verify', $receipt, $args ) || ! allowed( $last['operation'], $last['plugin'] ) ) {
		return R\error( 'plugin_receipt', 'Check verification authority and receipt.', 403 );
	}
	$last['phase']            = 'verified';
	$last['verified_at']      = time();
	$last['public_check_ref'] = $args['public_check_ref'];
	return record( $before, $last ) ? array(
		'phase' => 'verified',
		'id'    => $last['id'],
	) : R\error( 'plugin_journal', 'Reconcile records before continuing.', 409 );
}

/**
 * Check ownership before committing.
 *
 * @phpstan-impure
 * @param array $lock Name and value.
 */
function held( array $lock ): bool {
	return R\option_bytes( $lock[0] ) === $lock[1] && time() < json_decode( $lock[1], true )['expires'];
}

/**
 * Enforce permission and scope independently of bridge discovery.
 *
 * @param string $tool Registered operation.
 * @param array  $args Tool arguments.
 */
function execute( string $tool, array $args ): array|\WP_Error {
	$denied = R\error( 'plugin_scope', 'Check the bound site, endpoint, administrator and inputs.', 403 );
	if ( ! isset( TOOLS[ $tool ] ) || true !== C\PluginInventory\permission() || ! current_user_can( 'activate_plugins' ) || is_multisite() || ! C\feature_enabled( 'generatepress_bridge' ) ) {
		return $denied;
	}
	$fields = fields( $tool );
	if ( array_diff_key( $args, $fields ) || array_diff_key( $fields, $args ) ) {
		return $denied;
	}
	foreach ( $fields as $key => $spec ) {
		if ( true !== rest_validate_value_from_schema( $args[ $key ], $spec ) || ( 'integer' === $spec['type'] ? ! is_int( $args[ $key ] ) : ! is_string( $args[ $key ] ) ) ) {
			return $denied;
		}
	}
	if ( C\bound_site() !== $args['site_url'] || C\current_identity()['home'] !== $args['site_url'] || C\connection_details()['generatepress_mcp'] !== $args['native_endpoint'] || ! preg_match( '#^[a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)?\.php$#D', $args['plugin'] ) ) {
		return $denied;
	}
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$reading = 'get-plugin-change-status' === $tool;
	if ( ! $reading && 'complete' !== C\PluginInventory\inventory_state( C\Resources\snapshot(), false ) ) {
		return R\error( 'plugin_pressure', 'Defer changes and later sites.', 503 );
	}
	if ( 'inspect-plugin' === $tool ) {
		return array_intersect_key( $args, array_flip( array( 'site_url', 'native_endpoint' ) ) ) + array(
			'deactivation_enabled' => C\feature_enabled( 'plugin_deactivation' ),
			'deletion_enabled'     => C\feature_enabled( 'plugin_deletion' ),
			'signing_ready'        => ! empty( C\settings()['plugin_review_key'] ) && function_exists( 'sodium_crypto_sign_verify_detached' ),
		) + inspect( $args['plugin'] );
	}
	$lock = $reading ? array() : R\lock_item( 'plugin_management', 1 );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		$before = R\option_bytes( JOURNAL );
		$last   = null === $before ? array() : json_decode( (string) $before, true );
		if ( null !== $before && ( ! is_array( $last ) || ! isset( TARGETS[ $last['plugin'] ?? '' ], $last['phase'] ) ) ) {
			return $denied;
		}
		if ( $reading || 'verify-plugin-change' === $tool ) {
			return status( $tool, $args, $before, $last );
		}
		return process( $tool, $args, $before, $last, $lock );
	} catch ( \Throwable ) {
		return R\error( 'plugin_interrupted', 'Stop. Check current state, recovery and audit before proceeding.', 409 );
	} finally {
		if ( $lock ) {
			R\conditional_delete( $lock[0], $lock[1] );
		}
	}
}

/** Register only these explicit operations on a bound single site. */
function register(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! C\is_bound() || is_multisite() ) {
		return;
	}
	foreach ( TOOLS as $name => $description ) {
		$fields = fields( $name );
		wp_register_ability(
			'church-connector/' . $name,
			array(
				'category'            => 'church-connector',
				'label'               => ucfirst( str_replace( '-', ' ', $name ) ),
				'description'         => $description,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $fields,
					'required'             => array_keys( $fields ),
					'additionalProperties' => false,
				),
				'permission_callback' => static fn(): bool => true === C\PluginInventory\permission() && current_user_can( 'activate_plugins' ),
				'execute_callback'    => static fn( array $args ) => execute( $name, $args ),
				'meta'                => array(
					'show_in_rest' => false,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => in_array( $name, array( 'inspect-plugin', 'get-plugin-change-status' ), true ),
						'destructive' => 'apply-plugin-change' === $name,
					),
				),
			)
		);
	}
}
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register' );
