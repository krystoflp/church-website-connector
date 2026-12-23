<?php
/** A fixed clock in this test request only, for exact-second UTC checks. */
namespace ChurchWebsiteConnector\RevisionRetention {
	function time(): int {
		return $GLOBALS['retention_now'];
	}
}
namespace {
	use ChurchWebsiteConnector as C;
	use ChurchWebsiteConnector\RevisionRetention as R;
	$retention_now = time();
	require '/wordpress/wp-load.php';
	wp_set_current_user( 1 );
	$original = C\settings();
	$cases = array();
	function retention_check( $condition, $message ) {
		if ( ! $condition ) {
			throw new RuntimeException( 'Retention: ' . $message );
		}
		$GLOBALS['cases'][] = $message;
	}
	function fixture_parent( $type = 'page' ) {
		return wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => wp_generate_uuid4(), 'post_content' => 'Current content' ) );
	}
	function history( $parent, $count, $when, $autosave = false ) {
		$ids = array();
		for ( $i = 0; $i < $count; ++$i ) {
			$stamp = gmdate( 'Y-m-d H:i:s', $when );
			$id = wp_insert_post( array(
				'post_parent' => $parent, 'post_type' => 'revision', 'post_status' => 'inherit',
				'post_name' => $parent . ( $autosave ? '-autosave-v1' : '-revision-v1' ),
				'post_date_gmt' => $stamp, 'post_date' => $stamp, 'post_title' => 'Historic',
			) );
			if ( ! $id || get_post( $id )->post_date_gmt !== $stamp ) {
				throw new RuntimeException( 'Bad native history fixture' );
			}
			$ids[] = $id;
		}
		return $ids;
	}
	function remaining( $ids ) {
		return array_values( array_filter( $ids, static fn( $id ) => null !== get_post( $id ) ) );
	}
	$off = array( 'revision_retention' => false, 'revision_days' => 21, 'revision_minimum' => 25 ) + $original;
	$on = array( 'revision_retention' => true ) + $off;
	retention_check( true === C\configure( $off ) && ! R\active(), 'Explicit opt-out' );
	foreach ( array( 'revision_days' => 3651, 'revision_minimum' => 1001 ) as $key => $maximum ) {
		foreach ( array( null, false, 0, -1, 1.5, '4x', array(), $maximum ) as $bad ) {
			$before = C\settings();
			retention_check( is_wp_error( C\configure( array( $key => $bad ) + $on ) ) && C\settings() === $before, 'Reject invalid ' . $key . ' ' . wp_json_encode( $bad ) );
		}
	}
	$cutoff = $retention_now - 21 * DAY_IN_SECONDS;
	$old = $cutoff - 1;
	$recent = $cutoff + 1;
	$a = fixture_parent();
	$b = fixture_parent( 'post' );
	$c = fixture_parent();
	$d = fixture_parent( 'post' );
	$e = fixture_parent( 'attachment' );
	$a_recent = history( $a, 40, $recent );
	$a_old = history( $a, 15, $old );
	$b_old = history( $b, 40, $old );
	$b_recent = history( $b, 5, $recent );
	$autosaves = array_merge( history( $b, 1, $recent, true ), history( $a, 1, $old, true ) );
	$c_old = history( $c, 12, $old );
	$d_recent = history( $d, 25, $recent );
	$exact = history( $d, 1, $cutoff );
	$other = history( $e, 30, $old );
	$policy = R\choices( $off, array() );
	$failed = new class() extends wpdb {
		public function __construct() {
			$this->posts = 'wp_posts';
		}
		public function prepare( $query, ...$args ) {
			global $wpdb;
			return $wpdb->prepare( $query, ...$args );
		}
		public function get_results( $query = null, $output = OBJECT ) {
			$this->last_error = 'Simulated read failure';
			return array();
		}
	};
	retention_check( null === R\preview( $failed, $policy, $retention_now ), 'Failed history read cannot masquerade as an empty batch' );
	$preview = R\preview( $wpdb, $policy, $retention_now );
	retention_check( array_keys( $preview['items'] ) === array_merge( $a_old, array_slice( $b_old, 0, 10 ) ), 'Preview uses UTC and stable descending date then ID, capped at 25' );
	$_GET['revision_preview'] = wp_create_nonce( R\HOOK );
	ob_start();
	R\render();
	$html = ob_get_clean();
	retention_check( str_contains( $html, '25 eligible revisions across 2 pages or posts' ) && str_contains( $html, 'WP Rocket' ), 'Administrator preview and cleaner warning' );
	do_action( R\HOOK );
	retention_check( remaining( $a_old ) === $a_old && false === get_option( R\RESULT ), 'Preview and disabled cron are read-only' );
	retention_check( true === C\configure( $on ) && R\active(), 'Enable policy' );
	R\schedule();
	R\schedule();
	$events = array_filter( _get_cron_array(), static fn( $hooks ) => isset( $hooks[ R\HOOK ] ) );
	retention_check( 1 === count( $events ) && 'daily' === wp_get_schedule( R\HOOK ), 'Exactly one daily event' );
	$lock = C\RestTools\lock_item( 'revision_retention', 0 );
	do_action( R\HOOK );
	retention_check( false === get_option( R\RESULT ) && remaining( $a_old ) === $a_old, 'Overlapping callback refused' );
	C\RestTools\conditional_delete( $lock[0], $lock[1] );
	$moved = static fn() => 'https://copy.example';
	add_filter( 'option_home', $moved );
	do_action( R\HOOK );
	retention_check( ! R\active() && remaining( $a_old ) === $a_old, 'Moved site paused' );
	remove_filter( 'option_home', $moved );
	do_action( R\HOOK );
	$last = get_option( R\RESULT );
	retention_check( $last && 25 === $last['deleted'] && $retention_now === $last['now'] && $last['cursor'] > 0, 'First batch and timestamp recorded' );
	retention_check( ! remaining( $a_old ) && remaining( $a_recent ) === $a_recent, '40 recent and 15 older keep 40' );
	do_action( R\HOOK );
	retention_check( 10 === get_option( R\RESULT )['deleted'] && 0 === get_option( R\RESULT )['cursor'], 'Second pass finishes the remaining ten and wraps' );
	retention_check( remaining( $b_old ) === array_slice( $b_old, 20 ) && remaining( $b_recent ) === $b_recent, 'Five recent and 40 older keep the newest 25 including timestamp ties' );
	retention_check( remaining( $autosaves ) === $autosaves && wp_is_post_autosave( $autosaves[0] ) === $b, 'Autosaves survive and do not displace ordinary history' );
	retention_check( remaining( $c_old ) === $c_old, 'Twelve old revisions all survive' );
	retention_check( remaining( $exact ) === $exact && remaining( $d_recent ) === $d_recent, 'Exact UTC cutoff retained even outside minimum' );
	retention_check( remaining( $other ) === $other && 'Current content' === get_post( $a )->post_content && 'Current content' === get_post( $b )->post_content, 'Other parents and current content untouched' );
	$custom = array( 'revision_days' => 30, 'revision_minimum' => 2 ) + $on;
	C\configure( $custom );
	do_action( R\HOOK );
	retention_check( 0 === get_option( R\RESULT )['deleted'], 'Longer age applies immediately' );
	$f = fixture_parent();
	$past = history( $f, 3, $retention_now - 31 * DAY_IN_SECONDS );
	$change = static function ( $decision ) use ( $custom ) {
		C\configure( array( 'revision_minimum' => 3 ) + $custom );
		return $decision;
	};
	add_filter( 'pre_delete_post', $change );
	do_action( R\HOOK );
	remove_filter( 'pre_delete_post', $change );
	retention_check( remaining( $past ) === $past && 3 === C\settings()['revision_minimum'], 'Intervening change stops deletion' );
	C\configure( $custom );
	$withdraw = static function ( $decision ) use ( $past ) {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_name' => get_post( $past[2] )->post_parent . '-autosave-v1' ), array( 'ID' => $past[2] ) );
		return $decision;
	};
	add_filter( 'pre_delete_post', $withdraw );
	do_action( R\HOOK );
	remove_filter( 'pre_delete_post', $withdraw );
	retention_check( remaining( $past ) === $past && 0 === get_option( R\RESULT )['deleted'], 'Fresh minimum check sees changed eligibility despite cached posts' );
	history( $f, 1, $recent );
	do_action( R\HOOK );
	retention_check( remaining( $past ) === array_slice( $past, 1 ) && 1 === get_option( R\RESULT )['deleted'], 'Custom age and minimum allow exactly one deletion' );
	ob_start();
	R\render();
	$html = ob_get_clean();
	retention_check( str_contains( $html, gmdate( 'Y-m-d H:i:s', $retention_now ) . ' UTC. Number of revisions deleted was 1.' ), 'Last completed count and UTC time rendered' );
	$many = history( $f, 110, $retention_now - 32 * DAY_IN_SECONDS );
	C\configure( array( 'revision_minimum' => 200 ) + $custom );
	do_action( R\HOOK );
	retention_check( get_option( R\RESULT )['cursor'] > 0 && 0 === get_option( R\RESULT )['deleted'], 'Bounded scan advances through protected history' );
	do_action( R\HOOK );
	retention_check( 0 === get_option( R\RESULT )['cursor'] && remaining( $many ) === $many, 'Protected history does not stall later batches' );
	C\configure( $custom );
	$disable = static function ( $decision ) use ( $off ) {
		C\configure( $off );
		return $decision;
	};
	add_filter( 'pre_delete_post', $disable );
	do_action( R\HOOK );
	remove_filter( 'pre_delete_post', $disable );
	retention_check( ! wp_next_scheduled( R\HOOK ) && remaining( $many ) === $many, 'Opting out at deletion boundary preserves pending candidates' );
	C\configure( $original );
	delete_option( R\RESULT );
	foreach ( array( $a, $b, $c, $d, $e, $f ) as $id ) {
		wp_delete_post( $id, true );
	}
	file_put_contents( '/reports/revision-retention.json', wp_json_encode( array( 'checks' => count( $cases ), 'cases' => $cases ) ) );
}
