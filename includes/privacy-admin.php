<?php
/**
 * Administrative review and bound tools.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\Privacy;

use ChurchWebsiteConnector as C;
defined( 'ABSPATH' ) || exit;

/**
 * Dispatch a single authorised capability for the exact native endpoint.
 *
 * @param string $tool Registered tool name.
 * @param array  $input Validated input.
 */
function execute( string $tool, array $input ): array|\WP_Error {
	if ( ! permitted() || true !== C\PluginInventory\permission() || ( $input['site_url'] ?? null ) !== C\bound_site() || ( $input['native_endpoint'] ?? null ) !== C\connection_details()['generatepress_mcp'] ) {
		return error( 'Check the site and administrator.' );
	}
	return match ( $tool ) {
		'get-privacy-status'=>summary() + array(
			'config'  => state()['config'],
			'checks'  => state()['checks'],
			'fields'  => FIELDS,
			'pending' => get_option( 'cwc_privacy_draft_' . get_current_user_id(), array() )['reference'] ?? null,
		),
		'inspect-privacy-sources'=>inspect( $input['ids'] ),
		'preview-privacy-change'=>changes( 'preview', $input ),
		'get-privacy-change-status'=>changes( 'status', $input ),
		'apply-privacy-change'=>changes( 'apply', $input ),
		'discard-privacy-change'=>changes( 'discard', $input ),
		default=>error( 'Unknown operation.' ),
	};
}
add_action(
	'wp_abilities_api_init',
	static function () {
		if ( ! function_exists( 'wp_register_ability' ) || ! C\is_bound() ) {
			return;
		}
		$text = array(
			'type'      => 'string',
			'maxLength' => 4096,
		);
		foreach ( TOOLS as $name => $description ) {
			$props = array(
				'site_url'        => $text,
				'native_endpoint' => $text,
			);
			if ( 'preview-privacy-change' === $name ) {
				$props['revision'] = array(
					'type'    => 'integer',
					'minimum' => 0,
				);
				$props['config']   = array(
					'type'                 => 'object',
					'properties'           => array_fill_keys( array_keys( FIELDS ), $text ),
					'additionalProperties' => false,
				);
			} elseif ( 'inspect-privacy-sources' === $name ) {
				$props['ids'] = array(
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => 25,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				);
			} elseif ( 'get-privacy-status' !== $name ) {
				$props['reference'] = $text;
			}
			wp_register_ability(
				'church-connector/' . $name,
				array(
					'category'            => 'church-connector',
					'label'               => ucfirst( str_replace( '-', ' ', $name ) ),
					'description'         => $description,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => $props,
						'required'             => array_keys( $props ),
						'additionalProperties' => false,
					),
					'permission_callback' => static fn()=>permitted() && true === C\PluginInventory\permission(),
					'execute_callback'    => static fn( array $args )=>execute( $name, $args ),
					'meta'                => array(
						'show_in_rest' => false,
						'mcp'          => array( 'public' => true ),
						'annotations'  => array(
							'readonly'    => in_array( $name, array( 'get-privacy-status', 'inspect-privacy-sources', 'get-privacy-change-status' ), true ),
							'destructive' => 'apply-privacy-change' === $name,
						),
					),
				)
			);
		}
	}
);
add_action(
	'admin_menu',
	static function () {
		add_submenu_page( 'church-website-connector', 'Privacy & Cookies', 'Privacy & Cookies', 'manage_options', 'cwc-privacy', __NAMESPACE__ . '\screen' );
	},
	30
);
add_action(
	'admin_notices',
	static function () {
		if ( current_user_can( 'manage_options' ) && in_array( summary()['status'], array( 'unexpected-activity', 'blocked', 'review-required' ), true ) ) {
			echo '<div class="notice notice-error"><p>ChurchWeb Privacy &amp; Cookies — managed loading suspended. Check sources, permissions and public behaviour before resuming.</p></div>';
		}
	}
);

/**
 * Display the available administrator decisions.
 *
 * @param array $actions Action names and labels.
 */
function buttons( array $actions ): void {
	foreach ( $actions as $key => $label ) {
		echo '<button type="submit" class="button" name="privacy_task" value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</button> ';
	}
}
add_action(
	'admin_enqueue_scripts',
	static function ( $hook ) {
		if ( str_ends_with( $hook, '_page_cwc-privacy' ) ) {
			wp_enqueue_style( 'cwc-privacy-preview', plugins_url( 'assets/privacy.css', dirname( __DIR__ ) . '/church-website-connector.php' ), array(), C\VERSION );
		}
	}
);

/** Render settings and process deliberate administrator submissions. */
function screen(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$tab      = sanitize_key( wp_unslash( $_GET['panel'] ?? 'overview' ) );
	$response = null;
	if ( isset( $_POST['privacy_task'] ) ) {
		check_admin_referer( 'cwc_privacy' );
		$task   = sanitize_key( wp_unslash( $_POST['privacy_task'] ) );
		$config = array();
		foreach ( FIELDS as $key => $label ) {
			$config[ $key ] = sanitize_textarea_field( wp_unslash( $_POST[ 'privacy_' . $key ] ?? '' ) );
		}
		$args     = array(
			'config'    => $config,
			'restore'   => absint( $_POST['restore'] ?? 0 ),
			'revision'  => absint( $_POST['revision'] ?? 0 ),
			'reference' => sanitize_text_field( wp_unslash( $_POST['reference'] ?? '' ) ),
			'scope'     => substr( sanitize_text_field( wp_unslash( $_POST['scope'] ?? '' ) ), 0, 500 ),
			'result'    => sanitize_key( wp_unslash( $_POST['result'] ?? '' ) ),
		);
		$response = 'inspect' === $task ? inspect( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['sources'] ?? '' ) ) ) ) ) : changes( $task, $args );
	}
	$data   = state();
	$draft  = get_option( 'cwc_privacy_draft_' . get_current_user_id(), array() );
	$config = ( $draft['config'] ?? $data['config'] ) + array( 'colour' => '#194959' ) + array_fill_keys( array_keys( FIELDS ), '' );
	echo '<div class="wrap"><h1>Privacy &amp; Cookies</h1><p>' . esc_html( home_url() . ' · ' . mode( $data['config'] ) . ' · ' . review_state( $data ) . ' · revision ' . $data['revision'] ) . '</p><nav class="nav-tab-wrapper">';
	foreach ( array(
		'overview'    => 'Overview',
		'inventory'   => 'Inventory',
		'services'    => 'Services',
		'appearance'  => 'Appearance',
		'information' => 'Information',
		'history'     => 'Checks and history',
	) as $key => $label ) {
		echo '<a class="nav-tab ' . ( $tab === $key ? 'nav-tab-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=cwc-privacy&panel=' . $key ) ) . '">' . esc_html( $label ) . '</a>';
	}
	echo '</nav><form method="post">';
	wp_nonce_field( 'cwc_privacy' );
	echo '<input type="hidden" name="revision" value="' . absint( $data['revision'] ) . '">';
	if ( null !== $response ) {
		echo '<p role="status">' . esc_html( is_wp_error( $response ) ? $response->get_error_message() : 'Request processed. Check the result below.' ) . '</p>';
		if ( ! is_wp_error( $response ) && 'inspect' === $task ) {
			echo '<pre style="white-space:pre-wrap">' . esc_html( (string) wp_json_encode( $response, JSON_PRETTY_PRINT ) ) . '</pre>';
		}
	}
	if ( 'inventory' === $tab ) {
		echo '<p><label>Post, page or Hook IDs (comma separated, up to 25) <input name="sources"></label></p>';
		buttons( array( 'inspect' => 'Inspect selected sources' ) );
	} elseif ( 'services' === $tab ) {
		echo '<p>Leave optional providers empty for information only. For each enabled provider describe purposes, recipients, storage names, domains, types, durations, transfers, retention, alternatives and withdrawal. Review provider settings and remove original loaders first.</p>';
		foreach ( FIELDS as $key => $label ) {
			echo '<p><label>' . esc_html( $label ) . '<br><textarea rows="2" class="large-text" name="privacy_' . esc_attr( $key ) . '">' . esc_textarea( $config[ $key ] ) . '</textarea></label></p>';
		}
		buttons( array( 'preview' => 'Save draft and preview' ) );
	} elseif ( 'history' === $tab ) {
		echo '<p><label>Evidence reference, sampled routes, browsers and limitations (no personal information)<br><input class="large-text" name="scope" required maxlength="500"></label></p><select aria-label="Test outcome" name="result"><option value="unexpected-activity">Unexpected activity — suspend</option><option value="verified-on-sampled-pages">Verified on sampled pages</option></select> ';
		buttons( array( 'check' => 'Record independent check' ) );
		echo '</form><form method="post">';
		wp_nonce_field( 'cwc_privacy' );
		echo '<input type="hidden" name="revision" value="' . absint( $data['revision'] ) . '"><h2>Last 30 changes</h2><p>Restore prepares a new review. It does not enable services.</p>';
		foreach ( array_reverse( $data['history'] ) as $entry ) {
			echo '<details><summary>' . esc_html( '#' . $entry['revision'] . ' · ' . wp_date( 'j M Y H:i', $entry['time'] ) . ' · ' . $entry['action'] . ' · ' . ( $entry['checks']['result'] ?? mode( $entry['config'] ) ) ) . '</summary>';
			if ( 'verified-on-sampled-pages' === ( $entry['checks']['result'] ?? null ) ) {
				echo '<label><input type="radio" name="restore" value="' . absint( $entry['revision'] ) . '"> Select this checked version</label>';
			}
			echo '<pre style="white-space:pre-wrap">' . esc_html( (string) wp_json_encode( $entry, JSON_PRETTY_PRINT ) ) . '</pre></details>';
		}
		buttons( array( 'restore' => 'Preview restoration' ) );
	} elseif ( in_array( $tab, array( 'appearance', 'information' ), true ) ) {
		echo '<p>Preview only. Change the draft under Services. Publish the reviewed information and footer link separately.</p>';
		if ( 'information' === $tab ) {
			details( $config );
		} else {

			foreach ( array( '360px', '100%' ) as $width ) {
				echo '<div inert style="max-width:' . esc_attr( $width ) . '">';
				controls( $config, true );
				echo '</div>';
			}
		}
	} else {
		echo '<h2>Managed services</h2><p>' . esc_html( enabled( $data['config'] ) ? implode( ', ', enabled( $data['config'] ) ) : 'None' ) . '</p>';
		echo '<p>Independent scripts may still run. Check original sources, public links, storage, provider traffic and cache variants. Last recorded check</p><pre>' . esc_html( (string) wp_json_encode( $data['checks'] ) ) . '</pre>';
		buttons( array( 'stop' => 'Emergency stop — disable all managed loading' ) );
	}
	if ( $draft ) {
		echo '</form><form method="post">';
		wp_nonce_field( 'cwc_privacy' );
		echo '<h2>Pending review</h2><input type="hidden" name="reference" value="' . esc_attr( $draft['reference'] ) . '">';
		echo '<p>' . esc_html( mode( $draft['before'] ) . ' → ' . $draft['after'] . ' · expires ' . wp_date( 'j M Y H:i', $draft['expires'] ) ) . '</p>';
		echo '<p>' . esc_html( $draft['steps'] ) . '</p><p>Fresh permission required for ' . esc_html( $draft['reconsider'] ? implode( ', ', $draft['reconsider'] ) : 'no additional services' ) . '.</p>';
		echo '<table class="widefat striped"><caption>Settings that will change</caption><thead><tr><th>Setting</th><th>Current</th><th>Proposed</th></tr></thead><tbody>';
		foreach ( $draft['changed'] as $field ) {
			echo '<tr><th scope="row">' . esc_html( FIELDS[ $field ] ) . '</th><td>' . nl2br( esc_html( $draft['before'][ $field ] ?? '' ) ) . '</td><td>' . nl2br( esc_html( $draft['config'][ $field ] ?? '' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		buttons(
			array(
				'apply'   => 'Apply reviewed configuration',
				'discard' => 'Discard draft',
			)
		);
	}
	echo '</form></div>';
}
