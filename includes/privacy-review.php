<?php
/**
 * Private settings, evidence and review checks.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Return all corrections together for a complete set of plain text fields.
 *
 * @param array $cfg Submitted settings.
 */
function field_issues( array $cfg ): array {
	$issues = array();
	if ( ! preg_match( '/^[1-9][0-9]{0,9}$/D', $cfg['notice'] ) || ! notice_ok( (int) $cfg['notice'] ) ) {
		$issues['notice'] = __( 'Choose a published public page on this website.', 'church-website-connector' );
	}
	if ( ! $cfg['organisation'] ) {
		$issues['organisation'] = __( 'Give the organisation and a public contact, for example the parish office email address.', 'church-website-connector' );
	}
	if ( ! $cfg['essential'] ) {
		$issues['essential'] = __( 'Describe essential functions, storage and duration, for example a sign-in session.', 'church-website-connector' );
	}
	if ( ! preg_match( '/^[a-zA-Z0-9_.-]{3,80}$/D', $cfg['review'] ) ) {
		$issues['review'] = __( 'Use 3–80 letters, numbers, dots, underscores or hyphens, for example parish-01.', 'church-website-connector' );
	}
	if ( ! preg_match( '/^#[0-6][0-9a-f][0-6][0-9a-f][0-6][0-9a-f]$/iD', $cfg['colour'] ) ) {
		$issues['colour'] = __( 'Choose a dark colour such as #194959. Each pair must be between 00 and 6F.', 'church-website-connector' );
	}
	if ( '' !== $cfg['analytics'] && ! preg_match( '/^G-[A-Z0-9]{6,16}$/D', $cfg['analytics'] ) ) {
		$issues['analytics'] = __( 'Enter a measurement ID such as G-1234567890.', 'church-website-connector' );
	}
	if ( $cfg['analytics'] && ! lines( $cfg['pages'] ) ) {
		$issues['pages'] = __( 'Choose at least one public page to measure.', 'church-website-connector' );
	}
	foreach ( array(
		'pages' => '/^[1-9][0-9]{0,9}$/D',
		'video' => '/^[a-zA-Z0-9_-]{11}$/D',
		'map'   => '/^[^\x00-\x1f<>]{4,180}$/uD',
	) as $key => $pattern ) {
		$list = lines( $cfg[ $key ] );
		foreach ( $list as $item ) {
			if ( ! preg_match( $pattern, $item ) || ( 'pages' === $key && ( ! notice_ok( (int) $item ) || $item === $cfg['notice'] ) ) ) {
				$issues[ $key ] = match ( $key ) {
					'pages' => __( 'Choose public pages and exclude the privacy notice.', 'church-website-connector' ),
					'video' => __( 'Use one YouTube video per line, for example https://youtu.be/abcdefghijk or its 11-character ID.', 'church-website-connector' ),
					default => __( 'Use one address of 4–180 characters per line, for example Church Lane, Bedford.', 'church-website-connector' ),
				};
				break;
			}
		}
		if ( count( $list ) > 100 ) {
			$issues[ $key ] = __( 'Choose at most 100 items per list.', 'church-website-connector' );
		}
	}
	foreach ( enabled( $cfg ) as $key => $title ) {
		if ( strlen( $cfg[ $key . '_info' ] ) < 40 ) {
			/* translators: %s: provider name. */
			$issues[ $key . '_info' ] = sprintf( __( 'Complete the disclosure for %s. Include purpose, recipient, storage, duration and alternatives.', 'church-website-connector' ), $title );
		}
	}
	foreach ( $cfg as $key => $value ) {
		if ( strlen( $value ) > 4096 ) {
			$issues[ $key ] = __( 'Shorten this entry to 4,096 bytes or fewer.', 'church-website-connector' );
		}
	}
	return $issues;
}

/**
 * Accept familiar links only from known YouTube hosts.
 *
 * @param string $value Link or ID.
 */
function video_id( string $value ): string {
	if ( preg_match( '~^https://(?:(?:www\.|m\.)?youtube\.com/(?:watch\?v=|shorts/|embed/)|youtu\.be/)([a-zA-Z0-9_-]{11})(?:[?&#].*)?$~iD', $value, $match ) ) {
		return $match[1];
	}
	return $value;
}

/**
 * Per-user key for the current single site.
 *
 * @param string $kind Record type.
 */
function private_name( string $kind ): string {
	return 'cwc_privacy_' . $kind . '_' . get_current_user_id();
}

/**
 * Exclude drafts from copied websites.
 *
 * @param string $kind Record type.
 */
function private_record( string $kind ): array {
	$name = private_name( $kind );
	wp_cache_delete( $name, 'options' );
	$row = get_option( $name, array() );
	return home_url() === ( $row['site'] ?? null ) ? $row : array();
}

/** Pending authority is separate from unfinished work. */
function pending_review(): array {
	return private_record( 'draft' );
}

/**
 * Both manual suspension and an adverse check require explicit review.
 *
 * @param array $data Site state.
 */
function suspended( array $data ): bool {
	return ! empty( $data['suspended'] ) || 'unexpected-activity' === ( $data['checks']['result'] ?? '' );
}

/**
 * Identify saved Google loaders, independently of ordinary links.
 *
 * @param string $body Saved source.
 */
function google_loader( string $body ): bool {
	return (bool) preg_match( '~<script\b[^>]*\bsrc\s*=\s*["\x27]?(?:https?:)?//(?:www\.)?(?:googletagmanager\.com/(?:gtag/js|gtm\.js)|google-analytics\.com/analytics\.js)|\bgtag\s*\(\s*["\x27]config["\x27]~i', $body );
}

/**
 * Save bounded inspection results without source text or credentials.
 *
 * @param array $ids Selected posts.
 * @param bool  $repeat Never silently narrow an existing selection during a repeat check.
 */
function save_scan( array $ids, bool $repeat = false ): array|\WP_Error {
	if ( ! $ids || count( $ids ) > 25 ) {
		return error( __( 'Choose between one and 25 sources.', 'church-website-connector' ) );
	}
	$scan = array(
		'site'    => home_url(),
		'time'    => time(),
		'rows'    => array(),
		'skipped' => 0,
	);
	foreach ( $ids as $id ) {
		$result = inspect( array( $id ) );
		if ( is_wp_error( $result ) ) {
			++$scan['skipped'];
			continue;
		}
		$post                = get_post( $id );
		$text                = source_text( $post );
		$scan['rows'][ $id ] = $result['sources'][0] + array(
			'loader' => google_loader( $text ),
			'code'   => (bool) preg_match( '~<script\b|<link\b|document\.cookie|localStorage~i', $text ),
			'embed'  => (bool) preg_match( '~<(?:iframe|object|embed)\b|wp:embed~i', $text ),
			'link'   => (bool) preg_match( '~<a\b[^>]*\bhref\s*=~i', $text ),
			'footer' => 'wp_template_part' === $post->post_type && str_contains( $post->post_name, 'footer' ),
		);
	}
	if ( $repeat && $scan['skipped'] ) {
		return error( __( 'A selected source is no longer accessible. Review the selection in Check sources and try again.', 'church-website-connector' ) );
	}
	if ( ! update_option( private_name( 'scan' ), $scan, false ) && private_record( 'scan' ) !== $scan ) {
		return error( __( 'Could not record the source check. Try again.', 'church-website-connector' ) );
	}
	return array( 'outcome' => 'inspected' );
}

/** Bind the review to selected editable sources, including their current state. */
function selected_evidence(): string {
	$values = array();
	foreach ( private_record( 'scan' )['rows'] ?? array() as $id => $row ) {
		$post          = get_post( $id );
		$values[ $id ] = $post && source_access( $id ) ? array( $post->post_status, source_text( $post ) ) : null;
	}
	return hash( 'sha256', (string) wp_json_encode( $values ) );
}

/**
 * Block competing saved loaders on selected pages and published shared sources.
 *
 * @param array      $cfg Proposed settings.
 * @param array|null $locations Collect every matching ID only for the administrator screen.
 */
function conflicts( array $cfg, ?array &$locations = null ): bool {
	$shared = published_ids(
		array(
			'post_type'   => array( 'gp_elements', 'wp_block', 'wp_template', 'wp_template_part' ),
			'post_status' => 'publish',
			'fields'      => 'ids',
		)
	);
	$ids    = array_unique( array_merge( $shared, array_keys( private_record( 'scan' )['rows'] ?? array() ), lines( $cfg['pages'] ), array( $cfg['notice'] ) ) );
	foreach ( $ids as $id ) {
		$post = get_post( (int) $id );
		if ( $post && 'publish' === $post->post_status && google_loader( source_text( $post ) ) ) {
			if ( null === $locations ) {
				return true;
			}
			$locations[] = (int) $id;
		}
	}
	return ! empty( $locations );
}

/**
 * Use the same checks for the screen, status reconciliation and the locked write.
 *
 * @param array $draft Time-limited authority.
 * @param array $data Current site.
 * @param bool  $deadline Check the deadline here.
 */
function current_review( array $draft, array $data, bool $deadline = true ): bool {
	return $draft && permitted() && home_url() === $draft['site'] &&
		( ! $deadline || $draft['expires'] > time() ) && $draft['revision'] === $data['revision'] &&
		! is_wp_error( validate( $draft['config'] ) ) && evidence( $draft['config'] ) === $draft['evidence'] &&
		( $draft['selection'] ?? null ) === selected_evidence() &&
		( ! $draft['config'] || ( ! compatibility() && str_starts_with( home_url(), 'https://' ) && str_starts_with( admin_url(), trailingslashit( home_url() ) ) ) ) &&
		( empty( $draft['config']['analytics'] ) || ! conflicts( $draft['config'] ) );
}

/**
 * Fetch a bounded number of named sources in small batches.
 *
 * @param array $args Post type and order.
 */
function published_ids( array $args ): array {
	$ids = array();
	for ( $page = 1; $page <= 5; ++$page ) {
		$batch = get_posts(
			array(
				'numberposts' => 100,
				'paged'       => $page,
			) + $args
		);
		$ids   = array_merge( $ids, $batch );
		if ( count( $batch ) < 100 ) {
			break;
		}
	}
	return $ids;
}
