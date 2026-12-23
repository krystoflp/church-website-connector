<?php
/**
 * Per-attachment withdrawal following a customer request.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Withdrawal;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

const CONFIRM = 'I have separate approval to permanently delete this reviewed attachment and all listed files.';

/**
 * Require site binding, administrator access and native permission for this item.
 *
 * @param mixed $input Ability arguments.
 */
function permission( mixed $input ): bool {
	return Connector\feature_enabled( 'rest_tools' ) && current_user_can( 'manage_options' )
		&& is_array( $input ) && ( $input['site_url'] ?? null ) === Connector\bound_site()
		&& is_int( $input['attachment_id'] ?? null ) && $input['attachment_id'] > 0
		&& current_user_can( 'delete_post', $input['attachment_id'] );
}

/**
 * Include common block, shortcode, attachment page, featured image and menu references.
 *
 * @param int   $id Attachment ID.
 * @param array $names Reviewed filenames.
 */
function references( int $id, array $names ): ?array {
	global $wpdb;
	$db      = $wpdb;
	$files   = implode( '|', array_map( 'preg_quote', $names ) );
	$pattern = $files . '|(wp-image-|wp-att-|attachment[_-]|attachment_id=|[[:alnum:]_]*id["[:space:]]*:[[:space:]"]*)' . $id . '([^0-9]|$)|ids?=[^]]*[", ]' . $id . '([^0-9]|$)';
	$posts   = $db->get_col( $db->prepare( "SELECT ID FROM {$db->posts} WHERE ID<>%d AND post_type<>'revision' AND (post_parent=%d OR post_content REGEXP %s OR post_excerpt REGEXP %s OR guid REGEXP %s) LIMIT 51", $id, $id, $pattern, $pattern, $files ) );
	if ( ! RestTools\related_read_succeeded( $posts ) ) {
		return null;
	}
	$meta = $db->get_col( $db->prepare( "SELECT DISTINCT post_id FROM {$db->postmeta} WHERE post_id<>%d AND (meta_value REGEXP %s OR (meta_value=%s AND meta_key NOT IN ('_edit_last','_wp_page_template'))) LIMIT 51", $id, $pattern . '|[;{]i:' . $id . ';', (string) $id ) );
	if ( ! RestTools\related_read_succeeded( $meta ) ) {
		return null;
	}
	$options = $db->get_col( $db->prepare( "SELECT option_name FROM {$db->options} WHERE (option_name LIKE 'widget_%%' OR option_name LIKE 'theme_mods_%%' OR option_name='site_icon') AND (option_value REGEXP %s OR option_value=%s) LIMIT 51", $pattern . '|[;{]i:' . $id . ';', (string) $id ) );
	if ( ! RestTools\related_read_succeeded( $options ) ) {
		return null;
	}
	$comments = $db->get_col( $db->prepare( "SELECT comment_ID FROM {$db->comments} WHERE comment_post_ID=%d OR comment_content REGEXP %s OR comment_author_url REGEXP %s LIMIT 51", $id, $pattern, $files ) );
	if ( ! RestTools\related_read_succeeded( $comments ) ) {
		return null;
	}
	return array(
		'comments'        => $comments,
		'posts'           => $posts,
		'metadata_owners' => $meta,
		'settings'        => $options,
	);
}

/**
 * Only local, regular files with a canonical public URL and a bounded manifest.
 *
 * @param array $input Site, attachment and customer reference.
 * @param bool  $check_public Verify the successor download.
 */
function inspect_media( array $input, bool $check_public = false ): array|\WP_Error {
	$id = $input['attachment_id'];
	wp_cache_delete( $id, 'posts' );
	wp_cache_delete( $id, 'post_meta' );
	$post  = RestTools\stored_post( $id );
	$error = RestTools\error( 'withdrawal', 'Cannot safely establish attachment ownership, references or local files. Review manually.', 409 );
	if ( ! $post || 'attachment' !== $post->post_type || 'inherit' !== $post->post_status || ! permission( $input )
		|| ! is_string( $input['request_ref'] ?? null ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $input['request_ref'] ) ) {
		return $error;
	}
	require_once __DIR__ . '/post-files.php';
	$path     = Connector\PostFiles\reviewable_upload( $id );
	$uploads  = wp_get_upload_dir();
	$relative = get_post_meta( $id, '_wp_attached_file', true );
	$metadata = get_post_meta( $id, '_wp_attachment_metadata', false );
	$data     = $metadata[0] ?? array();
	if ( ! $path || ! is_array( $metadata ) || ! is_string( $relative ) || ! preg_match( '~^(?:[0-9]{4}/[0-9]{2}/)?[a-zA-Z0-9_-][a-zA-Z0-9_.-]*\.[a-zA-Z0-9]+$~D', $relative )
		|| $path !== $uploads['basedir'] . '/' . $relative || get_attached_file( $id ) !== $path
		|| array( $relative ) !== get_post_meta( $id, '_wp_attached_file', false ) || count( $metadata ) > 1 || ! is_array( $data )
		|| ( $data['file'] ?? $relative ) !== $relative || isset( $data['thumb'] ) || get_post_meta( $id, '_wp_attachment_backup_sizes', false )
		|| ! is_array( $data['sizes'] ?? array() ) || count( $data['sizes'] ?? array() ) > 30
		|| wp_check_filetype( $relative )['type'] !== $post->post_mime_type ) {
		return $error;
	}
	$url = $uploads['baseurl'] . '/' . $relative;
	if ( ! str_starts_with( $url, trailingslashit( Connector\bound_site() ) ) || wp_get_attachment_url( $id ) !== $url ) {
		return $error;
	}
	$names = array( basename( $path ) );
	foreach ( $data['sizes'] ?? array() as $size ) {
		if ( ! is_array( $size ) ) {
			return $error;
		}
		$names[] = $size['file'] ?? null;
	}
	if ( isset( $data['original_image'] ) ) {
		$names[] = $data['original_image'];
	}
	$files = array();
	$total = 0;
	foreach ( $names as $name ) {
		if ( ! is_string( $name ) || ! preg_match( '/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*\.[a-zA-Z0-9]+$/D', $name )
			|| ( $names[0] !== $name && ! wp_match_mime_types( 'image', (string) wp_check_filetype( $name )['type'] ) ) ) {
			return $error;
		}
		$file = dirname( $path ) . '/' . $name;
		clearstatcache( true, $file );
		if ( realpath( $file ) !== $file || ! is_file( $file ) || ! is_readable( $file ) || ! wp_is_writable( dirname( $file ) ) ) {
			return $error;
		}
		$bytes  = wp_filesize( $file );
		$total += $bytes;
		if ( ! $bytes || $total > 50 * MB_IN_BYTES ) {
			return $error;
		}
		$hash = hash_file( 'sha256', $file );
		if ( ! $hash ) {
			return $error;
		}
		$files[ $file ] = array(
			'url'    => dirname( $url ) . '/' . $name,
			'bytes'  => $bytes,
			'sha256' => $hash,
		);
	}
	$successor = successor( $input, $check_public );
	if ( is_wp_error( $successor ) ) {
		return $successor;
	}
	$refs = references( $id, $names );
	if ( null === $refs ) {
		return $error;
	}
	return array(
		'files'      => $files,
		'successor'  => $successor,
		'references' => $refs,
		'state'      => hash( 'sha256', maybe_serialize( array( $post, $metadata, $input['site_url'], $input['request_ref'], get_current_user_id() ) ) ),
	);
}

/**
 * Require the reviewed public successor when retiring superseded media.
 *
 * @param array $input Withdrawal request.
 * @param bool  $check_public Verify the public download.
 */
function successor( array $input, bool $check_public ): array|\WP_Error|null {
	if ( ! array_key_exists( 'replacement_id', $input ) && ! array_key_exists( 'replacement_sha256', $input ) ) {
		return null;
	}
	$id     = $input['replacement_id'] ?? null;
	$digest = $input['replacement_sha256'] ?? null;
	$pair   = is_int( $id ) && $id > 0 && is_string( $digest ) ? Connector\Workbook\pair( $input['attachment_id'], $id, $digest, $check_public ) : null;
	return $pair['replacement'] ?? RestTools\error( 'successor', 'Verify the different, same-type successor and its signed-out bytes before retirement.', 409 );
}

/**
 * Bind approval to the actor, request and exact reviewed files.
 *
 * @param array $review Private manifest.
 * @param int   $expires Expiration timestamp.
 */
function signature( array $review, int $expires ): string {
	return hash_hmac( 'sha256', $expires . maybe_serialize( $review ), wp_salt() );
}

/**
 * Describe one permanent withdrawal and withhold approval for unresolved references.
 *
 * @param mixed $input Preview arguments.
 */
function preview( mixed $input ): array|\WP_Error {
	if ( ! permission( $input ) || array_diff( array_keys( $input ), array( 'site_url', 'attachment_id', 'request_ref', 'replacement_id', 'replacement_sha256' ) ) ) {
		return RestTools\error( 'withdrawal_permission', 'Check the site, request reference and deletion permissions.', 403 );
	}
	$review = inspect_media( $input, true );
	if ( is_wp_error( $review ) ) {
		return $review;
	}
	$result = $input + array(
		'successor'  => $review['successor'],
		'files'      => array_values( $review['files'] ),
		'references' => $review['references'],
		'coverage'   => 'Up to 51 matches per group. Check external links, revisions, encoded references, custom tables and plugin storage manually. Permanent removal has no automatic undo.',
		'blocked'    => (bool) array_filter( $review['references'] ),
	);
	if ( ! $result['blocked'] ) {
		$result['expires'] = time() + 900;
		$result['review']  = signature( $review, $result['expires'] );
	}
	return $result;
}

/**
 * Check the review inside the core deletion filter under the media lock.
 *
 * @param mixed $input Confirmed review.
 */
function apply( mixed $input ): array|\WP_Error {
	$error = RestTools\error( 'withdrawal_review', 'Missing, stale or blocked approval. Review this attachment again.', 409 );
	if ( ! permission( $input ) || ( $input['confirmation'] ?? null ) !== CONFIRM
		|| array_diff( array_keys( $input ), array( 'attachment_id', 'site_url', 'request_ref', 'confirmation', 'expires', 'review', 'replacement_id', 'replacement_sha256' ) )
		|| ! is_string( $input['review'] ?? null ) || ! is_int( $input['expires'] ?? null ) || time() >= $input['expires'] ) {
		return $error;
	}
	$successor = successor( $input, true );
	if ( is_wp_error( $successor ) ) {
		return $successor;
	}
	$id   = $input['attachment_id'];
	$lock = RestTools\lock_item( 'media', $id );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	$approved = array();
	$guard    = static function ( $decision, $post, $force ) use ( $input, $id, $lock, &$approved ) {
		if ( null !== $decision || ! $force || $id !== $post->ID ) {
			return false;
		}
		$review = inspect_media( $input );
		if ( is_wp_error( $review ) || array_filter( $review['references'] )
			|| ! hash_equals( signature( $review, $input['expires'] ), $input['review'] )
			|| time() >= $input['expires'] || time() >= json_decode( $lock[1], true )['expires'] || RestTools\option_bytes( $lock[0] ) !== $lock[1] ) {
			return false;
		}
		$approved = $review['files'];
		return null;
	};
	$restrict = static function ( $path ) use ( &$approved ) {
		return isset( $approved[ $path ] ) && realpath( $path ) === $path && hash_file( 'sha256', $path ) === $approved[ $path ]['sha256'] ? $path : '';
	};
	try {
		wp_cache_delete( $id, 'posts' );
		if ( 'attachment' !== get_post_type( $id ) ) {
			return $error;
		}
		add_filter( 'pre_delete_attachment', $guard, PHP_INT_MAX, 3 );
		add_filter( 'wp_delete_file', $restrict, PHP_INT_MAX );
		$deleted = wp_delete_attachment( $id, true );
	} finally {
		remove_filter( 'wp_delete_file', $restrict, PHP_INT_MAX );
		remove_filter( 'pre_delete_attachment', $guard, PHP_INT_MAX );
		RestTools\conditional_delete( $lock[0], $lock[1] );
	}
	if ( ! $approved ) {
		return $error;
	}
	global $wpdb;
	clearstatcache();
	if ( ! $deleted || RestTools\stored_post( $id ) || $wpdb->last_error || array_filter( array_keys( $approved ), 'file_exists' ) ) {
		return RestTools\error( 'withdrawal_partial', 'Removal incomplete or uncertain. Inspect the attachment and every preview URL before any further action.', 500 );
	}
	return array(
		'attachment_id'       => $id,
		'request_ref'         => $input['request_ref'],
		'local_removal'       => true,
		'public_verification' => 'pending',
		'urls'                => array_column( $approved, 'url' ),
	);
}

/**
 * Expose the two withdrawal steps through authenticated tools.
 */
function register_abilities(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! Connector\feature_enabled( 'rest_tools' ) ) {
		return;
	}
	$fields                       = array(
		'site_url'      => array(
			'type' => 'string',
			'enum' => array( Connector\bound_site() ),
		),
		'attachment_id' => array(
			'type'    => 'integer',
			'minimum' => 1,
		),
		'request_ref'   => array(
			'type'    => 'string',
			'pattern' => '^[a-zA-Z0-9_-]{1,64}$',
		),
	);
	$fields['replacement_id']     = $fields['attachment_id'];
	$fields['replacement_sha256'] = array(
		'type'    => 'string',
		'pattern' => '^[0-9a-f]{64}$',
	);
	foreach ( array( 'preview', 'apply' ) as $action ) {
		$write = 'apply' === $action;
		if ( $write ) {
			$fields['review']       = array(
				'type'    => 'string',
				'pattern' => '^[0-9a-f]{64}$',
			);
			$fields['expires']      = array( 'type' => 'integer' );
			$fields['confirmation'] = array(
				'type' => 'string',
				'enum' => array( CONFIRM ),
			);
		}
		wp_register_ability(
			'church-connector/' . $action . '-media-removal',
			array(
				'label'               => ucfirst( $action ) . ' reviewed media removal',
				'description'         => $write ? 'DESTRUCTIVE: permanently delete one reviewed attachment and listed files. For superseded media repeat replacement_id and replacement_sha256 from the preview. Requires separate explicit approval per attachment after manual coverage checks. Verify every returned URL signed out. Never retry blindly.' : 'Inspect one withdrawal. For superseded media supply both replacement_id and replacement_sha256. Omit both only for customer-requested removal without replacement. Supply an opaque ticket reference. Review every file, references and coverage gaps before seeking separate permanent deletion approval. Expires after 15 minutes.',
				'category'            => 'church-connector',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $fields,
					'required'             => array_values( array_diff( array_keys( $fields ), array( 'replacement_id', 'replacement_sha256' ) ) ),
					'additionalProperties' => false,
				),
				'permission_callback' => __NAMESPACE__ . '\\permission',
				'execute_callback'    => __NAMESPACE__ . '\\' . $action,
				'meta'                => array(
					'show_in_rest' => false,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => ! $write,
						'destructive' => $write,
						'idempotent'  => ! $write,
					),
				),
			)
		);
	}
}

add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_abilities' );
