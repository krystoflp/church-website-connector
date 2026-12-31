<?php
/**
 * Optional per-site privacy controls.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\Privacy;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\RestTools as R;
defined( 'ABSPATH' ) || exit;

const STATE    = 'church_connector_privacy';
const SERVICES = array(
	'analytics' => 'Google Analytics',
	'video'     => 'YouTube',
	'map'       => 'Google Maps',
);
const FIELDS   = array(
	'organisation'   => 'Organisation and privacy contact',
	'notice'         => 'Published local information page ID',
	'essential'      => 'Essential functions, storage, durations and assessment',
	'analytics'      => 'GA4 measurement ID (empty disables analytics)',
	'pages'          => 'Approved public page IDs for analytics, one per line',
	'video'          => 'Approved YouTube IDs, one per line',
	'map'            => 'Approved street addresses, one per line',
	'analytics_info' => 'Analytics disclosure',
	'video_info'     => 'Video disclosure',
	'map_info'       => 'Map disclosure',
	'review'         => 'Private review reference covering sources, permissions, evidence, removal and footer',
	'colour'         => 'Accent colour, dark hex on white',
);
const TOOLS    = array(
	'get-privacy-status'        => 'Read settings, review status and recent evidence without crawling.',
	'inspect-privacy-sources'   => 'Inspect selected editable content for potential external services without executing it.',
	'preview-privacy-change'    => 'Review a complete privacy configuration before applying it.',
	'apply-privacy-change'      => 'Apply the administrator’s current reviewed configuration once.',
	'get-privacy-change-status' => 'Reconcile a privacy review reference without retrying.',
	'discard-privacy-change'    => 'Invalidate the current administrator’s pending review.',
);

/** Read the private site configuration with safe unconfigured defaults. */
function state(): array {
	$data = get_option( STATE, array() );
	return ( is_array( $data ) ? $data : array() ) + array(
		'revision' => 0,
		'config'   => array(),
		'history'  => array(),
		'checks'   => array(),
	);
}

/**
 * Normalise the reviewed allowlist while preserving its ordering.
 *
 * @param string $value Newline-separated list.
 */
function lines( string $value ): array {
	return array_values( array_unique( array_filter( array_map( 'trim', explode( "\n", $value ) ), static fn( $line ): bool => '' !== $line ) ) );
}

/**
 * List the providers configured on this site.
 *
 * @param array $config Site settings.
 */
function enabled( array $config ): array {
	return array_filter( SERVICES, static fn( $key )=> ! empty( $config[ $key ] ), ARRAY_FILTER_USE_KEY );
}

/**
 * Derive the minimum applicable visitor interface.
 *
 * @param array $config Site settings.
 */
function mode( array $config ): string {
	return ! $config ? 'off' : ( ! empty( $config['analytics'] ) ? 'site-wide' : ( enabled( $config ) ? 'on-request' : 'information' ) );
}

/**
 * Return a review failure without exposing submitted data.
 *
 * @param string $message Administrator guidance.
 */
function error( string $message ): \WP_Error {
	return R\error( 'privacy_review', $message, 409 );
}

/** Restrict changes to administrators on the bound single site. */
function permitted(): bool {
	return ! is_multisite() && current_user_can( 'manage_options' ) && C\is_bound();
}

/**
 * Check publication, password protection and local ownership.
 *
 * @param int $id Public page ID, or zero for a non-measured page.
 */
function notice_ok( int $id ): bool {
	$page = get_post( $id );
	return $id > 0 && $page && 'page' === $page->post_type && 'publish' === $page->post_status && '' === $page->post_password && str_starts_with( (string) get_permalink( $id ), trailingslashit( home_url() ) );
}

/** Use the shared stable WP Rocket support policy. */
function compatibility(): array {
	if ( defined( 'WP_ROCKET_VERSION' ) && ! C\RocketUpdates\supported( WP_ROCKET_VERSION ) ) {
		return array( 'privacy' => C\FeatureErrors\problem( 'Optional service activation', 'WP Rocket', (string) WP_ROCKET_VERSION, C\RocketUpdates\MINIMUM, null, '', 'Managed loading remains off.' ) );
	}
	return array();
}

/**
 * Check the complete configuration again at apply time.
 *
 * @param array $settings Proposed settings.
 */
function validate( array $settings ): array|\WP_Error {
	if ( ! $settings ) {
		return array();
	}
	if ( array_diff_key( $settings, FIELDS ) || array_diff_key( FIELDS, $settings ) ) {
		return error( 'Supply exactly the documented fields.' );
	}
	$config = array();
	foreach ( FIELDS as $key => $label ) {
		$value = $settings[ $key ];
		if ( ! is_string( $value ) || strlen( $value ) > 4096 || trim( $value ) !== sanitize_textarea_field( $value ) ) {
			return error( 'Use plain text only for ' . $label );
		}
		$config[ $key ] = trim( $value );
	}
	if ( ! preg_match( '/^[1-9][0-9]{0,9}$/D', $config['notice'] ) || ! notice_ok( (int) $config['notice'] ) || ! $config['organisation'] || ! $config['essential'] || ! preg_match( '/^[a-zA-Z0-9_.-]{3,80}$/D', $config['review'] ) ) {
		return error( 'Check the public page, essential information, contact and private review reference.' );
	}
	if ( ! preg_match( '/^#[0-6][0-9a-f][0-6][0-9a-f][0-6][0-9a-f]$/iD', $config['colour'] ) ) {
		return error( 'Use a dark colour with each RGB channel at most 6f.' );
	}
	if ( $config['analytics'] && ( ! preg_match( '/^G-[A-Z0-9]{6,16}$/D', $config['analytics'] ) || ! lines( $config['pages'] ) ) ) {
		return error( 'Check the GA4 destination and page list.' );
	}
	foreach ( array(
		'pages' => '/^[1-9][0-9]{0,9}$/D',
		'video' => '/^[a-zA-Z0-9_-]{11}$/D',
		'map'   => '/^[^\x00-\x1f<>]{4,180}$/uD',
	) as $key => $pattern ) {
		$list = lines( $config[ $key ] );
		if ( count( $list ) > 100 ) {
			return error( 'Review at most 100 items per list.' );
		}
		foreach ( $list as $item ) {
			if ( ! preg_match( $pattern, $item ) || ( 'pages' === $key && ( ! notice_ok( (int) $item ) || $item === $config['notice'] ) ) ) {
				return error( 'Review the approved list for ' . $key );
			}
		}
	}
	foreach ( enabled( $config ) as $key => $title ) {
		if ( strlen( $config[ $key . '_info' ] ) < 40 ) {
			return error( 'Complete the disclosure for ' . $title );
		}
	}
	return $config;
}

/**
 * Identify literal indicators in selected editable sources without rendering them.
 *
 * @param array $ids Editable post IDs.
 */
function inspect( array $ids ): array|\WP_Error {
	if ( ! $ids || count( $ids ) > 25 ) {
		return error( 'Choose 1–25 source IDs.' );
	}
	$result = array();
	foreach ( $ids as $id ) {
		if ( ! is_int( $id ) || $id < 1 || ! current_user_can( 'edit_post', $id ) ) {
			return error( 'Check source access.' );
		}
		$post = get_post( $id );
		if ( ! $post ) {
			return error( 'Missing source.' );
		}
		$body = $post->post_content;
		$hits = array();
		foreach ( array(
			'google'       => 'googletagmanager|google-analytics|gtag\s*\(|G-[A-Z0-9]{6,16}',
			'video'        => 'youtube|youtu\.be',
			'maps'         => 'google\.[^/ ]+/maps|maps\.google',
			'fonts'        => 'fonts\.google',
			'subscription' => 'substack',
			'calendar'     => 'calendar\.google|churchsuite',
			'forms'        => 'ws_form|gravityform',
			'external'     => '<iframe|<script|<embed|<object|<link|<img[^>]+https?://',
			'storage'      => 'document\.cookie|localStorage|sessionStorage|indexedDB',
		) as $name => $pattern ) {
			$count = preg_match_all( '~' . $pattern . '~i', $body );
			if ( false === $count ) {
				return error( 'Incomplete inspection.' );
			}
			if ( $count ) {
				$hits[ $name ] = $count;
			}
		}
		$result[] = array(
			'id'          => $id,
			'type'        => $post->post_type,
			'matches'     => $hits,
			'fingerprint' => hash( 'sha256', $body ),
		);
	}
	return array(
		'sources' => $result,
		'limits'  => 'Literal content only. Review hooks, snippets, blocks, templates, settings, headers and signed-out requests separately.',
	);
}

/**
 * Bind a preview to the current published inputs and installation.
 *
 * @param array $config Site settings.
 */
function evidence( array $config ): string {
	$sources = array();
	if ( $config ) {
		foreach ( array_merge( array( $config['notice'] ), lines( $config['pages'] ) ) as $id ) {
			$post      = get_post( (int) $id );
			$sources[] = array( get_permalink( (int) $id ), $post?->post_status, $post?->post_password, $post?->post_content );
		}
	}
	return hash( 'sha256', (string) wp_json_encode( array( C\VERSION, home_url(), get_stylesheet(), get_option( 'active_plugins' ), get_option( 'cwc_privacy_generation', 0 ), $sources ) ) );
}

/**
 * Distinguish sampled observations, stale evidence and blocked activation.
 *
 * @param array $data Stored site state.
 */
function review_state( array $data ): string {
	$config = $data['config'];
	if ( ! $config ) {
		return 'off';
	}
	if ( compatibility() || ! C\is_bound() || ! str_starts_with( home_url(), 'https://' ) || ! notice_ok( (int) $config['notice'] ) ) {
		return 'blocked';
	}
	if ( ( $data['version'] ?? null ) !== C\VERSION || ( $data['generation'] ?? null ) !== get_option( 'cwc_privacy_generation', 0 ) ) {
		return 'review-required';
	}
	$check = $data['checks'];
	if ( 'unexpected-activity' === ( $check['result'] ?? '' ) ) {
		return 'unexpected-activity';
	}
	if ( ! $check ) {
		return 'awaiting-checks';
	}
	return $check['time'] < time() - 30 * DAY_IN_SECONDS ? 'review-required' : $check['result'];
}

/** Supply a bounded routine status without crawling the site. */
function summary(): array {
	$data = state();
	return array(
		'revision' => $data['revision'],
		'mode'     => mode( $data['config'] ),
		'services' => array_keys( enabled( $data['config'] ) ),
		'status'   => review_state( $data ),
		'checked'  => $data['checks']['time'] ?? null,
	);
}

/** Invalidate previous public checks and pending reviews on source changes. */
function invalidate(): void {
	if ( state()['config'] || false !== get_option( 'cwc_privacy_generation', false ) ) {
		update_option( 'cwc_privacy_generation', wp_generate_uuid4(), false );
	}
}
foreach ( array( 'switch_theme', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'update_option_wp_rocket_settings', 'update_option_sidebars_widgets' ) as $event ) {
	add_action( $event, __NAMESPACE__ . '\invalidate' );
}
add_action(
	'updated_option',
	static function ( $name ) {
		if ( str_starts_with( $name, 'theme_mods_' ) ) {
			invalidate(); }
	}
);
add_action(
	'save_post',
	static function ( $id, $post ) {
		if ( wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) ) {
			return;
		}
		$cfg = state()['config'];
		if ( ( $cfg || false !== get_option( 'cwc_privacy_generation', false ) ) && ( in_array( $post->post_type, array( 'gp_elements', 'wp_block', 'wp_template', 'wp_template_part' ), true ) || in_array( (string) $id, array_merge( array( $cfg['notice'] ?? '' ), lines( $cfg['pages'] ?? '' ) ), true ) || preg_match( '~<iframe|<script|<embed|googletagmanager|youtube|maps\.google~i', $post->post_content ) ) ) {
			invalidate();
		}
	},
	10,
	2
);

/**
 * Require a new choice only for a materially changed service.
 *
 * @param array  $old Previous settings.
 * @param array  $next Proposed settings.
 * @param string $key Provider name.
 */
function renew( array $old, array $next, string $key ): bool {
	foreach ( array_merge( array( 'organisation', 'notice', $key, $key . '_info' ), 'analytics' === $key ? array( 'pages' ) : array() ) as $field ) {
		if ( ( $old[ $field ] ?? null ) !== ( $next[ $field ] ?? null ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Serialise changes and consume the current administrator’s reviewed draft once.
 *
 * @param string $action Requested operation.
 * @param array  $args Operation fields.
 */
function changes( string $action, array $args ): array|\WP_Error {
	if ( ! permitted() && ! ( 'stop' === $action && current_user_can( 'manage_options' ) && ! is_multisite() ) ) {
		return error( 'An administrator on the bound website is required.' );
	}
	$lock = 'status' === $action ? array() : R\lock_item( 'privacy', 1 );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		wp_cache_delete( STATE, 'options' );
		$data  = state();
		$user  = get_current_user_id();
		$name  = 'cwc_privacy_draft_' . $user;
		$draft = get_option( $name, array() );
		$token = $args['reference'] ?? '';
		if ( 'status' === $action ) {
			foreach ( array_reverse( $data['history'] ) as $row ) {
				if ( $row['reference'] === $token ) {
					return array(
						'outcome'  => 'applied',
						'revision' => $row['revision'],
					);
				}
			}
			return array( 'outcome' => ! $draft || $draft['reference'] !== $token ? 'unknown' : ( $draft['revision'] !== $data['revision'] ? 'superseded' : ( $draft['expires'] <= time() ? 'expired' : 'pending' ) ) );
		}
		if ( 'restore' === $action ) {
			$previous = null;
			foreach ( $data['history'] as $entry ) {
				if ( ( $args['restore'] ?? null ) === $entry['revision'] && $entry['config'] && 'verified-on-sampled-pages' === ( $entry['checks']['result'] ?? null ) ) {
					$previous = $entry['config'];
				}
			}
			if ( ! $previous ) {
				return error( 'Select a previously checked configuration.' );
			}
			$args['config'] = $previous;
			$action         = 'preview';
		}
		if ( 'preview' === $action ) {
			if ( ( $args['revision'] ?? null ) !== $data['revision'] ) {
				return error( 'Read the current revision first.' );
			}
			if ( ! is_array( $args['config'] ?? null ) ) {
				return error( 'Supply a complete configuration.' );
			}
			$config = validate( $args['config'] );
			if ( is_wp_error( $config ) ) {
				return $config;
			}
			if ( $config && compatibility() ) {
				return error( compatibility()['privacy']['message'] );
			}
			if ( $config && ( ! str_starts_with( home_url(), 'https://' ) || ! str_starts_with( admin_url(), trailingslashit( home_url() ) ) ) ) {
				return error( 'Check the secure same-site endpoint.' );
			}
			add_option( 'cwc_privacy_generation', 'initial', '', false );
			$draft = array(
				'reference'      => wp_generate_uuid4(),
				'revision'       => $data['revision'],
				'site'           => home_url(),
				'expires'        => time() + 600,
				'config'         => $config,
				'evidence'       => evidence( $config ),
				'before'         => $data['config'],
				'changed'        => array_keys( array_diff_assoc( $config + array_fill_keys( array_keys( FIELDS ), '' ), $data['config'] + array_fill_keys( array_keys( FIELDS ), '' ) ) ),
				'services'       => enabled( $config ),
				'affected_pages' => lines( $config['pages'] ?? '' ),
				'reconsider'     => array_values( array_filter( array_keys( SERVICES ), static fn( $key )=> ! empty( $config[ $key ] ) && renew( $data['config'], $config, $key ) ) ),
				'after'          => mode( $config ),
				'steps'          => 'Check sources, fallback links, disclosures, cache variants and signed-out requests. Stop managed services for recovery.',
			);
			if ( ! update_option( $name, $draft, false ) ) {
				return error( 'Could not save review.' );
			}
			return $draft;
		}
		if ( 'check' === $action ) {
			if ( ! $data['config'] || ( $args['revision'] ?? null ) !== $data['revision'] || ! in_array( $args['result'], array( 'unexpected-activity', 'verified-on-sampled-pages' ), true ) || ! $args['scope'] ) {
				return error( 'Check the active revision, result and evidence scope.' );
			}
			if ( 'verified-on-sampled-pages' === $args['result'] && ( in_array( review_state( $data ), array( 'blocked', 'unexpected-activity' ), true ) || evidence( $data['config'] ) !== ( $data['source_hash'] ?? null ) ) ) {
				return error( 'Resolve and preview a safe configuration first.' );
			}
			if ( get_option( 'cwc_privacy_generation', 0 ) !== $data['generation'] ) {
				return error( 'Review changed sources first.' );
			}
			$data['checks'] = array(
				'time'   => time(),
				'user'   => $user,
				'scope'  => $args['scope'],
				'result' => $args['result'],
			);
			++$data['revision'];
			$token = wp_generate_uuid4();
		} else {
			if ( 'stop' !== $action ) {
				if ( ! $draft || $draft['reference'] !== $token ) {
					return error( 'Review reference unavailable.' );
				}
				if ( 'discard' === $action ) {
					return delete_option( $name ) ? array( 'outcome' => 'discarded' ) : error( 'Check draft.' );
				}
				if ( 'apply' !== $action || home_url() !== $draft['site'] || $draft['expires'] <= time() || $draft['revision'] !== $data['revision'] || is_wp_error( validate( $draft['config'] ) ) || evidence( $draft['config'] ) !== $draft['evidence'] ) {
					return error( 'Review expired or sources changed. Preview again.' );
				}
			} else {
				$token = wp_generate_uuid4();
			}
			$next = 'stop' === $action ? array() : $draft['config'];
			foreach ( SERVICES as $key => $title ) {
				if ( empty( $next[ $key ] ) || renew( $data['config'], $next, $key ) ) {
					$data['purposes'][ $key ] = wp_generate_uuid4();
				}
			}
			$data['version']         = C\VERSION;
			$data['public_revision'] = $data['revision'] + 1;
			$data['config']          = $next;
			$data['generation']      = get_option( 'cwc_privacy_generation', 0 );
			$data['source_hash']     = evidence( $next );
			$data['checks']          = array();
			++$data['revision'];
		}
		$data['history'][] = array(
			'purposes'        => $data['purposes'] ?? array(),
			'public_revision' => $data['public_revision'] ?? 0,
			'revision'        => $data['revision'],
			'reference'       => $token,
			'time'            => time(),
			'user'            => $user,
			'action'          => $action,
			'config'          => $data['config'],
			'checks'          => $data['checks'],
			'version'         => C\VERSION,
		);
		$data['history']   = array_slice( $data['history'], -30 );
		if ( ! update_option( STATE, $data, false ) ) {
			return error( 'Check operation status before retrying.' );
		}
		delete_option( $name );
		return array(
			'reference' => $token,
			'outcome'   => 'applied',
		) + summary();
	} finally {
		if ( $lock ) {
			R\conditional_delete( $lock[0], $lock[1] );
		}
	}
}
require_once __DIR__ . '/privacy-admin.php';
require_once __DIR__ . '/privacy-public.php';
