<?php
/**
 * Conditional alt-only attachment writes.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

/**
 * Read the entire attachment row and at most one alt value without a cache.
 *
 * @param int $id WordPress target ID.
 */
function attachment_rows( int $id ): ?array {
	global $wpdb;
	$storage = $wpdb;
	$post    = $storage->get_row( $storage->prepare( "SELECT * FROM {$storage->posts} WHERE ID=%d AND post_type='attachment'", $id ), ARRAY_A );
	if ( ! $post || $storage->last_error ) {
		return null;
	}
	$rows = $storage->get_results( $storage->prepare( "SELECT meta_id,meta_value FROM {$storage->postmeta} WHERE post_id=%d AND meta_key='_wp_attachment_image_alt'", $id ), ARRAY_A );
	if ( ! related_read_succeeded( $rows ) || count( $rows ) > 1 || ( $rows && ! is_string( $rows[0]['meta_value'] ) ) ) {
		return null;
	}
	// Bind the review to the actual image, including replacements at the same path.
	$file = $storage->get_results( $storage->prepare( "SELECT meta_id,meta_value FROM {$storage->postmeta} WHERE post_id=%d AND meta_key='_wp_attached_file'", $id ), ARRAY_A );
	if ( ! related_read_succeeded( $file ) || count( $file ) > 1 ) {
		return null;
	}
	$digest = null;
	if ( str_starts_with( $post['post_mime_type'], 'image/' ) ) {
		require_once __DIR__ . '/post-files.php';
		wp_cache_delete( $id, 'post_meta' );
		$path = \ChurchWebsiteConnector\PostFiles\reviewable_upload( $id );
		if ( ! $path || ! $file || get_post_meta( $id, '_wp_attached_file', true ) !== $file[0]['meta_value'] ) {
			return null;
		}
		$digest = hash_file( 'sha256', $path );
		if ( ! $digest ) {
			return null;
		}
	}
	return array( $post, $rows, $file, $digest );
}

/**
 * Condition the metadata write on the reviewed post and alt rows.
 *
 * @param array  $item Reviewed attachment.
 * @param string $alt  Approved plain text.
 */
function save_alt( array $item, string $alt ) {
	global $wpdb;
	$storage = $wpdb;
	$id      = $item['id'];
	$error   = error( 'write_conflict', 'Attachment or alternative text changed or could not be verified. Read it again.', 409 );
	$request = new \WP_REST_Request( 'POST', '/wp/v2/media/' . $id );
	$request->set_url_params( array( 'id' => $id ) );
	$request->set_body_params( array( 'alt_text' => $alt ) );
	$controller = get_post_type_object( 'attachment' )->get_rest_controller();
	$before     = attachment_rows( $id );
	if ( ! $before || ! current_user_can( 'edit_post', $id ) || ! $controller instanceof \WP_REST_Attachments_Controller || true !== $controller->update_item_permissions_check( $request ) || ! hash_equals( $item['attachment_hash'], hash( 'sha256', maybe_serialize( $before ) ) ) ) {
		return $error;
	}
	$checks = array();
	foreach ( $before[0] as $key => $value ) {
		$checks[] = $storage->prepare( 'HEX(CAST(p.%i AS CHAR))=HEX(%s)', $key, $value );
	}
	$checks[] = $storage->prepare( "(SELECT COUNT(*) FROM {$storage->postmeta} WHERE post_id=%d AND meta_key='_wp_attached_file')=%d", $id, count( $before[2] ) );
	if ( $before[2] ) {
		$checks[] = $storage->prepare( "EXISTS (SELECT 1 FROM {$storage->postmeta} WHERE meta_id=%d AND post_id=%d AND meta_key='_wp_attached_file' AND HEX(meta_value)=HEX(%s))", $before[2][0]['meta_id'], $id, $before[2][0]['meta_value'] );
	}
	$where = implode( ' AND ', $checks );
	$match = $storage->prepare( "post_id=%d AND meta_key='_wp_attachment_image_alt'", $id );
	if ( $before[1] ) {
		$old = $before[1][0];
		$sql = $storage->prepare( "UPDATE {$storage->postmeta} a JOIN {$storage->posts} p ON p.ID=a.post_id LEFT JOIN {$storage->postmeta} b ON b.post_id=a.post_id AND b.meta_key=a.meta_key AND b.meta_id<>a.meta_id SET a.meta_value=%s WHERE a.meta_id=%d AND a.meta_key='_wp_attachment_image_alt' AND HEX(a.meta_value)=HEX(%s) AND b.meta_id IS NULL AND ", $alt, $old['meta_id'], $old['meta_value'] ) . $where;
	} else {
		$sql = $storage->prepare( "INSERT INTO {$storage->postmeta} (post_id,meta_key,meta_value) SELECT p.ID,'_wp_attachment_image_alt',%s FROM {$storage->posts} p WHERE ", $alt ) . $where . " AND NOT EXISTS (SELECT 1 FROM {$storage->postmeta} WHERE " . $match . ')';
	}
	$written = $storage->query( $sql );
	wp_cache_delete( $id, 'post_meta' );
	wp_cache_delete( $id, 'posts' );
	$after = attachment_rows( $id );
	if ( 1 !== $written || ! $after || $after[0] !== $before[0] || $after[2] !== $before[2] || $after[3] !== $before[3] || ( $after[1][0]['meta_value'] ?? null ) !== $alt ) {
		return $error;
	}
	return true;
}
