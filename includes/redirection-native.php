<?php
/**
 * Redirection abilities used behind the Connector's review and permission checks.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\RedirectionTools;

defined( 'ABSPATH' ) || exit;

const NATIVE = array(
	'list-redirects',
	'get-redirect',
	'match-url',
	'create-redirect',
	'update-redirect',
	'set-redirect-status',
	'delete-redirects',
	'list-groups',
	'create-group',
	'update-group',
	'set-group-status',
	'delete-groups',
	'list-404s',
);

// Keep the plugin's PHP callbacks and native editor intact. Direct public ability
// routes would bypass review, including when Connector management is switched off.
add_filter(
	'wp_register_ability_args',
	static function ( $args, $name ) {
		if ( str_starts_with( $name, 'redirection/' ) ) {
			$args['meta']['public']        = false;
			$args['meta']['show_in_rest']  = false;
			$args['meta']['mcp']['public'] = false;
		}
		return $args;
	},
	PHP_INT_MAX,
	2
);

/** Require available abilities and an active front-end redirect handler. */
function native_ready(): bool {
	if ( ! function_exists( 'red_is_disabled' ) || red_is_disabled() || ! function_exists( 'wp_get_ability' ) || doing_action( 'wp_abilities_api_init' ) ) {
		return false;
	}
	foreach ( NATIVE as $name ) {
		$ability = wp_get_ability( 'redirection/' . $name );
		if ( ! $ability || ! empty( $ability->get_meta()['public'] ) || ! empty( $ability->get_meta()['show_in_rest'] ) || ! empty( $ability->get_meta()['mcp']['public'] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Validate the result shape and identities before returning native data.
 *
 * @param string $name Allowlisted ability suffix.
 * @param array  $args Reviewed typed arguments.
 */
function native_action( string $name, array $args ): array|\WP_Error {
	$ability = in_array( $name, NATIVE, true ) ? wp_get_ability( 'redirection/' . $name ) : null;
	$invalid = error( 'response', 'Redirection ability unavailable or returned unexpected data for ' . $name, 502 );
	if ( ! $ability ) {
		return $invalid;
	}
	$data = $ability->execute( $args );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	if ( ! is_array( $data ) ) {
		return $invalid;
	}
	if ( str_starts_with( $name, 'list-' ) || 'match-url' === $name ) {
		if ( ! is_int( $data['total'] ?? null ) || ! is_array( $data['items'] ?? null ) || ! array_is_list( $data['items'] ) || count( $data['items'] ) > $data['total'] ) {
			return $invalid;
		}
		foreach ( $data['items'] as $item ) {
			if ( ! is_array( $item ) || ( 'list-404s' !== $name && ! positive_id( $item['id'] ?? null ) ) ) {
				return $invalid;
			}
		}
	} elseif ( isset( $args['ids'] ) ) {
		if ( ( $data['ids'] ?? null ) !== $args['ids'] || ( $data['missing'] ?? null ) !== array() ) {
			return $invalid;
		}
	} elseif ( ! positive_id( $data['item']['id'] ?? null ) || ( isset( $args['id'] ) && $args['id'] !== $data['item']['id'] ) ) {
		return $invalid;
	}
	return $data;
}

/**
 * Retain REST permission checks and the existing request-scoped transaction.
 *
 * @param \WP_REST_Request $request  Authorised request.
 * @param callable         $fallback Native handler for operations without abilities.
 * @param array            $args     Original typed arguments before REST coercion.
 */
function native_write( \WP_REST_Request $request, callable $fallback, array $args ) {
	$route = $request->get_route();
	if ( preg_match( '~^/redirection/v1/bulk/(redirect|group)/(enable|disable|delete)$~D', $route, $parts ) ) {
		$ids = array( 'ids' => $args['items'] );
		if ( 'delete' === $parts[2] ) {
			return native_action( 'delete-' . $parts[1] . 's', $ids );
		}
		return native_action( 'set-' . $parts[1] . '-status', $ids + array( 'status' => $parts[2] . 'd' ) );
	}
	if ( preg_match( '~^/redirection/v1/redirect(?:/([0-9]+))?$~D', $route, $parts ) && 'disabled' !== ( $args['status'] ?? '' ) ) {
		unset( $args['regex'], $args['status'] );
		return isset( $parts[1] ) ? native_action( 'update-redirect', array( 'id' => (int) $parts[1] ) + $args ) : native_action( 'create-redirect', $args );
	}
	// No ability for defaults or creation in the disabled state.
	return $fallback( $request );
}

/**
 * Only report paths composed of public resource terms.
 *
 * @param string $url Untrusted path from the grouped log.
 */
function reportable_path( string $url ): ?string {
	$path = preg_split( '/[?#]/', $url, 2 )[0];
	if ( strlen( $path ) > 150 || ! preg_match( '~^/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*(?:/|\.(?:pdf|docx?|png|jpe?g|webp|gif|svg))?$~iD', $path ) ) {
		return null;
	}
	static $terms = 'wp content uploads file files images documents downloads media assets old new missing broken archive about us home church parish team contact pastoral care ministry services service sunday worship music choir concerts news events event calendar notices notice sheet newsletter magazine bulletin bulletins newsletters magazines weekly monthly order of prayer prayers morning evening eucharist mass baptism baptisms wedding weddings funeral funerals hall hire booking bookings groups children youth safeguarding policy privacy cookies policies giving donate donations support visit welcome find map directions times opening christmas easter lent advent carols community resources forms form issue reports report annual accounts apcm pcc minutes rota sermon sermons readings pew sheets photos photo image banner logo header front page index pdf doc docx png jpg jpeg webp gif svg jan feb mar apr may jun jul aug sep oct nov dec january february march april june july august september october november december';
	$allowed      = explode( ' ', $terms );
	$lower        = strtolower( $path );
	// Recognise complete calendar units first. A date is not a sequence of arbitrary short numbers.
	$calendar = (bool) preg_match( '~(?:^|/)(?:events?|calendar|news|notices|services|sermons|archive|concerts|bulletins?)(?:/|-)~', $lower );
	$file     = (bool) preg_match( '/\.[a-z]+$/D', $lower );
	$rest     = preg_replace( '~^/wp-content/uploads/(?:19|20)[0-9]{2}/(?:0[1-9]|1[0-2])/~', '/', $lower );
	$number   = false;
	if ( $calendar || $file ) {
		$rest = preg_replace_callback(
			'~(?<=[/_-])((?:19|20)[0-9]{2}|[0-9]{1,2})([/_-])([0-9]{1,2})\2((?:19|20)[0-9]{2}|[0-9]{1,2})(?=[/_.-]|$)~',
			static function ( $parts ) use ( &$number ) {
				$first  = 4 === strlen( $parts[1] );
				$year   = $first ? $parts[1] : $parts[4];
				$day    = $first ? $parts[4] : $parts[1];
				$number = 4 === strlen( $year ) && checkdate( (int) $parts[3], (int) $day, (int) $year );
				return $number ? 'calendar' : $parts[0];
			},
			$rest,
			1
		);
	}
	foreach ( preg_split( '~[./_-]+~', $rest, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
		if ( in_array( $part, $allowed, true ) ) {
			continue;
		}
		if ( $number || ! preg_match( '/^[1-9][0-9]{0,4}$/D', $part ) ||
			( ! $calendar && ! $file && ! preg_match( '~/(?:page|issue|magazine|newsletter|report|photo|image)[/_-]~', $rest ) ) ) {
			return null;
		}
		$number = true;
	}
	return $path;
}

/**
 * Report repeated paths without exposing individual log records.
 *
 * @param array $resources Current capacity readings.
 */
function missing_paths( array $resources ): array {
	$unavailable = array( 'state' => 'unavailable' );
	if ( 'deferred' === \ChurchWebsiteConnector\PluginInventory\inventory_state( $resources, false ) ) {
		return array( 'state' => 'deferred' );
	}
	try {
		if ( is_wp_error( permission() ) || ( native_settings()['expire_404'] ?? -1 ) < 0 ) {
			return $unavailable;
		}
		global $wpdb;
		$data = native_action(
			'list-404s',
			array(
				'groupBy'   => 'url',
				'per_page'  => 100,
				'direction' => 'desc',
			)
		);
		if ( is_wp_error( $data ) || $wpdb->last_error || count( $data['items'] ) !== min( 100, $data['total'] ) ) {
			return $unavailable;
		}
		$counts = array();
		foreach ( $data['items'] as $item ) {
			if ( ! is_string( $item['url'] ?? null ) || ! positive_id( $item['count'] ?? null ) ) {
				return $unavailable;
			}
			$path = reportable_path( $item['url'] );
			if ( null !== $path ) {
				$counts[ $path ] = ( $counts[ $path ] ?? 0 ) + $item['count'];
			}
		}
		arsort( $counts );
		$items = array();
		foreach ( array_slice( $counts, 0, 10, true ) as $path => $count ) {
			if ( $count >= 2 ) {
				$items[] = array(
					'path'  => $path,
					'count' => $count,
				);
			}
		}
		return array(
			'state'   => $data['total'] ? 'filtered' : 'empty',
			'items'   => $items,
			'sampled' => $data['total'] > 100,
		);
	} catch ( \Throwable $exception ) {
		return $unavailable;
	}
}

/**
 * Run the optional aggregate only after the client validates site identity.
 *
 * @param mixed $input Bound site URL.
 */
function report_404s( $input ): array|\WP_Error {
	$check = check( $input, array( 'site_url' ) );
	if ( is_wp_error( $check ) ) {
		return $check;
	}
	return array(
		'site_url'       => \ChurchWebsiteConnector\bound_site(),
		'sampled_at_utc' => gmdate( 'c' ),
	) + missing_paths( \ChurchWebsiteConnector\Resources\snapshot() );
}
