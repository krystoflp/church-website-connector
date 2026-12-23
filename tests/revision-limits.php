<?php
/** Run in a new WordPress request for each fixed limit, before core defines its default. */
define( 'WP_POST_REVISIONS', __FIXED_LIMIT__ );
require '/wordpress/wp-load.php';

use ChurchWebsiteConnector as C;
use ChurchWebsiteConnector\RevisionRetention as R;

wp_set_current_user( 1 );
$original = C\settings();
$cases = array();
function limit_check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	$GLOBALS['cases'][] = $message;
}
function count_history( $id ) {
	return count( wp_get_post_revisions( $id, array( 'check_enabled' => false ) ) );
}
limit_check( true === C\configure( array( 'revision_retention' => false ) + $original ), 'Choose off' );
limit_check( ! R\active() && ! wp_next_scheduled( R\HOOK ), 'Off before opt-in' );
$ids = array();
foreach ( array( 'post', 'page' ) as $type ) {
	$id = wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Before' ) );
	$ids[ $type ] = $id;
	wp_update_post( array( 'ID' => $id, 'post_title' => 'Ordinary limit' ) );
	limit_check( wp_revisions_to_keep( get_post( $id ) ) === (int) WP_POST_REVISIONS && count_history( $id ) === ( WP_POST_REVISIONS ? 1 : 0 ), "$type observes the fixed limit while off" );
}
limit_check( true === C\configure( array( 'revision_retention' => true ) + $original ), 'Enable' );
foreach ( $ids as $type => $id ) {
	$before = count_history( $id );
	for ( $i = 1; $i <= 12; ++$i ) {
		wp_update_post( array( 'ID' => $id, 'post_title' => "Change $i" ) );
	}
	limit_check( count_history( $id ) === $before + 12, "$type saves override the constant" );
}
$zero = static fn() => 0;
foreach ( array( 'wp_revisions_to_keep', 'wp_post_revisions_to_keep', 'wp_page_revisions_to_keep' ) as $hook ) {
	add_filter( $hook, $zero, 9999 );
}
register_post_type( 'retention_test', array( 'supports' => array( 'title', 'revisions' ) ) );
$other = wp_insert_post( array( 'post_type' => 'retention_test', 'post_title' => 'Other' ) );
limit_check( 0 === wp_revisions_to_keep( get_post( $other ) ), 'Unrelated revision-enabled type retains its filter' );
foreach ( $ids as $type => $id ) {
	$before = count_history( $id );
	wp_update_post( array( 'ID' => $id, 'post_title' => 'Filtered save' ) );
	limit_check( count_history( $id ) === $before + 1, "$type survives general and type filters" );
}
limit_check( true === C\configure( array( 'revision_retention' => false ) + $original ) && ! wp_next_scheduled( R\HOOK ), 'Opt-out unschedules' );
foreach ( $ids as $type => $id ) {
	$before = count_history( $id );
	wp_update_post( array( 'ID' => $id, 'post_title' => 'Disabled' ) );
	limit_check( count_history( $id ) === $before && 0 === wp_revisions_to_keep( get_post( $id ) ), "$type restores plugin filters" );
	foreach ( array( 'wp_revisions_to_keep', 'wp_post_revisions_to_keep', 'wp_page_revisions_to_keep' ) as $hook ) {
		remove_filter( $hook, $zero, 9999 );
	}
	wp_update_post( array( 'ID' => $id, 'post_title' => 'Back to core' ) );
	limit_check( count_history( $id ) === ( WP_POST_REVISIONS ? 10 : $before ), "$type returns to the core limit after opt-out" );
	wp_delete_post( $id, true );
	foreach ( array( 'wp_revisions_to_keep', 'wp_post_revisions_to_keep', 'wp_page_revisions_to_keep' ) as $hook ) {
		add_filter( $hook, $zero, 9999 );
	}
}
wp_delete_post( $other, true );
C\configure( $original );
file_put_contents( '/reports/revision-limit-' . wp_json_encode( WP_POST_REVISIONS ) . '.json', wp_json_encode( $cases ) );
