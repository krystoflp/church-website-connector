<?php
/**
 * Stable dependency versions shared by execution and readiness checks.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\DependencyVersions;

defined( 'ABSPATH' ) || exit;

const BLOCKS            = '2.5.2';
const IMAGIFY           = '2.3.6';
const BLOCKS_PRO        = '2.8.0';
const BEFORE_BLOCKS_PRO = '2.9';

/**
 * Check stable dotted releases, including vendor four-part patches.
 *
 * @param mixed       $version Installed release.
 * @param string      $minimum First supported version.
 * @param string|null $before First unreviewed series.
 */
function accepts( mixed $version, string $minimum, ?string $before = null ): bool {
	return is_string( $version ) && strlen( $version ) <= 32
		&& 1 === preg_match( '/^(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){1,3}$/D', $version )
		&& version_compare( $version, $minimum, '>=' )
		&& ( null === $before || version_compare( $version, $before, '<' ) );
}

/** Conversions require the active editor and its current block implementations. */
function conversion_ready(): bool {
	if ( ! defined( 'GENERATEBLOCKS_VERSION' ) || ! accepts( GENERATEBLOCKS_VERSION, BLOCKS ) ) {
		return false;
	}
	$registry = \WP_Block_Type_Registry::get_instance();
	return $registry->is_registered( 'generateblocks/element' ) && $registry->is_registered( 'generateblocks/text' );
}
