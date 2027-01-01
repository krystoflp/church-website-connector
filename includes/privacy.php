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
	$issues = field_issues( $config );
	if ( $issues ) {
		return error( reset( $issues ) );
	}
	return $config;
}

/**
 * Read saved text only. Classic GeneratePress Elements store Hook code separately.
 *
 * @param \WP_Post $post Source post.
 */
function source_text( \WP_Post $post ): string {
	$text = $post->post_content;
	if ( 'gp_elements' === $post->post_type ) {
		$source = get_post_meta( $post->ID, \ChurchWebsiteConnector\ClassicHooks\KEYS['source'], true );
		if ( is_string( $source ) && '' !== $source && $text !== $source ) {
			$text .= "\n" . $source;
		}
	}
	return $text;
}

/**
 * Check access before showing a source or any private inspection details.
 *
 * @param int $id Selected post.
 */
function source_access( int $id ): bool {
	$type = get_post_type( $id );
	return $type && post_type_exists( $type ) && current_user_can( 'edit_post', $id ) && current_user_can( 'read_post', $id ) &&
		( 'gp_elements' !== $type || current_user_can( 'edit_theme_options' ) );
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
		if ( ! is_int( $id ) || $id < 1 || ! source_access( $id ) ) {
			return error( 'Check source access.' );
		}
		$post = get_post( $id );
		if ( ! $post ) {
			return error( 'Missing source.' );
		}
		$body = source_text( $post );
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
	if ( ! empty( $data['suspended'] ) ) {
		return 'suspended';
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
 * @param string     $action Requested operation.
 * @param array      $args Operation fields.
 * @param array|null $locations Optional WordPress screen output, kept out of persisted state and tool errors.
 */
function changes( string $action, array $args, ?array &$locations = null ): array|\WP_Error {
	if ( ! permitted() && ! ( in_array( $action, array( 'stop', 'suspend' ), true ) && current_user_can( 'manage_options' ) && ! is_multisite() ) ) {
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
		$name  = private_name( 'draft' );
		$draft = pending_review();
		$work  = private_record( 'work' );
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
			return array( 'outcome' => ! $draft || $draft['reference'] !== $token ? 'unknown' : ( ! current_review( $draft, $data, false ) ? 'superseded' : ( $draft['expires'] <= time() ? 'expired' : 'pending' ) ) );
		}
		if ( isset( $args['editor'] ) && 'suspend' !== $action ) {
			if ( ( $work['key'] ?? '' ) !== $args['editor'] || ( $draft['reference'] ?? '' ) !== $args['reference'] || $args['revision'] !== $data['revision'] ) {
				return error( __( 'Another window changed this review, draft or website. Keep a copy of your edits and reopen Overview.', 'church-website-connector' ) );
			}
		}
		if ( in_array( $action, array( 'save', 'edit', 'forget', 'scan', 'prepare' ), true ) ) {
			if ( $draft && ! delete_option( $name ) ) {
				return error( __( 'Could not withdraw the previous review. Check its status.', 'church-website-connector' ) );
			}
			$editing = $draft['config'] ?? null;
			$draft   = array();
			if ( 'scan' === $action ) {
				return save_scan( $args['ids'] );
			}
			if ( 'forget' === $action ) {
				if ( $work && ! delete_option( private_name( 'work' ) ) ) {
					return error( __( 'Could not remove the private draft. Check Overview.', 'church-website-connector' ) );
				}
				return array( 'outcome' => 'removed' );
			}
			if ( 'edit' === $action ) {
				$args['config'] = $editing ?? $work['config'] ?? $data['config'];
			}
			$work = array(
				'site'     => home_url(),
				'key'      => wp_generate_uuid4(),
				'enabled'  => array_filter( SERVICES, static fn( $key ) => ! empty( $args[ 'use_' . $key ] ) || ! empty( $args['config'][ $key ] ), ARRAY_FILTER_USE_KEY ),
				'config'   => $args['config'],
				'time'     => time(),
				'revision' => $data['revision'],
			);
			if ( ! update_option( private_name( 'work' ), $work, false ) ) {
				return error( __( 'Could not save your private draft. Keep this window open.', 'church-website-connector' ) );
			}
			if ( 'prepare' !== $action ) {
				return array( 'outcome' => 'saved' );
			}
			$action = 'preview';
		}
		if ( 'prepare_saved' === $action ) {
			if ( empty( $work['config'] ) || array_diff_key( array_filter( $work['enabled'] ), enabled( $work['config'] ) ) ) {
				return error( __( 'Complete your draft before review.', 'church-website-connector' ) );
			}
			$args['config'] = $work['config'];
			$action         = 'preview';
		}
		if ( 'reinstate' === $action ) {
			if ( ! suspended( $data ) ) {
				return error( __( 'Check the current service status.', 'church-website-connector' ) );
			}
			$args['config'] = $data['config'];
			$action         = 'preview';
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
			if ( $draft && ! delete_option( $name ) ) {
				return error( __( 'Could not replace the pending review. Check its status.', 'church-website-connector' ) );
			}
			if ( ! is_array( $args['config'] ?? null ) ) {
				return error( 'Supply a complete configuration.' );
			}
			$config = validate( $args['config'] );
			if ( is_wp_error( $config ) ) {
				return $config;
			}
			if ( ! empty( $args['repeat_check'] ) && isset( $args['editor'] ) ) {
				$selected = array_keys( private_record( 'scan' )['rows'] ?? array() );
				if ( $selected ) {
					$checked = save_scan( $selected, true );
					if ( is_wp_error( $checked ) ) {
						return $checked;
					}
				}
			}
			if ( ! empty( $config['analytics'] ) && conflicts( $config, $locations ) ) {
				return error( __( 'An independent Google tag was found. Resolve it at source and check again before enabling analytics.', 'church-website-connector' ) );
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
				'selection'      => selected_evidence(),
				'work'           => isset( $args['editor'], $work['config'] ) && ! array_diff_assoc( $config, $work['config'] ) && ! array_diff_assoc( $work['config'], $config ) ? $work['key'] : '',
				'before'         => $data['config'],
				'changed'        => array_keys( array_diff_assoc( $config + array_fill_keys( array_keys( FIELDS ), '' ), $data['config'] + array_fill_keys( array_keys( FIELDS ), '' ) ) ),
				'services'       => enabled( $config ),
				'affected_pages' => lines( $config['pages'] ?? '' ),
				'reconsider'     => array_values( array_filter( array_keys( SERVICES ), static fn( $key )=> ! empty( $config[ $key ] ) && renew( $data['config'], $config, $key ) ) ),
				'after'          => mode( $config ),
				'steps'          => 'Check sources, fallback links, disclosures, cache variants and signed-out requests. Temporarily suspend managed services if needed.',
			);
			if ( ! update_option( $name, $draft, false ) ) {
				return error( 'Could not save review.' );
			}
			return $draft;
		}
		if ( 'suspend' === $action ) {
			if ( ! enabled( $data['config'] ) || suspended( $data ) || ( $args['revision'] ?? null ) !== $data['revision'] ) {
				return error( __( 'Check which services are currently active before suspending them.', 'church-website-connector' ) );
			}
			$data['suspended'] = true;
			++$data['revision'];
			$token = wp_generate_uuid4();
		} elseif ( 'check' === $action ) {
			if ( suspended( $data ) || ! $data['config'] || ( $args['revision'] ?? null ) !== $data['revision'] || ! in_array( $args['result'], array( 'unexpected-activity', 'verified-on-sampled-pages' ), true ) || ! $args['scope'] ) {
				return error( 'Check the active revision, result and evidence scope.' );
			}
			if ( 'verified-on-sampled-pages' === $args['result'] && ( in_array( review_state( $data ), array( 'blocked', 'unexpected-activity' ), true ) || evidence( $data['config'] ) !== ( $data['source_hash'] ?? null ) ) ) {
				return error( 'Resolve and preview a safe configuration first.' );
			}
			if ( 'verified-on-sampled-pages' === $args['result'] && get_option( 'cwc_privacy_generation', 0 ) !== $data['generation'] ) {
				return error( 'Review changed sources first.' );
			}
			$data['checks'] = array(
				'time'     => time(),
				'revision' => $data['revision'],
				'user'     => $user,
				'scope'    => $args['scope'],
				'result'   => $args['result'],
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
				if ( 'apply' !== $action || ! current_review( $draft, $data ) ) {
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
			unset( $data['suspended'] );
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
		wp_cache_delete( STATE, 'options' );
		if ( state() !== $data ) {
			return error( 'Check operation status before retrying.' );
		}
		if ( 'apply' === $action && ! empty( $draft['work'] ) && ( $work['key'] ?? '' ) === $draft['work'] ) {
			delete_option( private_name( 'work' ) );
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
require_once __DIR__ . '/privacy-review.php';
require_once __DIR__ . '/privacy-admin.php';
require_once __DIR__ . '/privacy-public.php';
