<?php
/**
 * Task-based privacy administration.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Translate site states into visitor effects.
 *
 * @param array $cfg Settings.
 */
function experience( array $cfg ): string {
	return match ( mode( $cfg ) ) {
		'site-wide' => __( 'Visitors can choose analytics. Measurement is limited to approved pages.', 'church-website-connector' ),
		'on-request' => __( 'Visitors choose at the map or video. There is no analytics banner.', 'church-website-connector' ),
		'information' => __( 'Information only. Visitors see a privacy link without a prompt.', 'church-website-connector' ),
		default => __( 'Visitors see no ChurchWeb prompt. ChurchWeb loads no optional services.', 'church-website-connector' ),
	};
}

/**
 * Show the live state and next action before administrative detail.
 *
 * @param array $view Current screen.
 */
function overview_screen( array $view ): void {
	$data     = $view['data'];
	$cfg      = $data['config'];
	$paused   = suspended( $data );
	$status   = review_state( $data );
	$services = enabled( $cfg );
	$title    = match ( $status ) {
		'off' => __( 'ChurchWeb is off', 'church-website-connector' ),
		'blocked' => __( 'Check the connection, notice page and plugin versions', 'church-website-connector' ),
		'review-required' => __( 'Settings need a fresh review', 'church-website-connector' ),
		'awaiting-checks' => __( 'Changes live — visitor checks needed', 'church-website-connector' ),
		default => __( 'Checked on sampled pages', 'church-website-connector' ),
	};
	if ( $paused ) {
		$title = $services ? __( 'Managed services are temporarily suspended', 'church-website-connector' ) : __( 'Problem reported — review the notice', 'church-website-connector' );
	}
	echo '<section><h2>' . esc_html( $title ) . '</h2>';
	if ( $services ) {
		echo '<p><strong>' . esc_html( implode( ' · ', $services ) ) . '</strong></p>';
	}
	$blocked = in_array( $status, array( 'blocked', 'review-required' ), true );
	echo '<p>' . esc_html( ( $paused || $blocked ) && $services ? __( 'ChurchWeb blocks new managed loads. Settings are retained. Check independent scripts and pages already open.', 'church-website-connector' ) : experience( $cfg ) ) . '</p>';
	if ( $paused && $services ) {
		start_form( $view );
		decision( 'reinstate', __( 'Review and reinstate services', 'church-website-connector' ), true );
		echo '</form>';
	} elseif ( 'awaiting-checks' === $status ) {
		route_link( 'history', __( 'Check the result', 'church-website-connector' ), true );
	} elseif ( ! $view['draft'] && ! $view['work'] ) {
		route_link( $cfg ? 'setup' : 'sources', $cfg ? __( 'Review settings', 'church-website-connector' ) : __( 'Start with a source check', 'church-website-connector' ), true );
	}
	echo '<p>' . esc_html( ( $data['revision'] ? __( 'Live version', 'church-website-connector' ) . ' ' . $data['revision'] . ' · ' : '' ) . ( $data['checks'] ? wp_date( 'j M Y H:i', $data['checks']['time'] ) . ' · ' . check_label( $data['checks'] ) : __( 'No checks recorded', 'church-website-connector' ) ) ) . '</p></section>';
	if ( $view['work'] || $view['draft'] ) {
		echo '<section><h2>' . esc_html( __( 'Your work', 'church-website-connector' ) ) . '</h2>';
		if ( $view['work'] ) {
			echo '<p>' . esc_html( __( 'Private draft saved', 'church-website-connector' ) . ' ' . wp_date( 'j M Y H:i', $view['work']['time'] ) . ' · ' . __( 'Based on version', 'church-website-connector' ) . ' ' . $view['work']['revision'] ) . '</p>';
		}
		if ( $view['draft'] ) {
			route_link( 'review', current_review( $view['draft'], $data ) ? __( 'Open pending review', 'church-website-connector' ) : __( 'Review expired or changed — check settings', 'church-website-connector' ), ! $paused );
		} else {
			route_link( 'setup', __( 'Resume private draft', 'church-website-connector' ), ! $paused );
			echo '<details id="cw-forget"><summary>' . esc_html__( 'Delete private draft', 'church-website-connector' ) . '</summary>';
			start_form( $view );
			echo '<p>' . esc_html__( 'This permanently deletes your private draft. Live settings stay the same.', 'church-website-connector' ) . '</p>';
			echo '<label><input type="checkbox" name="confirm_forget" value="yes" required> ' . esc_html__( 'Delete my draft saved on', 'church-website-connector' ) . ' ' . esc_html( wp_date( 'j M Y H:i', $view['work']['time'] ) ) . '</label>';
			echo '<button class="button" type="button" hidden>' . esc_html__( 'Keep draft', 'church-website-connector' ) . '</button> ';
			decision( 'forget', __( 'Permanently delete draft', 'church-website-connector' ) );
			echo '</form></details>';
		}
		echo '</section>';
	} elseif ( ! $cfg || $paused || 'awaiting-checks' === $status ) {
		route_link( 'setup', __( 'Edit settings directly', 'church-website-connector' ) );
	}
	echo '<section><h2>' . esc_html( __( 'Independent services', 'church-website-connector' ) ) . '</h2>';
	show_scan( $view, true );
	if ( $cfg || $view['draft'] || $view['work'] ) {
		route_link( 'sources', __( 'Check sources', 'church-website-connector' ) );
	}
	echo '</section>';
}

/**
 * Link to the editor for this saved source, never to a provider or the page using it.
 *
 * @param int $id WordPress source.
 */
function source_editor( int $id ): void {
	$post = get_post( $id );
	if ( ! $post || 'publish' !== $post->post_status || ! source_access( $id ) ) {
		echo '<p>' . esc_html__( 'A source is unavailable. Ask a site administrator to check it.', 'church-website-connector' ) . '</p>';
		return;
	}
	$url = (string) get_edit_post_link( $id, 'raw' );
	if ( in_array( $post->post_type, array( 'wp_template', 'wp_template_part' ), true ) ) {
		// The Site Editor resolves slugs against the active theme. Avoid opening a namesake.
		$template = get_block_template( get_stylesheet() . '//' . $post->post_name, $post->post_type );
		if ( ! current_user_can( 'edit_theme_options' ) || (int) ( $template->wp_id ?? 0 ) !== $id ) {
			$url = '';
		}
	}
	$label = page_label( $id );
	if ( ! str_starts_with( $url, admin_url() ) || wp_validate_redirect( $url, '' ) !== $url ) {
		echo '<p>' . esc_html( $label . ' · ' . __( 'Editor unavailable. Ask a site administrator to check this source.', 'church-website-connector' ) ) . '</p>';
		return;
	}
	echo '<a class="cw-source" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( __( 'Open in WordPress', 'church-website-connector' ) . ' · ' . $label . ' ' . __( '(opens in a new tab)', 'church-website-connector' ) ) . '</a>';
}

/**
 * Repeat only the review that was blocked. Never issue an Apply action here.
 *
 * @param array $input Failed review submission.
 */
function tag_warning( array $input ): void {
	echo '<section class="cw-tags"><h2>' . esc_html__( 'Where the Google tag was found', 'church-website-connector' ) . '</h2><ul>';
	foreach ( $input['locations'] as $id ) {
		echo '<li>';
		source_editor( $id );
		echo '</li>';
	}
	echo '</ul><p>' . esc_html__( 'Confirm who manages the tag before changing it. A shared source can affect several pages.', 'church-website-connector' ) . '</p>';
	if ( 'prepare' === $input['task'] ) {
		echo '<p>' . esc_html__( 'Checking again saves your current settings as a private draft.', 'church-website-connector' ) . '</p>';
	}
	echo '<p>' . esc_html__( 'If the conflict is resolved, you can review the comparison. Nothing is applied automatically.', 'church-website-connector' ) . '</p>';
	decision( 'repeat_' . $input['task'], __( 'Check again', 'church-website-connector' ) );
	echo '</section>';
}

/**
 * Readable source evidence with explicit limits.
 *
 * @param array $view Private screen state.
 * @param bool  $compact Fold the source list on summary screens.
 */
function show_scan( array $view, bool $compact = false ): void {
	$scan = $view['scan'];
	echo '<p>' . esc_html( __( 'Independent scripts may run even when ChurchWeb is off. A saved link or tag does not prove a browser request. Check signed-out traffic separately.', 'church-website-connector' ) ) . '</p>';
	if ( ! $scan ) {
		echo '<p><strong>' . esc_html( __( 'Not checked', 'church-website-connector' ) ) . '</strong></p>';
		return;
	}
	echo '<p>' . esc_html( wp_date( 'j M Y H:i', $scan['time'] ) . ' · ' . __( 'Sources checked', 'church-website-connector' ) . ' ' . count( $scan['rows'] ) . ' · ' . __( 'Skipped or failed', 'church-website-connector' ) . ' ' . $scan['skipped'] ) . '</p>';
	if ( $compact ) {
		$tags = array_filter( $scan['rows'], static fn( $row ) => $row['loader'] );
		echo '<details><summary>' . esc_html( $tags ? __( 'Google tag found at last check — review sources', 'church-website-connector' ) : __( 'View checked pages and findings', 'church-website-connector' ) ) . '</summary>';
	}
	foreach ( $scan['rows'] as $id => $row ) {
		$post = get_post( $id );
		if ( ! $post || 'publish' !== $post->post_status || ! source_access( $id ) ) {
			echo '<p>' . esc_html( __( 'Source no longer accessible. Check again.', 'church-website-connector' ) ) . '</p>';
			continue;
		}
		$kinds = array();
		foreach ( array(
			'loader' => __( 'Independent Google tag', 'church-website-connector' ),
			'code'   => __( 'Saved code', 'church-website-connector' ),
			'embed'  => __( 'Possible embed', 'church-website-connector' ),
			'link'   => __( 'Ordinary link', 'church-website-connector' ),
		) as $key => $label ) {
			if ( $row[ $key ] ) {
				$kinds[] = $label;
			}
		}
		$providers = array_intersect_key(
			array(
				'google'       => 'Google',
				'maps'         => 'Google Maps',
				'video'        => 'YouTube',
				'fonts'        => 'Google Fonts',
				'subscription' => 'Substack',
				'calendar'     => __( 'Calendar', 'church-website-connector' ),
				'forms'        => __( 'Forms', 'church-website-connector' ),
				'storage'      => __( 'Browser storage', 'church-website-connector' ),
				'external'     => __( 'External content indicator', 'church-website-connector' ),
			),
			$row['matches']
		);
		$changed   = hash( 'sha256', source_text( $post ) ) !== $row['fingerprint'];
		echo '<article><h3>' . esc_html( page_label( $id ) ) . '</h3><p>' . esc_html( $kinds || $providers ? implode( ' · ', array_merge( $kinds, $providers ) ) : __( 'No matching text in this source', 'church-website-connector' ) ) . '</p>';
		echo '<p>' . esc_html( $changed ? __( 'Changed since inspection. Check again.', 'church-website-connector' ) : ( $row['loader'] ? __( 'Check the tag owner and remove competing code under separate approval before enabling analytics.', 'church-website-connector' ) : __( 'Check the rendered page and shared code separately.', 'church-website-connector' ) ) ) . '</p>';
		if ( $kinds || $providers ) {
			source_editor( $id );
		}
		$owner = get_userdata( (int) $post->post_author );
		echo '<p>' . esc_html( __( 'WordPress author', 'church-website-connector' ) . ' · ' . ( $owner->display_name ?? __( 'Unknown', 'church-website-connector' ) ) ) . '</p>';
		echo '<details><summary>' . esc_html( __( 'Technical details', 'church-website-connector' ) ) . '</summary>' . esc_html( '#' . $id . ' · ' . $row['type'] . ' · ' . $row['fingerprint'] ) . '</details></article>';
	}
	if ( $compact ) {
		if ( $scan['rows'] ) {
			start_form( $view );
			if ( $view['draft'] ) {
				echo '<p>' . esc_html__( 'Checking again replaces the current review. The saved private draft stays available.', 'church-website-connector' ) . '</p>';
			}
			decision( 'repeat_scan', __( 'Check again', 'church-website-connector' ) );
			echo '</form>';
		}
		echo '</details>';
	}
	echo '<p>' . esc_html( __( 'Other pages, plugin settings, snippets, headers and actual network requests are outside this check.', 'church-website-connector' ) ) . '</p>';
}

/**
 * Name sources without exposing their content.
 *
 * @param int $id Post ID.
 */
function page_label( int $id ): string {
	$post = get_post( $id );
	if ( ! $post || ! current_user_can( 'read_post', $id ) ) {
		return __( 'Unavailable page', 'church-website-connector' ) . ' #' . $id;
	}
		$type = get_post_type_object( $post->post_type );
	$kind     = $type->labels->singular_name ?? $post->post_type;
	if ( 'gp_elements' === $post->post_type && 'hook' === get_post_meta( $id, '_generate_element_type', true ) ) {
		$kind = __( 'GeneratePress Hook', 'church-website-connector' );
	}
	return ( $post->post_title ? $post->post_title : __( 'Untitled', 'church-website-connector' ) ) . ' · ' . $kind . ' /' . $post->post_name;
}

/**
 * Searchable named source choices, usable without scripts.
 *
 * @param string $name Field.
 * @param string $label Field label.
 * @param array  $chosen Existing IDs.
 * @param array  $issues Validation errors.
 */
function page_options( string $name, string $label, array $chosen, array $issues ): void {
	$source = 'sources' === $name;
	$single = 'notice' === $name;
	$ids    = published_ids(
		array(
			'post_type'   => $source ? array( 'post', 'page', 'gp_elements', 'wp_template', 'wp_template_part', 'wp_block' ) : 'page',
			'post_status' => 'publish',
			'fields'      => 'ids',
			'orderby'     => 'title',
			'order'       => 'ASC',
		)
	);
	echo '<div class="cw-pages"><label for="cw-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label><input type="search" hidden placeholder="' . esc_attr( __( 'Filter by title or address', 'church-website-connector' ) ) . '" aria-label="' . esc_attr( __( 'Filter by title or address', 'church-website-connector' ) . ' · ' . $label ) . '">';
	echo '<button type="button" class="button" hidden data-clear>' . esc_html__( 'Clear filter', 'church-website-connector' ) . '</button>';
	echo '<p role="status" data-empty="' . esc_attr__( 'No matches. Try another title or clear the filter.', 'church-website-connector' ) . '" data-matches="' . esc_attr__( 'Matches', 'church-website-connector' ) . '" data-selected="' . esc_attr__( 'Selected', 'church-website-connector' ) . '"></p>';
	if ( ! $single ) {
		echo '<div class="cw-picker" role="group" tabindex="-1" id="cw-' . esc_attr( $name ) . '" aria-label="' . esc_attr( $label ) . '">';
	} else {
		echo '<select id="cw-notice" name="privacy_notice"><option value="">' . esc_html( __( 'Choose a page', 'church-website-connector' ) ) . '</option>';
	}
	foreach ( array_unique( array_merge( $chosen, $ids ) ) as $value ) {
		$id = (int) $value;
		if ( ! $id || ( $source && ! source_access( $id ) ) ) {
			continue;
		}
		$active = in_array( (string) $id, $chosen, true );
		if ( $single ) {
			echo '<option value="' . absint( $id ) . '" ' . selected( $active, true, false ) . '>' . esc_html( page_label( $id ) ) . '</option>';
		} else {
			echo '<label><input type="checkbox" name="' . ( $source ? 'sources[]' : 'privacy_pages[]' ) . '" value="' . absint( $id ) . '" ' . checked( $active, true, false ) . '> ' . esc_html( page_label( $id ) ) . '</label>';
		}
	}
	echo $single ? '</select>' : '</div>';
	if ( count( $ids ) >= 500 ) {
		echo '<p>' . esc_html( __( 'Showing the first 500 published items and existing selections. Check omitted items separately.', 'church-website-connector' ) ) . '</p>';
	}
	show_issue( $name, $issues );
	echo '</div>';
}

/**
 * First setup step.
 *
 * @param array $view Screen state.
 */
function sources_screen( array $view ): void {
	echo '<section><h2>' . esc_html( __( '1. Check sources', 'church-website-connector' ) ) . '</h2><p>' . esc_html( __( 'Choose up to 25 published pages, posts, shared blocks, templates or GeneratePress Hooks. This reads saved content without running it.', 'church-website-connector' ) ) . '</p>';
	if ( $view['draft'] ) {
		echo '<p>' . esc_html( __( 'Checking again replaces your current review. Your private draft stays saved.', 'church-website-connector' ) ) . '</p>';
	}
	start_form( $view );
	page_options( 'sources', __( 'Where should we look?', 'church-website-connector' ), array_map( 'strval', $view['failed'] ? ( $view['input']['ids'] ?? array() ) : array_keys( $view['scan']['rows'] ?? array() ) ), array() );
	decision( 'scan', $view['scan'] ? __( 'Check again', 'church-website-connector' ) : __( 'Check selected sources', 'church-website-connector' ), ! $view['scan'] );
	echo '</form></section><section>';
	show_scan( $view );
	route_link( 'setup', $view['draft'] ? __( 'Open review', 'church-website-connector' ) : __( 'Continue to services', 'church-website-connector' ), (bool) $view['scan'] );
	echo '</section>';
}

/**
 * Accessible field-level feedback.
 *
 * @param string $name Field.
 * @param array  $issues Corrections.
 */
function show_issue( string $name, array $issues ): void {
	if ( isset( $issues[ $name ] ) ) {
		echo '<p class="cw-error" id="error-' . esc_attr( $name ) . '">' . esc_html( $issues[ $name ] ) . '</p>';
	}
}

/**
 * Plain settings input.
 *
 * @param array  $view Screen.
 * @param string $key Field.
 * @param string $label Visible prompt.
 * @param string $hint Guidance.
 * @param int    $rows Visible lines.
 */
function entry( array $view, string $key, string $label, string $hint, int $rows = 1 ): void {
	$value = $view['cfg'][ $key ];
	echo '<div class="cw-entry"><label for="cw-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><p id="hint-' . esc_attr( $key ) . '">' . esc_html( $hint ) . '</p>';
	if ( $rows > 1 ) {
		echo '<textarea id="cw-' . esc_attr( $key ) . '" name="privacy_' . esc_attr( $key ) . '" rows="' . absint( $rows ) . '">' . esc_textarea( $value ) . '</textarea>';
	} else {
		echo '<input id="cw-' . esc_attr( $key ) . '" name="privacy_' . esc_attr( $key ) . '" type="text" value="' . esc_attr( $value ) . '">';
	}
	show_issue( $key, $view['issues'] );
	echo '</div>';
}

/**
 * Check selected footer templates for local links.
 *
 * @param array $view Current settings.
 */
function footer_check( array $view ): void {
	$notice = (int) $view['cfg']['notice'];
	$found  = null;
	foreach ( $view['scan']['rows'] ?? array() as $id => $row ) {
		if ( $notice && $row['footer'] && current_user_can( 'edit_post', $id ) ) {
			$found = (int) $found;
			$links = new \WP_HTML_Tag_Processor( (string) get_post_field( 'post_content', $id, 'raw' ) );
			while ( $links->next_tag( 'a' ) ) {
				$url = $links->get_attribute( 'href' );
				if ( is_string( $url ) && untrailingslashit( $url ) === untrailingslashit( (string) get_permalink( $notice ) ) ) {
					++$found;
				}
			}
		}
	}
	$report = match ( $found ) {
		null => __( 'Footer not checked. Look for a missing or duplicate privacy link on the public site.', 'church-website-connector' ),
		0 => __( 'No matching link in selected footer templates. Check the published footer.', 'church-website-connector' ),
		default => __( 'A matching link already exists in selected footer templates. Check for duplicates when ChurchWeb adds its link.', 'church-website-connector' ),
	};
	echo '<p>' . esc_html( $report ) . '</p>';
}

/**
 * Edit without publishing or contacting a provider.
 *
 * @param array $view Current screen.
 */
function setup_screen( array $view ): void {
	$cfg  = $view['cfg'];
	$help = array(
		'analytics' => __( 'Enter the GA4 measurement ID. Check advertising settings and remove competing tags first.', 'church-website-connector' ),
		'video'     => __( 'Paste one YouTube watch or share link per line. On the public page, use a normal www.youtube.com/watch?v= link with the class cwc-video.', 'church-website-connector' ),
		'map'       => __( 'Enter one street address per line. Keep written directions and an ordinary www.google.com/maps link with class cwc-map. Its text must match the address exactly.', 'church-website-connector' ),
	);
	start_form( $view );
	if ( ! empty( $view['input']['locations'] ) ) {
		tag_warning( $view['input'] );
	}
	if ( $view['work'] && $view['work']['revision'] !== $view['data']['revision'] ) {
		echo '<p>' . esc_html__( 'The website has changed since you saved this draft. Compare all current settings before approval.', 'church-website-connector' ) . '</p>';
	}
	echo '<section id="cw-edit"><h2>' . esc_html( __( '2. Choose services', 'church-website-connector' ) ) . '</h2><p>' . esc_html( __( 'Leave everything unticked for information only. Unticking a service removes its settings from this draft. Review changes before applying them.', 'church-website-connector' ) ) . '</p>';
	foreach ( SERVICES as $key => $title ) {
		$active = $view['input'][ 'use_' . $key ] ?? ( ! empty( $cfg[ $key ] ) || ! empty( $view['work']['enabled'][ $key ] ) );
		echo '<div class="cw-provider"><label><input type="checkbox" name="use_' . esc_attr( $key ) . '" ' . checked( $active, true, false ) . '> ' . esc_html( $title ) . '</label><div>';
		entry(
			$view,
			$key,
			array(
				'analytics' => __( 'Measurement ID', 'church-website-connector' ),
				'video'     => __( 'Approved videos', 'church-website-connector' ),
				'map'       => __( 'Approved addresses', 'church-website-connector' ),
			)[ $key ],
			$help[ $key ],
			'analytics' === $key ? 1 : 3
		);
		if ( 'analytics' === $key ) {
			page_options( 'pages', __( 'Pages to measure — exclude contact forms, sensitive pages and the notice', 'church-website-connector' ), lines( $cfg['pages'] ), $view['issues'] );
		}
		entry( $view, $key . '_info', $title . ' · ' . __( 'What visitors need to know', 'church-website-connector' ), __( 'Include purpose, triggers, recipients, storage names and types, domains, durations, transfers, retention, alternatives and withdrawal.', 'church-website-connector' ), 4 );
		echo '</div></div>';
	}
	echo '</section><section><h2>' . esc_html( __( '3. Notice and appearance', 'church-website-connector' ) ) . '</h2>';
	page_options( 'notice', __( 'Published privacy page', 'church-website-connector' ), lines( $cfg['notice'] ), $view['issues'] );
	echo '<p>' . esc_html( __( 'Your parish wording stays on that page. ChurchWeb appends the section below and adds a persistent footer link. Keep a separate working route to the notice.', 'church-website-connector' ) ) . '</p>';
	footer_check( $view );
	entry( $view, 'organisation', __( 'Organisation and public privacy contact', 'church-website-connector' ), __( 'Give visitors a name and an address for questions.', 'church-website-connector' ), 2 );
	entry( $view, 'essential', __( 'Essential features', 'church-website-connector' ), __( 'Explain what is stored, why, for how long and which features you checked.', 'church-website-connector' ), 4 );
	echo '<button type="button" class="button" hidden data-example="' . esc_attr( __( 'Our website uses essential features to deliver pages and keep them secure. Contact us if you have questions about how these work.', 'church-website-connector' ) ) . '">' . esc_html( __( 'Insert suggested opening — adapt before use', 'church-website-connector' ) ) . '</button>';
	entry( $view, 'colour', __( 'Accent colour', 'church-website-connector' ), __( 'Use six hexadecimal digits after #. Each pair must be between 00 and 6F, for example #194959.', 'church-website-connector' ) );
	echo '<label hidden>' . esc_html( __( 'Pick a colour', 'church-website-connector' ) ) . ' <input type="color"></label> <output id="cw-contrast" aria-live="polite" data-good="' . esc_attr( __( 'Contrast on white · Supported colour', 'church-website-connector' ) ) . '" data-poor="' . esc_attr( __( 'Outside the supported palette. Use pairs from 00 to 6F, for example #194959.', 'church-website-connector' ) ) . '"></output></section>';
	echo '<section><h2>' . esc_html( __( 'Private evidence', 'church-website-connector' ) ) . '</h2>';
	entry( $view, 'review', __( 'Review reference', 'church-website-connector' ), __( 'Use a short reference such as parish-01 for your checks of sources, permissions, removal and footer. Keep the evidence separately. Visitors never see this field.', 'church-website-connector' ) );
	echo '<input type="hidden" name="complete" value="1">';
	decision( 'save', __( 'Save private draft', 'church-website-connector' ) );
	decision( 'try', __( 'Preview as a visitor', 'church-website-connector' ) );
	decision( 'prepare', __( 'Review changes', 'church-website-connector' ), true );
	echo '</section></form>';
}

/**
 * Use public markup with a local, in-memory simulation.
 *
 * @param array $view Screen.
 */
function visitor_screen( array $view ): void {
	$cfg = $view['cfg'];
	if ( is_wp_error( validate( $cfg ) ) ) {
		route_link( 'setup', __( 'Complete your settings first', 'church-website-connector' ) );
		return;
	}
	$labels = public_data(
		array(
			'config'          => $cfg,
			'public_revision' => 0,
			'purposes'        => array_fill_keys( array_keys( SERVICES ), '' ),
		),
		0
	)['labels'];
	echo '<section><h2>' . esc_html( __( 'Preview as a visitor', 'church-website-connector' ) ) . '</h2><p>' . esc_html( __( 'Local simulation. No provider is contacted and no visitor choice is saved. Try accepting, refusing or withdrawing a choice.', 'church-website-connector' ) ) . '</p><p>' . esc_html( experience( $cfg ) ) . '</p>';
	echo '<div id="cw-simulator" data-temporary-label="' . esc_attr( $labels['message9'] ) . '"><label>' . esc_html( __( 'Screen', 'church-website-connector' ) ) . ' <select id="cw-size"><option>' . esc_html( __( 'Desktop', 'church-website-connector' ) ) . '</option><option>' . esc_html( __( 'Phone', 'church-website-connector' ) ) . '</option></select></label> ';
	if ( enabled( $cfg ) ) {
		echo '<label>' . esc_html( __( 'Visit', 'church-website-connector' ) ) . ' <select id="cw-visit" data-saved="' . esc_attr__( 'Simulated choices saved.', 'church-website-connector' ) . '" data-no-grants="' . esc_attr__( 'No automatic loading selected.', 'church-website-connector' ) . '" data-refused="' . esc_attr__( 'Analytics rejected.', 'church-website-connector' ) . '" data-none="' . esc_attr__( 'Optional services off.', 'church-website-connector' ) . '"><option>' . esc_html( __( 'First visit', 'church-website-connector' ) ) . '</option><option>' . esc_html( __( 'Returning — allowed', 'church-website-connector' ) ) . '</option><option>' . esc_html( __( 'Returning — refused', 'church-website-connector' ) ) . '</option><option>' . esc_html( __( 'Return with my choices', 'church-website-connector' ) ) . '</option></select></label>';
	}
	echo '<div id="cw-device">';
	foreach ( array( 'video', 'map' ) as $key ) {
		if ( ! $cfg[ $key ] ) {
			continue;
		}
		echo '<div class="cwc-choice" data-item="' . esc_attr( $key ) . '"><strong>' . esc_html( SERVICES[ $key ] . ' · ' . lines( $cfg[ $key ] )[0] ) . '</strong><p>' . esc_html( $labels[ $key . 'Help' ] ) . ' <a href="#cw-details">' . esc_html( $labels['message7'] ) . '</a></p>';
		echo '<p hidden data-mock>' . esc_html( __( 'Local placeholder — the provider would load here.', 'church-website-connector' ) ) . '</p>';
		foreach ( array( 'Load', 'Off', 'Remove' ) as $action ) {
			echo '<button type="button" data-example-action="' . esc_attr( $action ) . '">' . esc_html( $labels[ $key . $action ] ) . '</button> ';
		}
		echo '<button hidden type="button" data-example-action="Show">' . esc_html( $labels['message8'] ) . '</button>';
		echo '</div>';
	}
	controls( $cfg, true );
	echo '<div id="cw-details" tabindex="-1">';
	details( $cfg );
	echo '</div></div></div></section>';
	start_form( $view );
	route_link( 'setup', __( 'Edit draft', 'church-website-connector' ) );
	decision( 'prepare_saved', __( 'Review changes', 'church-website-connector' ), true );
	echo '</form>';
}

/**
 * Show names instead of internal page numbers.
 *
 * @param string $key Setting.
 * @param string $value Value.
 */
function readable( string $key, string $value ): string {
	if ( '' === $value ) {
		return '—';
	}
	return in_array( $key, array( 'pages', 'notice' ), true ) ? implode( "\n", array_map( static fn( $id ) => page_label( (int) $id ), lines( $value ) ) ) : $value;
}

/**
 * Dedicated, expiring comparison.
 *
 * @param array $view Current screen.
 */
function review_screen( array $view ): void {
	$draft = $view['draft'];
	if ( ! $draft ) {
		route_link( 'overview', __( 'No pending review — check the current version', 'church-website-connector' ) );
		return;
	}
	$ready  = current_review( $draft, $view['data'] );
	$before = $draft['before'];
	$after  = $draft['config'];
	$paused = suspended( $view['data'] ) && enabled( $before );
	echo '<section><h2>' . esc_html( __( '4. Review changes', 'church-website-connector' ) ) . '</h2><p>' . esc_html( $paused ? __( 'Managed services are suspended. Applying this review can reinstate them.', 'church-website-connector' ) : experience( $before ) ) . '</p><p><strong>' . esc_html( __( 'After approval', 'church-website-connector' ) ) . '</strong> ' . esc_html( experience( $after ) ) . '</p>';
	foreach ( array(
		__( 'Added', 'church-website-connector' )   => array_diff( enabled( $after ), enabled( $before ) ),
		__( 'Removed', 'church-website-connector' ) => array_diff( enabled( $before ), enabled( $after ) ),
		__( 'Fresh permission required', 'church-website-connector' ) => array_intersect_key( SERVICES, array_flip( $draft['reconsider'] ) ),
	) as $label => $names ) {
		echo '<p><strong>' . esc_html( $label ) . '</strong> ' . esc_html( $names ? implode( ', ', $names ) : __( 'None', 'church-website-connector' ) ) . '</p>';
	}
	if ( $paused ) {
		$check = $view['data']['checks'];
		echo '<p>' . esc_html( $check ? check_label( $check ) . ' · ' . wp_date( 'j M Y H:i', $check['time'] ) . ' · ' . $check['scope'] : __( 'No checks recorded', 'church-website-connector' ) ) . '</p>';
	}
	echo '<div class="cw-compare">';
	$labels = array( __( 'Current settings', 'church-website-connector' ), __( 'Proposed settings', 'church-website-connector' ) );
	foreach ( field_names() as $field => $label ) {
		if ( empty( $before[ $field ] ) && empty( $after[ $field ] ) ) {
			continue;
		}
		echo '<h3>' . esc_html( $label . ( in_array( $field, $draft['changed'], true ) ? ' · ' . __( 'Changed', 'church-website-connector' ) : '' ) ) . '</h3>';
		foreach ( array( $before, $after ) as $index => $value ) {
			echo '<dl><dt>' . esc_html( $labels[ $index ] ) . '</dt><dd>' . esc_html( readable( $field, $value[ $field ] ?? '' ) ) . '</dd></dl>';
		}
	}
	echo '</div><h3>' . esc_html( __( 'Still to check', 'church-website-connector' ) ) . '</h3>';
	show_scan( $view, true );
	if ( $after ) {
		footer_check( array( 'cfg' => $after ) + $view );
	}
	echo '<p>' . esc_html( __( 'Check the notice, fallback links and affected pages. Refresh relevant caches under approval and test signed out. If a problem appears, suspend managed services and review the last checked settings.', 'church-website-connector' ) ) . '</p>';
	start_form( $view );
	echo '<p id="cw-deadline" tabindex="-1" data-changed="' . esc_attr__( 'This review is no longer current. Return to Overview and check the latest draft before comparing again.', 'church-website-connector' ) . '" data-seconds="' . absint( max( 0, $draft['expires'] - time() ) ) . '" data-expired="' . esc_attr( __( 'Review expired. Edit the draft and compare it again.', 'church-website-connector' ) ) . '" role="status">' . esc_html( $ready ? __( 'Review expires', 'church-website-connector' ) . ' ' . wp_date( 'j M Y H:i:s T', $draft['expires'] ) : __( 'This review has expired or the site has changed. Edit and compare again.', 'church-website-connector' ) ) . '</p>';
	if ( $view['work'] && ( $draft['work'] ?? '' ) !== $view['work']['key'] ) {
		echo '<p>' . esc_html__( 'You also have a different private draft. Discard this review to keep editing it. Using these settings as your draft replaces it.', 'church-website-connector' ) . '</p>';
		decision( 'edit', __( 'Replace my draft with these settings', 'church-website-connector' ) );
	} else {
		decision( 'edit', __( 'Edit draft', 'church-website-connector' ) );
	}
	decision( 'discard', __( 'Discard review', 'church-website-connector' ) );
	if ( $ready ) {
		decision( 'apply', $paused && enabled( $after ) ? __( 'Apply and reinstate reviewed services', 'church-website-connector' ) : __( 'Apply reviewed changes', 'church-website-connector' ), true );
	}
	echo '</form></section>';
}

/** Plain field names in comparisons and history. */
function field_names(): array {
	return array(
		'organisation'   => __( 'Public contact', 'church-website-connector' ),
		'notice'         => __( 'Privacy page', 'church-website-connector' ),
		'essential'      => __( 'Essential features', 'church-website-connector' ),
		'analytics'      => __( 'Google Analytics destination', 'church-website-connector' ),
		'pages'          => __( 'Measured pages', 'church-website-connector' ),
		'video'          => __( 'YouTube videos', 'church-website-connector' ),
		'map'            => __( 'Google Maps addresses', 'church-website-connector' ),
		'analytics_info' => __( 'Analytics disclosure', 'church-website-connector' ),
		'video_info'     => __( 'Video disclosure', 'church-website-connector' ),
		'map_info'       => __( 'Map disclosure', 'church-website-connector' ),
		'review'         => __( 'Private reference', 'church-website-connector' ),
		'colour'         => __( 'Accent colour', 'church-website-connector' ),
	);
}

/**
 * Name the result of an independent check.
 *
 * @param array $check Saved sample.
 */
function check_label( array $check ): string {
	return 'unexpected-activity' === $check['result'] ? __( 'Problem reported', 'church-website-connector' ) : __( 'Verified on sampled pages', 'church-website-connector' );
}

/**
 * Record independent observations and review checked versions.
 *
 * @param array $view Screen state.
 */
function history_screen( array $view ): void {
	$data = $view['data'];
	echo '<section><h2>' . esc_html( __( '5. Check the result', 'church-website-connector' ) ) . '</h2>';
	if ( $data['config'] && ! suspended( $data ) ) {
		echo '<p>' . esc_html( __( 'Test signed out on fresh and cached pages. Check requests and storage before a choice, after refusal, after acceptance and after withdrawal. Test ordinary links with scripts off.', 'church-website-connector' ) ) . '</p>';
		start_form( $view );
		echo '<label for="cw-scope">' . esc_html( __( 'Evidence for version', 'church-website-connector' ) . ' ' . $data['revision'] ) . '</label><p id="cw-guidance">' . esc_html( __( 'Use up to 2,000 characters. Include the test date, pages, browsers, observed requests, limitations and evidence reference. Exclude personal details.', 'church-website-connector' ) ) . '</p><textarea id="cw-scope" name="scope" rows="4" required aria-describedby="cw-guidance cw-count">' . esc_textarea( $view['failed'] ? ( $view['input']['scope'] ?? '' ) : '' ) . '</textarea>';
		echo '<p id="cw-count" role="status" data-used="' . esc_attr__( 'Characters used', 'church-website-connector' ) . '" data-limit="2000" data-error="' . esc_attr__( 'Shorten the evidence to 2,000 characters or fewer.', 'church-website-connector' ) . '"></p>';
		show_issue( 'scope', $view['issues'] );
		$active = enabled( $data['config'] );
		echo '<p>' . esc_html( $active ? __( 'Choose one result. Reporting a problem immediately suspends managed loading. Independent scripts can continue.', 'church-website-connector' ) : __( 'Choose one result. Reporting a problem flags the notice for review.', 'church-website-connector' ) ) . '</p>';
		decision( 'success', __( 'Record successful check', 'church-website-connector' ) );
		decision( 'problem', $active ? __( 'Report problem and suspend', 'church-website-connector' ) : __( 'Report a problem', 'church-website-connector' ) );
		echo '</form>';
	} else {
		route_link( 'overview', __( 'Check current settings', 'church-website-connector' ) );
	}
	echo '</section><section><h2>' . esc_html( __( 'Last 30 changes', 'church-website-connector' ) ) . '</h2>';
	if ( ! $data['history'] ) {
		echo '<p>' . esc_html( __( 'No changes recorded', 'church-website-connector' ) ) . '</p>';
	}
	foreach ( array_reverse( $data['history'], true ) as $index => $row ) {
		$user     = get_userdata( $row['user'] );
		$previous = $data['history'][ $index - 1 ]['config'] ?? array();
		$action   = match ( $row['action'] ) {
			'check' => check_label( $row['checks'] ),
			'suspend' => __( 'Managed services suspended', 'church-website-connector' ),
			'stop' => __( 'Switched off', 'church-website-connector' ),
			default => __( 'Settings applied', 'church-website-connector' ),
		};
		echo '<article><h3>' . esc_html( '#' . $row['revision'] . ' · ' . $action ) . '</h3><p>' . esc_html( wp_date( 'j M Y H:i', $row['time'] ) . ' · ' . ( $user->display_name ?? __( 'Former administrator', 'church-website-connector' ) ) ) . '</p>';
		if ( 'check' === $row['action'] ) {
			echo '<p class="cw-sample">' . esc_html( __( 'Tested version', 'church-website-connector' ) . ' ' . ( $row['checks']['revision'] ?? $row['revision'] - 1 ) . ' · ' . $row['checks']['scope'] ) . '</p>';
			if ( 'verified-on-sampled-pages' === $row['checks']['result'] ) {
				start_form( $view );
				echo '<input type="hidden" name="restore" value="' . absint( $row['revision'] ) . '">';
				decision( 'restore', __( 'Review this checked version', 'church-website-connector' ) . ' #' . $row['revision'] );
				echo '</form>';
			}
		} elseif ( 'apply' === $row['action'] ) {
			$services = enabled( $row['config'] );
			echo '<p>' . esc_html( $services ? __( 'Configured services', 'church-website-connector' ) . ' · ' . implode( ', ', $services ) : __( 'No optional services configured', 'church-website-connector' ) ) . '</p>';
			if ( ! $previous ) {
				echo '<p>' . esc_html( $index || 1 === $row['revision'] ? __( 'Initial settings', 'church-website-connector' ) : __( 'Earlier settings are outside this history.', 'church-website-connector' ) ) . '</p>';
			} else {
				$defaults = array_fill_keys( array_keys( FIELDS ), '' );
				$changed  = array_intersect_key( field_names(), array_diff_assoc( $row['config'] + $defaults, $previous + $defaults ) );
				echo '<p>' . esc_html( $changed ? __( 'Changed fields', 'church-website-connector' ) . ' · ' . implode( ', ', $changed ) : __( 'Settings reviewed again', 'church-website-connector' ) ) . '</p>';
			}
		}
		echo '</article>';
	}
	echo '</section>';
}
