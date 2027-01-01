<?php
/**
 * Post Expiry schedules and projected category membership.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\PostExpiry;

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\ReviewActions as A;
use ChurchWebsiteConnector\RestTools as R;
defined( 'ABSPATH' ) || exit;

/**
 * Distinguish similarly named terms by their hierarchy.
 *
 * @param array $ids Category IDs.
 */
function names( array $ids ): string {
	$list = array();
	foreach ( $ids as $term ) {
		$path   = get_term_parents_list(
			$term,
			'category',
			array(
				'separator' => ' › ',
				'link'      => false,
			)
		);
		$list[] = is_wp_error( $path ) ? 'Missing category #' . $term : rtrim( wp_strip_all_tags( $path ), ' ›' );
	}
	return $list ? implode( ', ', $list ) : 'None';
}

/**
 * Describe intended category changes in reading order.
 *
 * @param array $row Timeline entry.
 */
function wording( array $row ): string {
	if ( 'unpublish' === $row['action'] ) {
		return 'Return this post to draft';
	}
	$parts = array();
	foreach ( array( 'remove', 'add' ) as $field ) {
		$ids = terms( $row, $field );
		if ( $ids ) {
			$parts[] = ucfirst( $field ) . ' ' . names( $ids );
		}
	}
	return implode( ' · ', $parts );
}

/**
 * Format the saved site time with its original zone.
 *
 * @param array $row Timeline entry.
 */
function when( array $row ): string {
	return wp_date( $row['timestamp'] % 60 ? 'j M Y, H:i:s' : 'j M Y, H:i', $row['timestamp'], new \DateTimeZone( $row['zone'] ) ) . ' ' . $row['zone'];
}

/**
 * Translate internal status codes into editorial language.
 *
 * @param string $status Stored status.
 */
function state_label( string $status ): string {
	return match ( $status ) {
		'cleared'=>'Record cleared', 'pending', 'scheduled'=>'Scheduled', 'running'=>'Processing', 'partial'=>'Partially completed', 'unverified'=>'Needs review', 'unscheduled'=>'Missing trigger', 'off'=>'No change scheduled', default=>ucfirst( $status )};
}

/**
 * Summarise each schedule in the posts list and editor.
 *
 * @param int $id Post ID.
 */
function label( int $id ): string {
	$items = schedules( $id );
	if ( isset( $items['invalid'] ) ) {
		return 'Needs attention · Check the saved expiry records';
	}
	$issues = 0;
	$count  = 0;
	$next   = '';
	$last   = '';
	foreach ( timeline( $id, $items ) as $row ) {
		if ( isset( $row['conflict'] ) || ! in_array( $row['status'], array( 'pending', 'running', 'completed' ), true ) ) {
			++$issues;
		} elseif ( 'pending' === $row['status'] ) {
			++$count;
			if ( ! $next ) {
				$next = when( $row ) . ' · ' . wording( $row );
			}
		} else {
			$last = state_label( $row['status'] ) . ' · ' . when( $row );
		}
	}
	$summary = $issues ? 'Needs attention · ' . $issues . ( 1 === $issues ? ' change to check' : ' changes to check' ) : '';
	if ( $count ) {
		return ( $issues ? $summary . ' · ' : '' ) . $count . ( 1 === $count ? ' change scheduled' : ' changes scheduled' ) . ' · Next ' . $next;
	}
	return $summary ? $summary : ( $last ? $last : 'No change scheduled' );
}
add_filter( 'manage_post_posts_columns', static fn( $columns )=>$columns + array( 'cwc_expiry' => 'Post Expiry' ) );
add_action(
	'manage_post_posts_custom_column',
	static function ( $column, $id ) {
		if ( 'cwc_expiry' === $column ) {
			echo esc_html( label( $id ) );
		}
	},
	10,
	2
);

/**
 * Link the post editor to the review form.
 *
 * @param int $id WordPress target ID.
 */
function link( int $id ): void {
	echo '<a href="' . esc_url(
		add_query_arg(
			array(
				'page' => 'cwc-expiry',
				'post' => $id,
			),
			admin_url( 'admin.php' )
		)
	) . '">' . esc_html( label( $id ) . ' — Review expiry' ) . '</a>';
}
add_action(
	'add_meta_boxes_post',
	static function () {
		if ( current_user_can( 'manage_options' ) ) {
			add_meta_box(
				'cwc-expiry',
				'Post Expiry',
				static function ( $post ) {
					link( $post->ID );
				},
				'post',
				'side'
			);
		}
	}
);
add_action(
	'admin_menu',
	static function () {
		$hook = add_submenu_page( 'church-website-connector', 'Post Expiry', 'Post Expiry', 'manage_options', 'cwc-expiry', __NAMESPACE__ . '\\page' );
		add_action( 'load-' . $hook, __NAMESPACE__ . '\\handle' );
	},
	50
);
add_action(
	'admin_enqueue_scripts',
	static function ( $hook ) {
		if ( str_ends_with( $hook, '_page_cwc-expiry' ) ) {
			wp_enqueue_style( 'cwc-expiry', plugins_url( 'assets/post-expiry.css', dirname( __DIR__ ) . '/church-website-connector.php' ), array(), C\VERSION );
		}
	}
);

/**
 * Build an administration link for the selected post.
 *
 * @param int   $id Post ID.
 * @param array $params Navigation arguments.
 */
function url( int $id, array $params = array() ): string {
	return add_query_arg(
		array(
			'page' => 'cwc-expiry',
			'post' => $id,
		) + $params,
		admin_url( 'admin.php' )
	);
}

/**
 * Share the processed request with the screen after admin headers load.
 *
 * @param ?array $update Processed submission.
 */
function view( ?array $update = null ): array {
	static $state = array();
	if ( null !== $update ) {
		$state = $update;
	}
	return $state;
}

/**
 * Carry selected fields through the next nonce-protected step.
 *
 * @param int   $id Post ID.
 * @param array $choice Selected fields.
 */
function fields( int $id, array $choice ): void {
	wp_nonce_field( 'cwc_expiry_' . $id );
	foreach ( $choice as $field => $value ) {
		foreach ( (array) $value as $part ) {
			echo '<input type="hidden" name="choice[' . esc_attr( $field ) . ']' . ( is_array( $value ) ? '[]' : '' ) . '" value="' . esc_attr( (string) $part ) . '">';
		}
	}
}

/**
 * Validate the shape and types of submitted editorial choices.
 *
 * @param array $raw Submitted form fields.
 */
function submitted( array $raw ): array {
	$choice = array();
	foreach ( array( 'action', 'local', 'schedule_id' ) as $field ) {
		if ( isset( $raw[ $field ] ) ) {
			$choice[ $field ] = sanitize_text_field( $raw[ $field ] );
		}
	}
	if ( isset( $raw['revision'] ) ) {
		$choice['revision'] = absint( $raw['revision'] );
	}
	if ( isset( $raw['reconciled'] ) ) {
		$choice['reconciled'] = true;
	}
	foreach ( array( 'adds', 'removes' ) as $field ) {
		if ( 'categories' === ( $choice['action'] ?? '' ) && isset( $raw[ $field ] ) ) {
			$choice[ $field ] = array_map( static fn( $v )=>is_string( $v ) && ctype_digit( $v ) ? (int) $v : 0, (array) $raw[ $field ] );
		}
	}
	if ( isset( $choice['local'] ) && 16 === strlen( $choice['local'] ) ) {
		$choice['local'] .= ':00';
	}
	return $choice;
}

/**
 * Keep one live review per administrator and post.
 *
 * @param int $id Post ID.
 */
function review_key( int $id ): string {
	return 'cwc_expiry_review_' . get_current_user_id() . '_' . $id;
}

/**
 * Rebuild and consume the review while holding the post lock.
 *
 * @param int     $id Post ID.
 * @param array   $choice Selected fields.
 * @param string  $token Single-use approval.
 * @param ?string $saved_message Result for the redirect.
 */
function approve( int $id, array $choice, string $token, ?string &$saved_message = null ): array|\WP_Error {
	$lock = R\lock_item( 'post', $id );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		$name  = review_key( $id );
		$saved = get_option( $name );
		$plan  = plan( $id, $choice );
		if ( ! is_array( $saved ) || is_wp_error( $plan ) || $saved['expires'] < time() || ! hash_equals( $saved['token'], $token ) || A\digest( array( C\current_identity(), $id, $choice, $plan ) ) !== $saved['digest'] || ! R\conditional_delete( $name, $saved ) ) {
			return A\conflict( 'The review has expired, changed or already been used. Check the timeline and review again.' );
		}
		$event         = $plan['after'] ? $plan['after'] : $plan['before'];
		$prefix        = $plan['after'] ? 'Change saved' : ( in_array( $event['status'], ACTIVE, true ) ? 'Schedule cancelled' : 'Record cleared. The post is unchanged' );
		$saved_message = $prefix . ' · ' . when( $event ) . ' · ' . ( $event['wording'] ?? wording( $event ) );
		return commit( $id, $plan );
	} finally {
		R\conditional_delete( $lock[0], $lock[1] );
	}
}

/**
 * Process the administration form before sending headers.
 */
function handle(): void {

	$id = absint( $_GET['post'] ?? 0 );
	if ( ! $id || ! permitted( $id ) || ! C\is_bound() || ! isset( $_POST['choice'] ) ) {
		return;
	}
	check_admin_referer( 'cwc_expiry_' . $id );
	$choice = submitted( map_deep( wp_unslash( (array) $_POST['choice'] ), 'sanitize_text_field' ) );
	$step   = sanitize_key( wp_unslash( $_POST['step'] ?? '' ) );
	$state  = array(
		'choice' => $choice,
		'step'   => $step,
	);
	if ( 'confirm' === $step ) {
		$result = approve( $id, $choice, sanitize_text_field( wp_unslash( $_POST['approval'] ?? '' ) ), $saved_message );
		if ( ! is_wp_error( $result ) ) {
			$notice   = array(
				'key'     => wp_generate_uuid4(),
				'expires' => time() + 300,
				'message' => $saved_message,
			);
			$redirect = update_option( review_key( $id ) . '_notice', $notice, false ) ? array( 'saved' => $notice['key'] ) : array();
			wp_safe_redirect( url( $id, $redirect ) );
			exit;
		}
		$state['error'] = $result->get_error_message();
	} elseif ( 'review' === $step || ( 'choose' === $step && 'unpublish' === ( $choice['action'] ?? '' ) ) ) {
		$plan = plan( $id, $choice );
		if ( is_wp_error( $plan ) ) {
			$state['error'] = $plan->get_error_message();
		} else {
			$token = wp_generate_uuid4();
			$saved = array(
				'digest'  => A\digest( array( C\current_identity(), $id, $choice, $plan ) ),
				'token'   => $token,
				'expires' => time() + 900,
			);
			if ( update_option( review_key( $id ), $saved, false ) ) {
				$state['token'] = $token;
				$state['plan']  = $plan;
			} else {
				$state['error'] = 'Could not save the review. Please try again.';
			}
		}
	}
	view( $state );
}

/**
 * Offer only the actions that can be reviewed for this record.
 *
 * @param int   $id Post ID.
 * @param array $row Timeline entry.
 */
function controls( int $id, array $row ): void {
	$key    = $row['schedule_id'];
	$active = in_array( $row['status'], ACTIVE, true );
	if ( 'running' === $row['status'] ) {
		return;
	}
	$context = ' · ' . when( $row ) . ' · ' . wording( $row );
	if ( ( $active || in_array( $row['status'], array( 'failed', 'suspended' ), true ) ) && 'publish' === get_post_status( $id ) ) {
		$text = $active ? 'Edit' : 'Review and reschedule';
		echo '<a class="button" aria-label="' . esc_attr( $text . $context ) . '" href="' . esc_url( url( $id, array( 'edit' => $key ) ) ) . '#change">' . esc_html( $text ) . '</a> ';
	}
	$text = $active ? 'Cancel schedule' : 'Clear record';
	echo '<a class="button" aria-label="' . esc_attr( $text . $context ) . '" href="' . esc_url( url( $id, array( 'clear' => $key ) ) ) . '#change">' . esc_html( $text ) . '</a>';
}

/**
 * Render the expected or recorded result of one event.
 *
 * @param int   $id Post ID.
 * @param array $row Timeline entry.
 * @param bool  $buttons Whether to offer actions.
 */
function show_row( int $id, array $row, bool $buttons ): void {
	echo '<li><h3>' . esc_html( when( $row ) ) . '</h3><p><strong>' . esc_html( isset( $row['conflict'] ) ? 'Needs attention' : ( ! empty( $row['proposed'] ) ? 'Proposed' : state_label( $row['status'] ) ) ) . '</strong> · ' . esc_html( wording( $row ) ) . '</p>';
	if ( isset( $row['wording'] ) && wording( $row ) !== $row['wording'] ) {
		echo '<p class="cwc-warning">Originally reviewed · ' . esc_html( $row['wording'] ) . '</p>';
	}
	if ( isset( $row['projection'] ) ) {
		$effect = $row['projection'];
		echo '<p>Expected afterwards · ' . esc_html( 'draft' === $effect['result'] ? 'Draft, no longer public' : 'Published' ) . ' · ' . esc_html( names( $effect['remaining'] ) ) . '</p>';
	}
	if ( ! empty( $row['finished'] ) && isset( $row['actual'] ) ) {
		echo '<p>Checked ' . esc_html( wp_date( 'j M Y, H:i:s', $row['finished'] ) ) . ' · ' . esc_html( $row['actual_names'] ?? names( $row['actual'] ) ) . '</p>';
	}
	if ( in_array( $row['status'], array( 'partial', 'unverified', 'failed' ), true ) && 'unpublish' !== $row['action'] ) {
		$actual = categories( $id );
		echo '<p>Still to add · ' . esc_html( names( array_diff( terms( $row, 'add' ), $actual ) ) ) . '<br>Still to remove · ' . esc_html( names( array_intersect( terms( $row, 'remove' ), $actual ) ) ) . '</p>';
	}
	foreach ( array( 'conflict', 'reason' ) as $field ) {
		if ( ! empty( $row[ $field ] ) ) {
			echo '<p class="cwc-warning">' . esc_html( $row[ $field ] ) . '</p>';
		}
	}
	if ( $buttons ) {
		controls( $id, $row );
	}
	echo '</li>';
}

/**
 * Group authorised records by urgency, then order by time.
 *
 * @param \wpdb $storage Native post and schedule tables.
 */
function overview( \wpdb $storage ): void {

	$ids    = $storage->get_col( $storage->prepare( "SELECT DISTINCT p.ID FROM {$storage->posts} p JOIN {$storage->postmeta} m ON m.post_id=p.ID WHERE m.meta_key=%s AND p.post_type='post'", META ) );
	$groups = array(
		'Needs attention' => array(),
		'Upcoming'        => array(),
		'Completed'       => array(),
	);
	foreach ( $ids as $post_id ) {
		$id = (int) $post_id;
		if ( ! current_user_can( 'edit_post', $id ) ) {
			continue;
		}
		$items = schedules( $id );
		if ( isset( $items['invalid'] ) ) {
			link( $id );
		}
		foreach ( timeline( $id, $items ) as $row ) {
			$section = match ( true ) {
				'completed' === $row['status']=>'Completed', isset( $row['conflict'] )=>'Needs attention', in_array( $row['status'], array( 'pending', 'running' ), true )=>'Upcoming', default=>'Needs attention'};
			$groups[ $section ][] = array( 'id' => $id ) + $row;
		}
	}
	echo '<p>Open a published post and select Post Expiry to schedule a change.</p>';
	foreach ( $groups as $section => $group ) {
		if ( ! $group ) {
			continue;
		}
		usort( $group, static fn( $a, $b )=>$a['timestamp'] <=> $b['timestamp'] );
		echo '<h2>' . esc_html( $section ) . '</h2><ul>';
		foreach ( $group as $row ) {
			echo '<li><a href="' . esc_url( url( $row['id'] ) ) . '">' . esc_html( get_the_title( $row['id'] ) ) . '</a> · ' . esc_html( when( $row ) ) . '<br>' . esc_html( state_label( $row['status'] ) . ' · ' . wording( $row ) . ' ' . ( $row['conflict'] ?? $row['reason'] ?? '' ) ) . '</li>';
		}
		echo '</ul>';
	}
	echo '<h2>Recent activity</h2><ul>';
	foreach ( get_option( HISTORY, array() ) as $row ) {
		if ( ! current_user_can( 'edit_post', $row['id'] ) ) {
			continue;
		}
		echo '<li><strong>' . esc_html( get_the_title( $row['id'] ) ) . '</strong> · ' . esc_html( wp_date( 'j M Y, H:i:s', strtotime( $row['time'] ) ) ) . ' · ' . esc_html( state_label( $row['result'] ) ) . '<br>' . esc_html( $row['wording'] ?? ( wording( $row ) ? wording( $row ) : ucfirst( $row['action'] ) ) ) . ' · Due ' . esc_html( $row['due'] . ' ' . ( $row['zone'] ?? '' ) );
		if ( isset( $row['actual'] ) ) {
			echo '<br>Recorded result · ' . esc_html( $row['publication'] . ' · ' . ( $row['actual_names'] ?? names( $row['actual'] ) ) . ' ' . ( $row['reason'] ?? '' ) );
		}
		echo '</li>';
	}
	echo '</ul>';
}

/**
 * Show the expected impact before a single-use confirmation.
 *
 * @param int   $id Post ID.
 * @param array $state Publication status or form state.
 */
function compare_change( int $id, array $state ): void {
	$plan  = $state['plan'];
	$event = $plan['after'];
	echo '<section id="change"><h2>Review change</h2>';
	if ( $event ) {
		echo '<h3>' . esc_html( when( $event ) ) . '</h3><p>' . esc_html( wording( $event ) ) . '</p>';
		echo '<p>Expected before · ' . esc_html( names( $plan['effect']['categories'] ) ) . '</p><p>Expected afterwards · ' . esc_html( names( $plan['effect']['remaining'] ) ) . '</p>';
		echo 'draft' === $plan['effect']['result'] ? '<p>The post will return to draft and leave public listings.</p>' : '<p>The post will stay published. Its listings may change.</p>';
		if ( $plan['effect']['check_permalink'] ) {
			echo '<p class="cwc-warning">The current public address may stop working. Check links after the change.</p>';
		}
	} else {
		echo '<p>' . esc_html( when( $plan['before'] ) . ' · ' . wording( $plan['before'] ) ) . '</p><p>This removes the schedule record. It leaves the post and categories as they are.</p>';
	}
	echo '<h3>Timeline after confirmation</h3><ol>';
	foreach ( $plan['timeline'] as $row ) {
		if ( in_array( $row['status'], ACTIVE, true ) ) {
			show_row( $id, $row, false );
		}
	}
	if ( ! array_intersect( array_column( $plan['timeline'], 'status' ), ACTIVE ) ) {
		echo '<li>No changes scheduled.</li>';
	}
	$args = 'new' === $plan['selected'] ? array() : array( ( $event ? 'edit' : 'clear' ) => $plan['selected'] );
	echo '</ol><form method="post" action="' . esc_url( url( $id, $args ) ) . '">';
	fields( $id, $state['choice'] );
	echo '<input type="hidden" name="approval" value="' . esc_attr( $state['token'] ) . '"><button class="button button-primary" name="step" value="confirm">' . ( $event ? 'Confirm and schedule' : 'Confirm removal' ) . '</button> ';
	if ( $event ) {
		echo '<button class="button" name="step" value="back">Go back and edit</button> ';
	}
	echo '<a class="button" href="' . esc_url( url( $id ) ) . '">Leave unchanged</a></form></section>';
}

/**
 * Offer terms according to the projected state at the selected time.
 *
 * @param int   $id Post ID.
 * @param array $items Schedules keyed by identity.
 * @param array $choice Selected fields.
 * @param int   $stamp Selected UTC timestamp.
 */
function choose_categories( int $id, array $items, array $choice, int $stamp ): void {
	unset( $items[ $choice['schedule_id'] ] );
	$cats = categories( $id );
	foreach ( timeline( $id, $items ) as $row ) {
		if ( $row['timestamp'] < $stamp && isset( $row['projection'] ) ) {
			$cats = $row['projection']['remaining'];
		}
	}
	$all = get_terms(
		array(
			'taxonomy'   => 'category',
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	);
	if ( is_wp_error( $all ) ) {
		echo '<p>Could not read categories. Please reload.</p>';
		return;
	}
	echo '<p>Expected at this time · ' . esc_html( names( $cats ) ) . '</p><div class="cwc-columns">';
	foreach ( array(
		'removes' => 'Remove categories',
		'adds'    => 'Add categories',
	) as $field => $text ) {
		echo '<fieldset><legend>' . esc_html( $text ) . '</legend>';
		$available = 'removes' === $field ? $cats : array_diff( $all, $cats );
		if ( ! $available ) {
			echo '<p>No categories available</p>';
		}
		foreach ( $available as $term ) {
			echo '<label><input type="checkbox" name="choice[' . esc_attr( $field ) . '][]" value="' . esc_attr( $term ) . '" ' . checked( in_array( (int) $term, $choice[ $field ] ?? array(), true ), true, false ) . '> ' . esc_html( names( array( (int) $term ) ) ) . '</label>';
		}
		echo '</fieldset>';
	}
	echo '</div>';
}

/**
 * Render the time, category selection or removal step.
 *
 * @param int   $id Post ID.
 * @param array $items Schedules keyed by identity.
 * @param array $state Publication status or form state.
 */
function editor( int $id, array $items, array $state ): void {

	$clear_key = filter_input( INPUT_GET, 'clear', FILTER_UNSAFE_RAW );
	$clear     = is_string( $clear_key );

	$key = sanitize_text_field( $clear_key ?? filter_input( INPUT_GET, 'edit', FILTER_UNSAFE_RAW ) ?? 'new' );
	$old = $items[ $key ] ?? array();
	if ( 'new' !== $key && ! $old ) {
		echo '<p>This schedule no longer exists. Check the timeline.</p>';
		return;
	}
	$choice = $state['choice'] ?? array( 'schedule_id' => $key );
	if ( ! isset( $state['choice'] ) && $old ) {
		$choice['revision'] = $old['revision'] ?? 0;
		$choice['local']    = str_replace( ' ', 'T', $old['local'] );
		$choice['action']   = 'unpublish' === $old['action'] ? 'unpublish' : 'categories';
		$choice['adds']     = terms( $old, 'add' );
		$choice['removes']  = terms( $old, 'remove' );
	}
	$args = $old ? array( ( $clear ? 'clear' : 'edit' ) => $key ) : array();
	echo '<section id="change"><form method="post" action="' . esc_url( url( $id, $args ) ) . '">';
	fields( $id, array_intersect_key( $choice, array_flip( array( 'schedule_id', 'revision' ) ) ) );
	if ( $clear && $old ) {
		echo '<h2>' . ( in_array( describe( $id, $old )['status'], ACTIVE, true ) ? 'Cancel scheduled change' : 'Clear record' ) . '</h2><p>' . esc_html( when( $old ) . ' · ' . wording( $old ) ) . '</p><input type="hidden" name="choice[action]" value="cancel">';
		if ( in_array( describe( $id, $old )['status'], array( 'partial', 'unverified' ), true ) ) {
			echo '<label><input required type="checkbox" name="choice[reconciled]" value="1"> I have checked the saved post, categories and public listings against the intended change.</label>';
		}
		echo '<button name="step" value="review" class="button button-primary">Review removal</button>';
	} elseif ( 'publish' !== get_post_status( $id ) ) {
		echo '<p>Publish the post before scheduling changes.</p>';
	} else {
		$local  = $choice['local'] ?? '';
		$action = $choice['action'] ?? '';
		$date   = C\PostTools\local_date( $local );
		$step   = $state['step'] ?? '';
		$pick   = 'categories' === $action && in_array( $step, array( 'choose', 'review', 'confirm' ), true );
		echo '<h2>' . ( $old ? 'Edit scheduled change' : 'Schedule a change' ) . '</h2>';
		if ( $pick && ( is_wp_error( $date ) || $date['timestamp'] <= time() ) ) {
			echo '<p role="alert">' . esc_html( is_wp_error( $date ) ? $date->get_error_message() : 'Choose a future time.' ) . '</p>';
			$pick = false;
		}
		if ( $pick ) {
			echo '<p>' . esc_html( $date['local'] . ' ' . wp_timezone_string() ) . '</p><input type="hidden" name="choice[action]" value="categories"><input type="hidden" name="choice[local]" value="' . esc_attr( $local ) . '">';
			choose_categories( $id, $items, $choice, $date['timestamp'] );
			echo '<button name="step" value="review" class="button button-primary">Review change</button> <button class="button" name="step" value="back">Change time or action</button>';
		} else {
			echo '<fieldset><legend>What should happen?</legend>';
			foreach ( array(
				'categories' => 'Change the post’s categories',
				'unpublish'  => 'Return this post to draft',
			) as $value => $text ) {
				echo '<label><input type="radio" name="choice[action]" required value="' . esc_attr( $value ) . '" ' . checked( $action, $value, false ) . '> ' . esc_html( $text ) . '</label>';
			}
			echo '</fieldset><p>Category changes keep the post published. Returning to draft takes it offline.</p>';
			echo '<label>Date and time of change · ' . esc_html( wp_timezone_string() ) . '<br><input type="datetime-local" required step="1" name="choice[local]" value="' . esc_attr( $local ) . '"></label><p>WordPress may run this change after the selected time.</p>';
			$hint = apply_filters( 'church_connector_expiry_suggestion', '', $id );
			if ( $hint ) {
				echo '<p>' . esc_html( $hint ) . '</p>';
			}
			foreach ( array( 'adds', 'removes' ) as $field ) {
				foreach ( $choice[ $field ] ?? array() as $term ) {
					echo '<input type="hidden" name="choice[' . esc_attr( $field ) . '][]" value="' . esc_attr( $term ) . '">';
				}
			}
			echo '<button class="button button-primary" name="step" value="choose">Continue</button>';
		}
	}
	echo ' <a class="button" href="' . esc_url( url( $id ) ) . '">Leave unchanged</a></form></section>';
}

/**
 * Show the management screen or an individual timeline.
 */
function page(): void {
	if ( ! C\is_bound() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$id = absint( filter_input( INPUT_GET, 'post', FILTER_VALIDATE_INT ) );
	echo '<div class="wrap cwc-expiry"><h1>Post Expiry</h1>';
	if ( ! $id ) {
		global $wpdb;
		overview( $wpdb );
	} elseif ( permitted( $id ) ) {
		$items = schedules( $id );
		$state = view();
		echo '<p><a href="' . esc_url( url( 0 ) ) . '">All schedules</a> · <a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">Back to post</a></p><h2>' . esc_html( get_the_title( $id ) ) . '</h2><p>Current status · ' . esc_html( get_post_status_object( get_post_status( $id ) )->label ) . '</p><p>Current categories · ' . esc_html( names( categories( $id ) ) ) . '</p>';

		$token = filter_input( INPUT_GET, 'saved', FILTER_UNSAFE_RAW );
		if ( ! $state && is_string( $token ) && wp_is_uuid( $token ) ) {
			$name   = review_key( $id ) . '_notice';
			$notice = get_option( $name );
			if ( is_array( $notice ) && $notice['key'] === $token && R\conditional_delete( $name, $notice ) && $notice['expires'] >= time() ) {
				echo '<p role="status">' . esc_html( $notice['message'] ) . '</p>';
			}
		}
		if ( isset( $state['error'] ) ) {
			echo '<p role="alert">' . esc_html( $state['error'] ) . '</p>';
		}
		if ( isset( $items['invalid'] ) ) {
			echo '<p role="alert">Invalid schedule records. Check the saved data before continuing.</p>';
		} elseif ( isset( $state['plan'] ) ) {
			compare_change( $id, $state );
		} else {
			echo '<h2>Timeline</h2>';
			if ( ! $items ) {
				echo '<p>No change scheduled.</p>';
			}
			echo '<ol>';
			foreach ( timeline( $id, $items ) as $row ) {
				show_row( $id, $row, true );
			}
			echo '</ol>';
			if ( $items && 'publish' === get_post_status( $id ) ) {
				echo '<a class="button" href="' . esc_url( url( $id ) ) . '#change">Schedule another change</a>';
			}
			editor( $id, $items, $state );
		}
	}
	echo '</div>';
}
