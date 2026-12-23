<?php
/**
 * Read-only feature diagnostics for administrators and their authenticated clients.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\FeatureErrors;

use ChurchWebsiteConnector as C;

defined( 'ABSPATH' ) || exit;

/**
 * Explain a failed dependency check without returning arbitrary plugin text.
 *
 * @param string      $feature Affected operation.
 * @param string      $plugin  Dependency label.
 * @param string      $version Loaded version.
 * @param string      $minimum First compatible version.
 * @param string|null $before  First unreviewed series.
 * @param string      $reason  More specific failure if known.
 * @param string      $impact  Visible consequence.
 */
function problem( string $feature, string $plugin, string $version, string $minimum, ?string $before, string $reason = '', string $impact = '' ): array {
	$actual = preg_match( '/^[0-9][0-9a-zA-Z.+_-]{0,39}$/D', $version ) ? $version : null;
	$reason = '' !== $reason ? $reason : match ( true ) {
		! $actual => 'version_unknown',
		version_compare( $actual, $minimum, '<' ) => 'version_too_old',
		null !== $before && version_compare( $actual, $before, '>=' ) => 'version_too_new',
		default => 'version_unsupported',
	};
	$requirement = $minimum . ' or later' . ( $before ? ', below ' . $before : '' );
	$action      = 'version_too_old' === $reason ? 'Update the plugin and recheck.' : 'Check for a compatible Connector update and recheck.';
	return array(
		'code'              => $reason,
		'severity'          => 'error',
		'feature'           => $feature,
		'plugin'            => $plugin,
		'installed_version' => $actual,
		'minimum_version'   => $minimum,
		'before_version'    => $before,
		'message'           => "$feature is unavailable. Installed $plugin " . ( $actual ?? '(unknown version)' ) . ". Required stable version $requirement. " . ( $impact ? $impact . ' ' : '' ) . $action,
	);
}

/**
 * Check attribution independently of SEO editing permissions and switches.
 *
 * @param array $choice Current or proposed settings.
 */
function attribution( array $choice ): array {
	if ( 'off' === $choice['mode'] || ( 'technical' === $choice['mode'] && ! $choice['accounts'] ) ) {
		return array();
	}
	$provider = C\Attribution\provider();
	if ( $provider['hook'] || ( ! defined( 'RANK_MATH_VERSION' ) && ! defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) ) {
		return array();
	}
	$impact = 'The SEO provider may still identify the original author in public structured data.';
	$rank   = defined( 'RANK_MATH_VERSION' );
	if ( $rank && ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) || defined( 'RANK_MATH_PRO_FILE' ) ) ) {
		return array(
			'severity' => 'error',
			'code'     => defined( 'THE_SEO_FRAMEWORK_VERSION' ) ? 'multiple_providers' : 'unsupported_edition',
			'feature'  => 'Post attribution',
			'plugin'   => defined( 'THE_SEO_FRAMEWORK_VERSION' ) ? 'Rank Math and The SEO Framework' : 'Rank Math Pro',
			'message'  => 'Post attribution is unavailable. Use one supported SEO provider, Rank Math Free or The SEO Framework. ' . $impact,
		);
	}
	$policy = C\Integrations\Seo\definition( $rank ? 'rank-math' : 'seo-framework' );
	return problem( 'Post attribution', $policy['label'], (string) constant( $policy['constant'] ), $policy['minimum'], $policy['before'], '', $impact );
}

/** Report active version blocks only. Never launch a site scan or contact a vendor. */
function collect(): array {
	if ( ! C\is_bound() ) {
		return array();
	}
	$errors = array();
	$issue  = attribution( C\Attribution\preferences() );
	if ( $issue ) {
		$errors['post_attribution'] = $issue;
	}
	foreach ( C\Integrations\FLAGS as $id => $flag ) {
		$policy = C\Integrations\definition( $id );
		if ( ! C\feature_enabled( $flag ) || ! defined( $policy['constant'] ) ) {
			continue;
		}
		$version = (string) constant( $policy['constant'] );
		if ( ! C\Integrations\version_supported( $policy, $version ) ) {
			$errors[ $id ] = problem( $policy['label'] . ' editing', $policy['label'], $version, $policy['minimum'], $policy['before'] ?? null );
		}
	}
	$rules = array(
		'generatepress'  => array( 'GeneratePress connection', 'GeneratePress AI', 'GENERATEPRESS_AI_VERSION', '1.0.0', '1.1.0', 'generatepress_bridge' ),
		'generateblocks' => array( 'Block tools', 'GenerateBlocks', 'GENERATEBLOCKS_VERSION', '2.3', null, 'generatepress_bridge' ),
		'elements'       => array( 'Elements tools', 'GP Premium', 'GP_PREMIUM_VERSION', '2.5.6', '2.6', 'rest_tools' ),
		'blocks_pro'     => array( 'Design tools', 'GenerateBlocks Pro', 'GENERATEBLOCKS_PRO_VERSION', '2.8.0', '2.9', 'rest_tools' ),
		'pdf_protection' => array( 'PDF protection', 'Imagify', 'IMAGIFY_VERSION', '2.3.1', null, 'imagify_pdf_protection' ),
		'rocket'         => array( 'Cache tools', 'WP Rocket', 'WP_ROCKET_VERSION', C\RocketUpdates\MINIMUM, null, 'generatepress_bridge' ),
		'redirection'    => array( 'Redirect management', 'Redirection', 'REDIRECTION_VERSION', C\RedirectionTools\MIN_REDIRECTION, C\RedirectionTools\NEXT_REDIRECTION, 'redirection_tools' ),
	);
	foreach ( $rules as $key => list( $name, $plugin, $constant, $min, $before, $flag ) ) {
		if ( ! defined( $constant ) || ( ! C\feature_enabled( $flag ) && ! ( 'rocket' === $key && C\feature_enabled( 'used_css' ) ) ) ) {
			continue;
		}
		$version = (string) constant( $constant );
		if ( ( 'rocket' === $key && ! C\RocketUpdates\supported( $version ) ) || '' === $version || version_compare( $version, $min, '<' ) || ( $before && version_compare( $version, $before, '>=' ) ) || ( 'redirection' === $key && ! C\RedirectionTools\supported_version( $version ) ) ) {
			$errors[ $key ] = problem( $name, $plugin, $version, $min, $before );
		}
	}
	$adapter = C\AdapterSetup\status();
	if ( $adapter['available'] && ! $adapter['compatible'] ) {
		$errors['adapter'] = problem( 'MCP access', 'MCP Adapter', $adapter['version'], C\AdapterSetup\minimum_version(), null );
	}
	$copy = C\DuplicatePost\status();
	if ( in_array( $copy['state'], array( 'outdated', 'unreviewed_version', 'version_unknown' ), true ) ) {
		$errors['yoast_duplicate_post'] = problem( 'Post duplication', 'Yoast Duplicate Post', $copy['installed_version'] ?? '', C\DuplicatePost\MINIMUM, C\DuplicatePost\NEXT_UNREVIEWED );
	}
	if ( C\feature_enabled( 'generatepress_bridge' ) ) {
		if ( defined( 'WP_ROCKET_VERSION' ) && ! C\RocketUpdates\supported( WP_ROCKET_VERSION ) ) {
			$errors['rocket_updates']  = problem( 'WP Rocket update checks and installation', 'WP Rocket', (string) WP_ROCKET_VERSION, C\RocketUpdates\MINIMUM, null );
			$errors['optimised_files'] = problem( 'Optimised file clearing', 'WP Rocket', (string) WP_ROCKET_VERSION, C\RocketUpdates\MINIMUM, null );
		}
		$file = 'relevanssi/relevanssi.php';
		if ( in_array( $file, (array) get_option( 'active_plugins', array() ), true ) && defined( 'WP_PLUGIN_DIR' ) && is_readable( WP_PLUGIN_DIR . '/' . $file ) ) {
			$version = get_file_data( WP_PLUGIN_DIR . '/' . $file, array( 'version' => 'Version' ) )['version'];
			if ( ! in_array( $version, C\Search\REVIEWED_STANDARD, true ) ) {
				$errors['search'] = exact( 'Search management', 'Relevanssi Standard', $version, C\Search\REVIEWED_STANDARD );
			}
		}
	}
	return $errors;
}

/**
 * Report restricted operations which use specific plugin internals.
 *
 * @param string $feature Operation.
 * @param string $plugin Dependency.
 * @param string $version Active version.
 * @param array  $reviewed Tested versions.
 */
function exact( string $feature, string $plugin, string $version, array $reviewed ): array {
	$error                      = problem( $feature, $plugin, $version, $reviewed[0], null, 'version_unsupported' );
	$error['reviewed_versions'] = $reviewed;
	$error['message']           = $feature . ' is unavailable with ' . $plugin . ' ' . ( $error['installed_version'] ?? '(unknown version)' ) . '. Reviewed versions are ' . implode( ', ', $reviewed ) . '. Check for a compatible Connector update.';
	return $error;
}

/**
 * Render the same explanation above the affected settings.
 *
 * @param array $errors Current dependency errors.
 */
function render( array $errors ): void {
	foreach ( $errors as $error ) {
		echo '<div class="notice notice-error inline" role="alert"><p><strong>Compatibility error</strong> ' . esc_html( $error['message'] ) . '</p></div>';
	}
}
