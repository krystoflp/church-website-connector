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
			'pending' => pending_review()['reference'] ?? null,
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
		if ( ! str_ends_with( (string) ( $GLOBALS['current_screen']->id ?? '' ), '_page_cwc-privacy' ) && current_user_can( 'manage_options' ) && in_array( summary()['status'], array( 'unexpected-activity', 'blocked', 'review-required', 'suspended' ), true ) ) {
			echo '<div class="notice notice-warning"><p><a href="' . esc_url( panel_url( 'overview' ) ) . '">' . esc_html( __( 'Privacy & Cookies needs review. Check what is currently available to visitors.', 'church-website-connector' ) ) . '</a></p></div>';
		}
	}
);
add_action(
	'admin_enqueue_scripts',
	static function ( $hook ) {
		if ( str_ends_with( $hook, '_page_cwc-privacy' ) ) {
			$base = plugins_url( 'assets/', dirname( __DIR__ ) . '/church-website-connector.php' );
			wp_enqueue_style( 'cwc-privacy-preview', $base . 'privacy.css', array(), C\VERSION );
			wp_enqueue_style( 'cwc-privacy-admin', $base . 'privacy-admin.css', array(), C\VERSION );
			wp_enqueue_script( 'cwc-privacy-admin', $base . 'privacy-admin.js', array(), C\VERSION, true );
		}
	}
);

/**
 * Address a screen without including private evidence in the query.
 *
 * @param string $panel Screen key.
 */
function panel_url( string $panel ): string {
	return admin_url( 'admin.php?page=cwc-privacy&panel=' . $panel );
}

/**
 * Render a navigation link.
 *
 * @param string $panel Destination.
 * @param string $label Visible name.
 * @param bool   $primary Emphasise this action.
 */
function route_link( string $panel, string $label, bool $primary = false ): void {
	echo '<a class="button ' . ( $primary ? 'button-primary' : '' ) . '" href="' . esc_url( panel_url( $panel ) ) . '">' . esc_html( $label ) . '</a> ';
}

/**
 * Bind actions to the state actually displayed to the administrator.
 *
 * @param array $view Current view.
 */
function start_form( array $view ): void {
	echo '<form method="post" action="' . esc_url( panel_url( $view['panel'] ) ) . '">';
	echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'cwc_privacy' ) ) . '">';
	foreach ( array(
		'revision'  => $view['data']['revision'],
		'editor'    => $view['work']['key'] ?? '',
		'reference' => $view['draft']['reference'] ?? '',
	) as $key => $value ) {
		echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">';
	}
}

/**
 * Name each consequential action at the point of use.
 *
 * @param string $task Task.
 * @param string $label Visible name.
 * @param bool   $primary Main action.
 */
function decision( string $task, string $label, bool $primary = false ): void {
	echo '<button type="submit" name="privacy_task" value="' . esc_attr( $task ) . '" class="button ' . ( $primary ? 'button-primary' : '' ) . '">' . esc_html( $label ) . '</button> ';
}

/**
 * Read a complete editor form. A missing end marker must never switch services off.
 *
 * @param array $input Sanitised submission.
 */
function submitted_config( array $input ): array|\WP_Error {
	if ( empty( $input['complete'] ) || array_diff_key( FIELDS, $input + array( 'pages' => '' ) ) ) {
		return error( __( 'The form was incomplete. Reopen your last saved draft before continuing.', 'church-website-connector' ) );
	}
	$cfg          = array_intersect_key( $input, FIELDS );
	$cfg['pages'] = implode( "\n", $input['pages'] ?? array() );
	$cfg['video'] = implode( "\n", array_map( __NAMESPACE__ . '\video_id', lines( $cfg['video'] ) ) );
	foreach ( SERVICES as $key => $title ) {
		if ( empty( $input[ 'use_' . $key ] ) ) {
			$cfg[ $key ]           = '';
			$cfg[ $key . '_info' ] = '';
			if ( 'analytics' === $key ) {
				$cfg['pages'] = '';
			}
		}
	}
	return $cfg;
}

/** Read only expected fields after checking the form nonce. */
function submission(): array {
	check_admin_referer( 'cwc_privacy' );
	$input = array(
		'task'      => sanitize_key( wp_unslash( $_POST['privacy_task'] ?? '' ) ),
		'revision'  => absint( $_POST['revision'] ?? 0 ),
		'restore'   => absint( $_POST['restore'] ?? 0 ),
		'editor'    => sanitize_text_field( wp_unslash( $_POST['editor'] ?? '' ) ),
		'reference' => sanitize_text_field( wp_unslash( $_POST['reference'] ?? '' ) ),
		'scope'     => str_replace( array( "\r\n", "\r" ), "\n", sanitize_textarea_field( wp_unslash( $_POST['scope'] ?? '' ) ) ),
		'confirmed' => isset( $_POST['confirm_forget'] ) && 'yes' === $_POST['confirm_forget'],
		'ids'       => array_map( 'absint', (array) ( $_POST['sources'] ?? array() ) ),
		'complete'  => ! empty( $_POST['complete'] ),
	);
	foreach ( FIELDS as $key => $label ) {
		if ( 'pages' === $key ) {
			$input['pages'] = array_map( 'absint', (array) ( $_POST['privacy_pages'] ?? array() ) );
		} elseif ( isset( $_POST[ 'privacy_' . $key ] ) ) {
			$input[ $key ] = sanitize_textarea_field( wp_unslash( $_POST[ 'privacy_' . $key ] ) );
		}
	}
	if ( $input['complete'] ) {
		foreach ( SERVICES as $key => $title ) {
			$input[ 'use_' . $key ] = ! empty( $_POST[ 'use_' . $key ] );
		}
	}
	return $input;
}

/**
 * Translate explicit controls into a bounded operation.
 *
 * @param array $input Form fields.
 * @param array $issues Field errors.
 */
function submit_task( array &$input, array &$issues ): array|\WP_Error {
	$input['locations'] = array();
	$task               = $input['task'];
	if ( 'forget' === $task && empty( $input['confirmed'] ) ) {
		return error( __( 'Confirm deletion of your private draft first.', 'church-website-connector' ) );
	}
	if ( in_array( $task, array( 'success', 'problem' ), true ) ) {
		if ( ! preg_match( '/\A.{1,2000}\z/us', $input['scope'] ) ) {
			$issues['scope'] = __( 'Describe your sample and limitations in up to 2,000 characters.', 'church-website-connector' );
			return error( $issues['scope'] );
		}
		$input['result'] = 'success' === $task ? 'verified-on-sampled-pages' : 'unexpected-activity';
		return changes( 'check', $input );
	}
	if ( in_array( $task, array( 'save', 'prepare', 'try' ), true ) ) {
		$config = submitted_config( $input );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		$input['config'] = $config;
		$issues          = field_issues( $config );
		foreach ( SERVICES as $key => $label ) {
			if ( $input[ 'use_' . $key ] && ! $config[ $key ] ) {
				$issues[ $key ] = __( 'Complete this service or untick it to leave it off.', 'church-website-connector' );
			}
		}
		$action = 'prepare' === $task && ! $issues ? 'prepare' : 'save';
		if ( 'save' === $task ) {
			$issues = array();
		}
		$response = changes( $action, $input, $input['locations'] );
		if ( ! is_wp_error( $response ) && $issues ) {
			return error( __( 'Draft saved privately. Correct the highlighted fields to continue.', 'church-website-connector' ) );
		}
		return $response;
	}
	if ( ! in_array( $task, array( 'prepare_saved', 'apply', 'discard', 'edit', 'forget', 'restore', 'reinstate', 'suspend', 'scan' ), true ) ) {
		return error( __( 'Choose an action to continue.', 'church-website-connector' ) );
	}
	return changes( $task, $input, $input['locations'] );
}

/** Render a single task, never a live Apply action beside editable fields. */
function screen(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$panel = sanitize_key( wp_unslash( $_GET['panel'] ?? 'overview' ) );
	$panel = match ( $panel ) {
		'inventory' => 'sources',
		'services', 'information', 'appearance' => 'setup',
		default => $panel,
	};
	$input   = array();
	$issues  = array();
	$message = '';
	$failed  = false;
	$task    = '';
	if ( isset( $_POST['privacy_task'] ) ) {
		check_admin_referer( 'cwc_privacy' );
		$input = submission();
		if ( 'repeat_scan' === $input['task'] ) {
			$input['task'] = 'scan';
			$input['ids']  = array_keys( private_record( 'scan' )['rows'] ?? array() );
		}
		if ( in_array( $input['task'], array( 'repeat_prepare', 'repeat_prepare_saved', 'repeat_restore', 'repeat_reinstate' ), true ) ) {
			$input['task']         = substr( $input['task'], 7 );
			$input['repeat_check'] = true;
		}
		$task     = $input['task'];
		$response = submit_task( $input, $issues );
		$failed   = is_wp_error( $response );
		if ( $failed ) {
			$message = $response->get_error_message();
			if ( 'apply' === $task ) {
				$status = changes( 'status', $input );
				if ( ! is_wp_error( $status ) && 'applied' === $status['outcome'] ) {
					$message = __( 'Already applied. Check the recorded version in history before doing anything else.', 'church-website-connector' ) . ' #' . $status['revision'];
				} else {
					$message .= ' ' . __( 'Check Overview and history before trying again.', 'church-website-connector' );
				}
			}
		} else {
			$panel = match ( $task ) {
				'prepare', 'prepare_saved', 'restore', 'reinstate' => 'review',
				'try' => 'visitor',
				'edit', 'save' => 'setup',
				'scan' => 'sources',
				'success' => 'history',
				default => 'overview',
			};
			$message = match ( $task ) {
				'apply' => __( 'Changes live — visitor checks needed', 'church-website-connector' ) . ' · #' . $response['revision'],
				'suspend' => __( 'Settings retained. Check open pages and independent scripts.', 'church-website-connector' ),
				'problem' => __( 'Problem recorded. Check open pages and independent scripts.', 'church-website-connector' ),
				'success' => __( 'Check recorded for the sampled pages only.', 'church-website-connector' ),
				'discard' => __( 'Review cancelled. The live settings have not changed.', 'church-website-connector' ),
				'forget' => __( 'Private draft removed.', 'church-website-connector' ),
				'scan' => __( 'Selected sources checked. No website content was changed.', 'church-website-connector' ),
				'save', 'try', 'edit' => __( 'Draft saved privately. Live settings are unchanged.', 'church-website-connector' ),
				default => __( 'Review prepared. Nothing has been applied.', 'church-website-connector' ),
			};
		}
	}
	$data  = state();
	$work  = private_record( 'work' );
	$draft = pending_review();
	$scan  = private_record( 'scan' );
	if ( $draft && in_array( $panel, array( 'setup', 'visitor' ), true ) && ! ( $failed && isset( $input['config'] ) ) ) {
		$panel = 'review';
	}
	$cfg  = ( $failed && isset( $input['config'] ) ? $input['config'] : ( $work['config'] ?? $data['config'] ) ) + array( 'colour' => '#194959' ) + array_fill_keys( array_keys( FIELDS ), '' );
	$view = compact( 'data', 'work', 'draft', 'scan', 'cfg', 'panel', 'issues', 'input', 'failed' );
	echo '<div class="wrap" id="cwc-privacy"><h1>' . esc_html( __( 'Privacy & Cookies', 'church-website-connector' ) ) . '</h1><p>' . esc_html( get_bloginfo( 'name' ) . ' · ' . home_url() ) . '</p><nav aria-label="' . esc_attr( __( 'Privacy administration', 'church-website-connector' ) ) . '">';
	foreach ( array(
		'overview' => __( 'Overview', 'church-website-connector' ),
		'sources'  => __( 'Set up', 'church-website-connector' ),
		'history'  => __( 'Checks and history', 'church-website-connector' ),
	) as $key => $label ) {
		$current = 'sources' === $key ? in_array( $panel, array( 'setup', 'visitor', 'sources', 'review' ), true ) : $panel === $key;
		echo '<a href="' . esc_url( panel_url( $key ) ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}
	echo '</nav>';
	if ( $message ) {
		echo '<div class="cw-message ' . ( $failed ? 'cw-alert' : '' ) . '" tabindex="-1" role="' . ( $failed ? 'alert' : 'status' ) . '">' . esc_html( $message );
		foreach ( $issues as $field => $reason ) {
			echo '<p><a href="#cw-' . esc_attr( $field ) . '">' . esc_html( $reason ) . '</a></p>';
		}
		echo '</div>';
	}
	if ( enabled( $data['config'] ) && ! suspended( $data ) && ! is_multisite() ) {
		echo '<a class="cw-jump" href="#cw-suspend">' . esc_html__( 'Go to suspension controls', 'church-website-connector' ) . '</a>';
	}
	if ( ! permitted() ) {
		echo '<p>' . esc_html( __( 'Check the site connection and administrator permissions before editing.', 'church-website-connector' ) ) . '</p>';
	} else {
		if ( ! empty( $input['locations'] ) && 'prepare' !== $task ) {
			start_form( $view );
			if ( 'restore' === $task ) {
				echo '<input type="hidden" name="restore" value="' . absint( $input['restore'] ) . '">';
			}
			tag_warning( $input );
			echo '</form>';
		}
		match ( $panel ) {
			'sources' => sources_screen( $view ),
			'setup' => setup_screen( $view ),
			'visitor' => visitor_screen( $view ),
			'history' => history_screen( $view ),
			'review' => review_screen( $view ),
			default => overview_screen( $view ),
		};
	}
	if ( enabled( $data['config'] ) && ! suspended( $data ) && ! is_multisite() ) {
		start_form( $view );
		echo '<div class="cw-pause" id="cw-suspend" tabindex="-1">';
		decision( 'suspend', __( 'Temporarily suspend managed services', 'church-website-connector' ) );
		echo '<p>' . esc_html( __( 'Immediately block new managed loads and keep settings for review. Independent scripts and already open pages may still run.', 'church-website-connector' ) ) . '</p></div></form>';
	}
	echo '</div>';
}
require_once __DIR__ . '/privacy-screens.php';
