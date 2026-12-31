<?php
/**
 * Neutral public HTML and uncached activation.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\Privacy;

use ChurchWebsiteConnector as C;
defined( 'ABSPATH' ) || exit;


/** Scope the preference cookie to this site, including its installation path. */
function cookie_name(): string {
	return '__Host-cwc-' . substr( hash( 'sha256', home_url() ), 0, 12 );
}

/**
 * Describe the local controls without loading any provider.
 *
 * @param array $data Stored site state.
 * @param int   $id Public page ID, or zero for a non-measured page.
 */
function public_data( array $data, int $id ): array {
	$config   = $data['config'];
	$services = array();
	foreach ( enabled( $config ) as $key => $label ) {
		$services[ $key ] = $data['purposes'][ $key ];
	}
	return array(
		'revision'  => $data['public_revision'],
		'cookie'    => cookie_name(),
		'services'  => $services,
		'analytics' => $config['analytics'],
		'items'     => array(
			'video' => lines( $config['video'] ),
			'map'   => lines( $config['map'] ),
		),
		'labels'    => array(
			'changed'     => __( 'Your choices changed. Open settings to review them.', 'church-website-connector' ),
			'video'       => __( 'video', 'church-website-connector' ),
			'map'         => __( 'map', 'church-website-connector' ),
			'videoHelp'   => __( 'Loading this video connects to YouTube, which receives your IP address and may use cookies and information about your activity.', 'church-website-connector' ),
			'videoRemove' => __( 'Remove video', 'church-website-connector' ),
			'videoLoad'   => __( 'Load this video once', 'church-website-connector' ),
			'videoOff'    => __( 'Keep video off', 'church-website-connector' ),
			'mapHelp'     => __( 'Loading this map connects to Google Maps, which receives your IP address and may use cookies and information about your activity.', 'church-website-connector' ),
			'mapRemove'   => __( 'Remove map', 'church-website-connector' ),
			'mapLoad'     => __( 'Load this map once', 'church-website-connector' ),
			'mapOff'      => __( 'Keep map off', 'church-website-connector' ),
			'message0'    => __( 'Check your browser settings to remove analytics cookies.', 'church-website-connector' ),
			'message1'    => __( 'Reload this page to restart analytics.', 'church-website-connector' ),
			'message2'    => __( 'Analytics is unavailable.', 'church-website-connector' ),
			'message3'    => __( 'This item is unavailable. Use the ordinary link.', 'church-website-connector' ),
			'message4'    => __( 'Optional services are unavailable. Ordinary links still work.', 'church-website-connector' ),
			'message5'    => __( 'Your choices have been saved.', 'church-website-connector' ),
			'message6'    => __( 'Unable to save. Automatic services are off here. Clear remembered choices or check your browser settings.', 'church-website-connector' ),
			'message7'    => __( 'Privacy & cookies', 'church-website-connector' ),
			'message8'    => __( 'Show options', 'church-website-connector' ),
			'message9'    => __( 'Active one-off items: ', 'church-website-connector' ),
			'message10'   => __( 'Saved ', 'church-website-connector' ),
			'message11'   => __( ' until ', 'church-website-connector' ),
		),
		'page'      => $id,
		'endpoint'  => admin_url( 'admin-post.php?action=cwc_policy' ),
		'notice'    => get_permalink( (int) $config['notice'] ),
	);
}

/**
 * Return the uncached, public activation decision for an eligible page.
 *
 * @param int $id Public page ID, or zero for a non-measured page.
 */
function policy( int $id = 0 ): void {
	nocache_headers();
	header( 'Cache-Control: private, no-store, max-age=0, must-revalidate' );
	$data = state();
	$cfg  = $data['config'];
	$id   = $id > 0 ? $id : max( 0, (int) filter_input( INPUT_GET, 'page_id', FILTER_VALIDATE_INT ) );
	if ( ! is_ssl() || ! in_array( review_state( $data ), array( 'awaiting-checks', 'verified-on-sampled-pages' ), true ) || is_wp_error( validate( $cfg ) ) || evidence( $cfg ) !== ( $data['source_hash'] ?? null ) ) {
		wp_send_json_error( null, 403 );
	}
	$ga = in_array( (string) $id, lines( $cfg['pages'] ), true ) ? $cfg['analytics'] : '';
	wp_send_json(
		array_intersect_key( public_data( $data, $id ), array_flip( array( 'page', 'services', 'revision', 'cookie' ) ) ) + array(
			'destination' => $ga,
			'location'    => $ga ? get_permalink( $id ) : '',
			'video'       => lines( $cfg['video'] ),
			'map'         => lines( $cfg['map'] ),
		)
	);
}

/** Forget remembered decisions following a deliberate same-origin form submission. */
function clear_choice(): void {
	if ( ! is_ssl() || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || untrailingslashit( home_url() ) !== untrailingslashit( esc_url_raw( wp_unslash( $_SERVER['HTTP_ORIGIN'] ?? '' ) ) ) . (string) wp_parse_url( untrailingslashit( home_url() ), PHP_URL_PATH ) ) {
		wp_die( 'Return to the privacy page and try again.', 403 );
	}
	nocache_headers();
	$ga = state()['config']['analytics'] ?? '';
	if ( $ga ) {
		foreach ( array( '_ga', '_ga_' . substr( $ga, 2 ) ) as $key ) {
			setcookie(
				$key,
				'',
				array(
					'expires'  => 1,
					'path'     => '/',
					'secure'   => true,
					'samesite' => 'Lax',
				)
			);
		}
	}
	if ( ! setcookie(
		cookie_name(),
		'',
		array(
			'expires'  => 1,
			'path'     => '/',
			'secure'   => true,
			'samesite' => 'Lax',
		)
	) ) {
		wp_die( 'Clear this site’s cookies in your browser.' );
	}
	wp_safe_redirect( home_url( '/' ), 303 );
	exit;
}
foreach ( array( 'admin_post_', 'admin_post_nopriv_' ) as $prefix ) {
	add_action( $prefix . 'cwc_policy', __NAMESPACE__ . '\policy', 10, 0 );
	add_action( $prefix . 'cwc_clear_choice', __NAMESPACE__ . '\clear_choice' );
}

/**
 * Append reviewed service disclosures to the local information page.
 *
 * @param array $cfg Reviewed public settings.
 */
function details( array $cfg ): void {
	echo '<section class="cwc-choice"><h2>' . esc_html__( 'Cookies and similar technologies', 'church-website-connector' ) . '</h2><p>' . esc_html( $cfg['organisation'] ) . '</p><h3>' . esc_html__( 'Essential features', 'church-website-connector' ) . '</h3><p>' . esc_html( $cfg['essential'] ) . '</p>';
	foreach ( enabled( $cfg ) as $key => $label ) {
		echo '<h3>' . esc_html( $label ) . '</h3><p>' . esc_html( $cfg[ $key . '_info' ] ) . '</p>';
	}
	if ( enabled( $cfg ) ) {
		// Translators: %s is the host-specific preference cookie name.
		echo '<p>' . esc_html( sprintf( __( 'After you save a choice, our first-party preference cookie %s remembers it on this device for up to six months. Change it here at any time. Clearing it switches optional services off. Loading once applies only to that item until you leave this page. Removing a player cannot erase information already shared with its provider.', 'church-website-connector' ), cookie_name() ) ) . '</p>';
	}
	echo '</section>';
}

/**
 * Render neutral markup for the public footer or an inert administration preview.
 *
 * @param array $cfg Reviewed public settings.
 * @param bool  $preview Whether to display the inert example.
 */
function controls( array $cfg, bool $preview = false ): void {
	$notice = ! empty( $cfg['notice'] ) ? get_permalink( (int) $cfg['notice'] ) : '#';
	$labels = array(
		'analytics' => __( 'Google Analytics — measure use of this website', 'church-website-connector' ),
		'video'     => __( 'YouTube — allow embedded videos across this website', 'church-website-connector' ),
		'map'       => __( 'Google Maps — allow interactive maps across this website', 'church-website-connector' ),
	);
	echo '<section class="cwc-choice" style="--cwc-accent:' . esc_attr( $cfg['colour'] ) . '">';
	if ( $cfg['analytics'] ) {
		echo '<div data-strip ' . ( $preview ? '' : 'hidden' ) . '><strong>' . esc_html__( 'Help us improve this website', 'church-website-connector' ) . '</strong><p>' . esc_html__( 'With your permission, we’ll use Google Analytics cookies to see which pages people visit. Google receives information about your visit. Change your choice under Privacy & cookies.', 'church-website-connector' ) . '</p><button type="button" data-act="yes">' . esc_html__( 'Allow analytics', 'church-website-connector' ) . '</button> <button type="button" data-act="no">' . esc_html__( 'Reject analytics', 'church-website-connector' ) . '</button> <button type="button" data-act="edit">' . esc_html__( 'Settings', 'church-website-connector' ) . '</button> <a href="' . esc_url( $notice ) . '">' . esc_html__( 'Cookie details', 'church-website-connector' ) . '</a></div>';
	}
	echo '<a href="' . esc_url( $notice ) . '">' . esc_html__( 'Privacy & cookies', 'church-website-connector' ) . '</a> ';
	if ( enabled( $cfg ) ) {
		echo '<button type="button" data-act="edit" ' . ( $preview ? '' : 'hidden' ) . '>' . esc_html__( 'Change choices', 'church-website-connector' ) . '</button><div data-editor ' . ( $preview ? '' : 'hidden' ) . '><h2 tabindex="-1">' . esc_html__( 'Privacy & cookies', 'church-website-connector' ) . '</h2><p>' . esc_html__( 'Essential features are always available. We remember choices for up to six months on this device. Allowing a service connects automatically on relevant pages.', 'church-website-connector' ) . ' <a href="' . esc_url( $notice ) . '">' . esc_html__( 'Full details', 'church-website-connector' ) . '</a></p>';
		foreach ( enabled( $cfg ) as $key => $label ) {
			echo '<p><label><input type="checkbox" data-purpose="' . esc_attr( $key ) . '"> ' . esc_html( $labels[ $key ] ) . '</label> <small></small><br>' . esc_html( $cfg[ $key . '_info' ] ) . '</p>';
		}
		echo '<p data-temporary></p><button type="button" data-act="save">' . esc_html__( 'Save choices', 'church-website-connector' ) . '</button> <button type="button" data-act="reject">' . esc_html__( 'Reject all optional', 'church-website-connector' ) . '</button> <button type="button" data-act="accept">' . esc_html__( 'Accept all optional', 'church-website-connector' ) . '</button> <button type="button" data-act="cancel">' . esc_html__( 'Cancel', 'church-website-connector' ) . '</button></div><p role="status"></p>';
	}
	echo '</section>';
}

/** Select only public, signed-out page requests for optional measurement. */
function page_id(): int {
	return ! is_user_logged_in() && is_page() && ! is_preview() && ! is_search() && ! post_password_required() ? (int) get_queried_object_id() : 0;
}
add_action(
	'wp_enqueue_scripts',
	static function () {
		$data = state();
		if ( ! $data['config'] || ! is_ssl() || ! C\is_bound() ) {
			return;
		}
		wp_enqueue_style( 'cwc-privacy', plugins_url( 'assets/privacy.css', dirname( __DIR__ ) . '/church-website-connector.php' ), array(), C\VERSION );
		if ( enabled( $data['config'] ) ) {
			wp_enqueue_script( 'cwc-privacy', plugins_url( 'assets/privacy.js', dirname( __DIR__ ) . '/church-website-connector.php' ), array(), C\VERSION, true );
		}
	}
);
add_action(
	'wp_footer',
	static function () {
		$data = state();
		if ( ! $data['config'] || ! is_ssl() || ! C\is_bound() ) {
			return;
		}
		echo '<div data-cwc-policy="' . esc_attr( (string) wp_json_encode( public_data( $data, page_id() ) ) ) . '">';
		controls( $data['config'] );
		if ( enabled( $data['config'] ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cwc_clear_choice"><button type="submit">' . esc_html__( 'Clear remembered choices', 'church-website-connector' ) . '</button></form>';
		}
		echo '</div>';
	},
	9
);
add_filter(
	'the_content',
	static function ( $body ) {
		$cfg = state()['config'];
		if ( $cfg && C\is_bound() && is_main_query() && in_the_loop() && is_page( (int) $cfg['notice'] ) ) {
			ob_start();
			details( $cfg );
			$body .= ob_get_clean();
		}
		return $body;
	}
);

// Preserve early access to the choice controls without changing saved optimisation settings.
add_filter(
	'rocket_delay_js_exclusions',
	static function ( $exclusions ) {
		if ( is_array( $exclusions ) && enabled( state()['config'] ) && C\is_bound() ) {
			$exclusions[] = '/church-website-connector/assets/privacy\.js';
		}
		return $exclusions;
	}
);
