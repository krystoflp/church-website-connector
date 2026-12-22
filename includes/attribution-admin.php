<?php
/**
 * Administrator review of site-wide structured post authorship.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Attribution;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\AdminRequest;

defined( 'ABSPATH' ) || exit;

const PAGE = 'churchweb-attribution';
const SAVE = 'church_connector_save_attribution';

/** Keep the ordinary setup page as the first destination. */
function menu(): void {
	add_submenu_page( 'church-website-connector', 'ChurchWeb Connector', 'Settings', 'manage_options', 'church-website-connector' );
	add_submenu_page( 'church-website-connector', 'Post attribution', 'Post attribution', 'manage_options', PAGE, __NAMESPACE__ . '\\screen' );
}

/** Site-specific settings screen. */
function page_url(): string {
	return admin_url( 'admin.php?page=' . PAGE );
}

/** Require administrative permission and a reviewed binding for either action. */
function permitted(): bool {
	return current_user_can( 'manage_options' ) && Connector\is_bound();
}

/**
 * Accept at most 100 explicitly named, existing local account IDs.
 *
 * @param array $input Submitted fields.
 */
function parse_choice( array $input ): ?array {
	$mode = $input['mode'] ?? null;
	$raw  = $input['accounts'] ?? null;
	if ( ! is_string( $mode ) || ! isset( MODES[ $mode ] ) || ! is_string( $raw ) || strlen( $raw ) > 2100 ) {
		return null;
	}
	$ids = array();
	if ( '' !== trim( $raw ) ) {
		foreach ( explode( ',', $raw ) as $value ) {
			$id = AdminRequest\post_id( array( 'id' => trim( $value ) ), 'id' );
			if ( ! $id || count( $ids ) >= 100 || isset( $ids[ $id ] ) || ! get_userdata( $id ) ) {
				return null;
			}
			$ids[ $id ] = $id;
		}
	}
	sort( $ids, SORT_NUMERIC );
	return array(
		'mode'     => $mode,
		'accounts' => $ids,
	);
}

/**
 * Bind the save form to the previewed choices, website, provider and settings.
 *
 * @param array $choice Proposed mode and accounts.
 * @param array $stored Original Connector options.
 */
function review_action( array $choice, array $stored ): string {
	return SAVE . '_' . hash( 'sha256', wp_json_encode( array( $choice, provider(), Connector\settings_review_action( $stored, Connector\current_identity() ) ) ) );
}

/**
 * Recheck permissions and the reviewed settings before the conditional update.
 *
 * @param array $input Confirmation request.
 */
function save( array $input ): true|\WP_Error {
	$stored   = Connector\settings();
	$identity = Connector\current_identity();
	if ( ! AdminRequest\is_post() || ! permitted() || SAVE !== ( $input['action'] ?? null ) || '1' !== ( $input['confirm'] ?? null ) ) {
		return new \WP_Error( 'attribution_permission', 'An administrator must confirm this change on the reviewed site.', array( 'status' => 403 ) );
	}
	$choice = parse_choice( $input );
	if ( ! $choice || ! is_string( $input['_wpnonce'] ?? null ) || ! wp_verify_nonce( $input['_wpnonce'], review_action( $choice, $stored ) ) ) {
		return Connector\settings_conflict();
	}
	if ( Connector\FeatureErrors\attribution( $choice ) ) {
		return Connector\settings_conflict();
	}
	$next                     = $stored;
	$next['post_attribution'] = $choice + array( 'binding' => $stored['binding_hash'] );
	$result                   = Connector\save_reviewed_settings( $next, $stored, $identity );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return preferences() === $choice ? true : Connector\settings_conflict();
}

/** Return to the reviewed settings without replaying a POST. */
function submit(): void {
	check_admin_referer( SAVE, 'cwc_confirm' );
	AdminRequest\require_form( is_string( $_POST['_wpnonce'] ?? null ) );
	$result = save( $_POST );
	if ( is_wp_error( $result ) ) {
		wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => absint( AdminRequest\error_status( $result ) ) ) );
	}
	wp_safe_redirect( add_query_arg( 'saved', '1', page_url() ) );
	exit;
}

/**
 * Return a bounded sample and a count of candidates. Per-post schema can still prevent replacement.
 *
 * @param array $choice Proposed mode and accounts.
 */
function scope( array $choice ): array {
	if ( 'off' === $choice['mode'] || ( 'technical' === $choice['mode'] && ! $choice['accounts'] ) ) {
		return array(
			'count' => 0,
			'posts' => array(),
		);
	}
	$query = new \WP_Query(
		array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'has_password'        => false,
			'author__in'          => 'technical' === $choice['mode'] ? $choice['accounts'] : array(),
			'ignore_sticky_posts' => true,
			'posts_per_page'      => 5,
			'orderby'             => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'fields'              => 'ids',
		)
	);
	return array(
		'count' => (int) $query->found_posts,
		'posts' => $query->posts,
	);
}

/**
 * Preview the original provider data in an administrator-only same-site view.
 *
 * @param int   $id     Sample post.
 * @param array $choice Proposed setting.
 */
function sample( int $id, array $choice ): void {
	$mode = $choice['mode'];
	if ( 'technical' === $mode && ! in_array( (int) get_post_field( 'post_author', $id ), $choice['accounts'], true ) ) {
		$mode = 'off';
	}
	$url = add_query_arg(
		array(
			'p'               => $id,
			'cwc_attribution' => $mode,
			'_wpnonce'        => wp_create_nonce( PAGE . $id . $mode ),
		),
		home_url( '/' )
	);
	echo '<h3>' . esc_html( get_the_title( $id ) ) . '</h3>';
	echo '<iframe title="Publisher and author JSON-LD" style="width:100%;max-width:860px;height:24em;background:white;border:1px solid #c3c4c7" src="' . esc_url( $url ) . '"></iframe>';
}

/** Render only the three relevant fields. Never buffer or replace normal public page output. */
function sample_request(): void {
	if ( ! isset( $_GET['cwc_attribution'] ) || ! permitted() ) {
		return;
	}
	$post = current_post();
	$mode = is_string( $_GET['cwc_attribution'] ) ? sanitize_key( wp_unslash( $_GET['cwc_attribution'] ) ) : '';
	if ( ! $post || ! isset( MODES[ $mode ] ) || ! is_string( $_GET['_wpnonce'] ?? null )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), PAGE . $post->ID . $mode ) ) {
		wp_die( esc_html__( 'Refresh the attribution preview.', 'church-website-connector' ), '', array( 'response' => 403 ) );
	}
	nocache_headers();
	send_frame_options_header();
	header( 'X-Robots-Tag: noindex' );
	$hook    = provider()['hook'];
	$samples = array();
	if ( $hook ) {
		add_filter(
			$hook,
			static function ( $graph, $args = null ) use ( &$samples ) {
				if ( null === $args && is_array( $graph ) ) {
					$samples[] = $graph;
				}
				return $graph;
			},
			1000,
			2
		);
		ob_start();
		wp_head();
		ob_end_clean();
	}
	$graph  = 1 === count( $samples ) ? $samples[0] : array();
	$target = identify( $graph, $post );
	echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Attribution preview</title><style>body{font:14px system-ui;color:#1d2327}pre{white-space:pre-wrap;overflow-wrap:anywhere}</style><body>';
	if ( ! $target ) {
		echo '<p>No unique post and Organisation publisher found. The Connector leaves this graph unchanged.</p>';
	} else {
		$choice  = array(
			'mode'     => $mode,
			'accounts' => array( (int) $post->post_author ),
		);
		$before  = replace_author( $graph, $post, preferences(), $target );
		$after   = replace_author( $graph, $post, $choice, $target );
		$key     = $target['key'];
		$summary = array(
			'WebSite publisher' => $target['publisher'],
			'Current author'    => $before[ $key ]['author'] ?? null,
			'Proposed author'   => $after[ $key ]['author'] ?? null,
		);
		foreach ( $summary as $label => $value ) {
			echo '<strong>' . esc_html( $label ) . '</strong><pre>' . esc_html( wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . '</pre>';
		}
	}
	echo '</body></html>';
	exit;
}

/**
 * Show candidate counts and an actual, representative publisher and credit.
 *
 * @param array $choice Proposed mode and accounts.
 */
function preview( array $choice ): void {
	$error = Connector\FeatureErrors\attribution( $choice );
	if ( $error ) {
		Connector\FeatureErrors\render( array( $error ) );
		echo '<p>The proposed attribution cannot take effect. Check compatibility before saving.</p>';
		return;
	}
	$before = scope( preferences() );
	$after  = scope( $choice );
	echo '<h2>Review the change</h2><p>' . esc_html( MODES[ preferences()['mode'] ] . ' → ' . MODES[ $choice['mode'] ] ) . '</p>';
	echo '<p>Published posts in scope before and after: <strong>' . esc_html( $before['count'] . ' → ' . $after['count'] ) . '</strong>. Only posts with an identifiable publisher and eligible credit can change.</p>';
	echo '<p>Technical accounts: ';
	foreach ( $choice['accounts'] as $id ) {
		echo esc_html( get_userdata( $id )->display_name . ' (#' . $id . ') ' );
	}
	echo $choice['accounts'] ? '</p>' : 'None</p>';
	$ids = array_values( array_unique( array_merge( $after['posts'], $before['posts'] ) ) );
	if ( $ids && provider()['hook'] ) {
		echo '<p>Examples from the current and proposed selections</p><ul>';
		foreach ( $ids as $id ) {
			echo '<li>' . esc_html( get_the_title( $id ) . ' (#' . $id . ')' ) . '</li>';
		}
		echo '</ul>';
		sample( $ids[0], $choice );
	} else {
		echo '<p>No eligible sample is available. The saved choice also covers future posts when a supported provider is active.</p>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( SAVE, 'cwc_confirm', false );
	wp_nonce_field( review_action( $choice, Connector\settings() ) );
	echo '<input type="hidden" name="action" value="' . esc_attr( SAVE ) . '"><input type="hidden" name="mode" value="' . esc_attr( $choice['mode'] ) . '"><input type="hidden" name="accounts" value="' . esc_attr( implode( ',', $choice['accounts'] ) ) . '">';
	echo '<button class="button button-primary" name="confirm" value="1">Save attribution</button> <a class="button" href="' . esc_url( page_url() ) . '">Cancel</a></form>';
}

/** Show the setting, explicit technical accounts and the read-only preview step. */
function screen(): void {
	echo '<div class="wrap"><h1>Post attribution</h1>';
	if ( ! permitted() ) {
		echo '<p>Review the website address and enable ChurchWeb first.</p></div>';
		return;
	}
	$current  = preferences();
	$provider = provider();
	echo '<p>Provider: <strong>' . esc_html( $provider['label'] ) . '</strong> · Saved choice: <strong>' . esc_html( MODES[ $current['mode'] ] ) . '</strong></p>';
	$error = Connector\FeatureErrors\attribution( $current );
	if ( $error ) {
		Connector\FeatureErrors\render( array( $error ) );
	} elseif ( ! $provider['hook'] ) {
		echo '<div class="notice notice-warning inline"><p>Attribution is inactive. One supported SEO provider must be active.</p></div>';
	}
	if ( AdminRequest\is_post() ) {
		check_admin_referer( PAGE );
		$choice = parse_choice( $_POST );
		if ( $choice ) {
			preview( $choice );
			echo '</div>';
			return;
		}
		echo '<div class="notice notice-error inline"><p>Check the mode and supply up to 100 distinct local account IDs.</p></div>';
	}
	echo '<p>Choose who is credited in structured data for existing and future posts. WordPress ownership, public bylines, pages and post content stay unchanged.</p>';
	echo '<form method="post" action="' . esc_url( page_url() ) . '">';
	wp_nonce_field( PAGE );
	$help = array(
		'all'       => 'Use the WebSite organisation for every post, including named authors. This is the default.',
		'technical' => 'Only replace a selected account’s own credit. An empty list changes nothing.',
		'off'       => 'Use the SEO provider’s original output.',
	);
	echo '<fieldset><legend><strong>Post author in JSON-LD</strong></legend>';
	foreach ( MODES as $value => $label ) {
		echo '<p><label><input type="radio" name="mode" value="' . esc_attr( $value ) . '" ' . checked( $current['mode'], $value, false ) . '> <strong>' . esc_html( $label ) . '</strong> ' . esc_html( $help[ $value ] ) . '</label></p>';
	}
	echo '</fieldset><p><label for="cwc-accounts"><strong>Technical account IDs</strong></label></p>';
	echo '<input id="cwc-accounts" name="accounts" class="regular-text" aria-describedby="cwc-accounts-help" value="' . esc_attr( implode( ', ', $current['accounts'] ) ) . '">';
	echo '<p class="description" id="cwc-accounts-help">Enter comma-separated WordPress user IDs. These are used only for technical accounts mode. Confirm each name in the preview.</p>';
	if ( current_user_can( 'list_users' ) ) {
		$users = get_users(
			array(
				'fields'  => array( 'ID', 'display_name' ),
				'number'  => 100,
				'orderby' => 'display_name',
			)
		);
		echo '<details><summary>Find a user ID (first 100 accounts)</summary><ul>';
		foreach ( $users as $user ) {
			echo '<li>' . esc_html( $user->display_name . ' (#' . $user->ID . ')' ) . '</li>';
		}
		echo '</ul></details>';
	}
	submit_button( 'Preview attribution' );
	echo '</form><p>After saving, check signed-out posts and refresh affected page caches as needed.</p></div>';
}

add_action( 'admin_post_' . SAVE, __NAMESPACE__ . '\\submit' );
add_action( 'template_redirect', __NAMESPACE__ . '\\sample_request', 0 );
