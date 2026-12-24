<?php
/**
 * Yoast Duplicate Post readiness, native duplication and transport registration.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\DuplicatePost;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\RestTools;
use ChurchWebsiteConnector\YoastRepublish as Rewrite;
use Yoast\WP\Duplicate_Post\Permissions_Helper;
use Yoast\WP\Duplicate_Post\Post_Duplicator;
use Yoast\WP\Duplicate_Post\Post_Republisher;

defined( 'ABSPATH' ) || exit;

const MINIMUM         = '4.7';
const NEXT_UNREVIEWED = '4.8';
const PLUGIN          = 'duplicate-post/duplicate-post.php';
const RECEIPT         = 'church_connector_yoast_copy_';
const EXPIRE_COPY     = 'church_connector_expire_yoast_copy';

/**
 * Return a transport-safe Yoast workflow error.
 *
 * @param string $code Stable reason code.
 * @param string $message Human-readable recovery detail.
 * @param int    $status HTTP status for REST clients.
 */
function error( string $code, string $message, int $status = 409 ): \WP_Error {
	return RestTools\workflow_error( 'church_connector_yoast_', $code, $message, $status );
}

/** Read the file version even when WordPress has not loaded the plugin. */
function status(): array {
	$file                            = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR . '/' . PLUGIN : '';
	$installed                       = '' !== $file && is_readable( $file );
	$version                         = $installed ? (string) get_file_data( $file, array( 'version' => 'Version' ) )['version'] : '';
	$active                          = in_array( PLUGIN, (array) get_option( 'active_plugins', array() ), true );
	$enabled                         = true === ( Connector\settings()['yoast_duplicate_post'] ?? true );
	$loaded                          = defined( 'DUPLICATE_POST_CURRENT_VERSION' ) && defined( 'DUPLICATE_POST_PATH' )
		&& DUPLICATE_POST_CURRENT_VERSION === $version && realpath( DUPLICATE_POST_PATH ) === realpath( dirname( $file ) );
	$interfaces                      = $loaded && is_readable( dirname( $file ) . '/admin-functions.php' )
		&& function_exists( 'duplicate_post_get_original' )
		&& method_exists( Post_Duplicator::class, 'create_duplicate_for_rewrite_and_republish' )
		&& method_exists( Post_Republisher::class, 'delete_copy' )
		&& method_exists( Permissions_Helper::class, 'is_post_type_enabled' );
	$requirement                     = 'Requires Yoast Duplicate Post ' . MINIMUM . '.x.';
	list( $state, $level, $message ) = match ( true ) {
		! $enabled => array( 'disabled', 'green', 'Switched off in Settings.' ),
		! $installed => array( 'missing', 'yellow', 'Install and activate Yoast Duplicate Post. ' . $requirement ),
		! $active => array( 'inactive', 'yellow', 'Activate Yoast Duplicate Post. ' . $requirement ),
		! preg_match( '/\A\d+\.\d+(?:\.\d+)?\z/', $version ) => array( 'version_unknown', 'red', 'WordPress could not read the installed plugin version. ' . $requirement ),
		version_compare( $version, MINIMUM, '<' ) => array( 'outdated', 'red', 'Update Yoast Duplicate Post. ' . $requirement ),
		version_compare( $version, NEXT_UNREVIEWED, '>=' ) => array( 'unreviewed_version', 'red', 'This Yoast release line needs a Connector compatibility update. ' . $requirement ),
		! $interfaces => array( 'interfaces_missing', 'red', 'The installed package did not load the required Yoast interfaces. Check the plugin installation.' ),
		(string) get_option( 'duplicate_post_version' ) !== $version => array( 'initialisation_pending', 'yellow', 'Yoast has not finished initialising this version on the WordPress administrator screen.' ),
		! Connector\feature_enabled( 'rest_tools' ) => array( 'connector_setup', 'yellow', 'Enable and configure the Connector editorial tools on this website.' ),
		default => array( 'ready', 'green', 'The Yoast integration is enabled.' ),
	};
	return array(
		'enabled'            => $enabled,
		'active'             => $active,
		'state'              => $state,
		'level'              => $level,
		'installed_version'  => '' !== $version ? $version : null,
		'minimum_version'    => MINIMUM,
		'supported_versions' => '>= ' . MINIMUM . ', < ' . NEXT_UNREVIEWED,
		'message'            => ( '' !== $version ? 'Installed ' . $version . '. ' : '' ) . $message,
	);
}

/**
 * Report site readiness and the signed-in user’s native copy capability.
 *
 * @param mixed $input Bound-site request.
 */
function diagnostics( $input ) {
	$result = RestTools\check_input( $input, array( 'site_url' ) );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$report              = status();
	$report['can_copy']  = class_exists( Permissions_Helper::class ) && ( new Permissions_Helper() )->is_current_user_allowed_to_copy();
	$report['mcp_ready'] = 'ready' === $report['state'] && Connector\feature_enabled( 'generatepress_bridge' ) && Connector\GeneratePressBridge\connection_ready();
	return $report;
}

/**
 * Match the site and recheck readiness before a tool executes.
 *
 * @param mixed $input Bound-site request.
 * @param array $keys Additional accepted arguments.
 * @param bool  $requires_copy Whether this operation requires Yoast copy permission.
 */
function authorize( $input, array $keys, bool $requires_copy = true ) {
	$result = RestTools\check_input( $input, array_merge( array( 'site_url' ), $keys ) );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$report = status();
	if ( 'ready' !== $report['state'] ) {
		$code = 'disabled' === $report['state'] ? 403 : 503;
		return new \WP_Error( 'church_connector_yoast_' . $report['state'], $report['message'], array( 'status' => $code ) + $report );
	}
	if ( $requires_copy && ! ( new Permissions_Helper() )->is_current_user_allowed_to_copy() ) {
		return error( 'forbidden', 'The signed-in WordPress user is not allowed to copy posts under Yoast Duplicate Post settings.', 403 );
	}
	return true;
}

/**
 * Read an eligible post with the current user’s editorial permissions.
 *
 * @param mixed $id Native item ID.
 * @param bool  $create Require the capability to create another item of this type.
 */
function post( $id, bool $create = false ) {
	$post = is_int( $id ) && $id > 0 ? get_post( $id ) : null;
	if ( ! $post || in_array( $post->post_type, array( 'attachment', 'revision' ), true )
		|| ! in_array( $post->post_status, array( 'publish', 'draft', 'private', 'future', 'pending' ), true ) ) {
		return error( 'target', 'Choose a valid post, page or enabled custom post type.', 404 );
	}
	$type = get_post_type_object( $post->post_type );
	if ( ! $type || ! $type->show_in_rest || ! ( new Permissions_Helper() )->is_post_type_enabled( $post->post_type ) ) {
		return error( 'post_type', 'Yoast and WordPress REST must both support the selected post type.', 403 );
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) || ( $create && ! current_user_can( $type->cap->create_posts ) ) ) {
		return error( 'forbidden', 'The signed-in account cannot edit or copy this item.', 403 );
	}
	return $post;
}

/**
 * Return editorial identity fields that can safely be shown to the caller.
 *
 * @param \WP_Post $post Verified editable item.
 */
function describe( \WP_Post $post ): array {
	return array(
		'id'     => $post->ID,
		'type'   => $post->post_type,
		'status' => $post->post_status,
		'title'  => $post->post_title,
		'url'    => 'publish' === $post->post_status ? get_permalink( $post ) : null,
	);
}

/**
 * Read the original and current draft relationships for an editable item.
 *
 * @param mixed $input Bound-site request and item ID.
 */
function get_copy( $input ) {
	$result = authorize( $input, array( 'id' ), false );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$post = post( $input['id'] ?? null );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$original = duplicate_post_get_original( $post );
	$copy     = ( new Permissions_Helper() )->get_rewrite_and_republish_copy_id( $post );
	$original = $original instanceof \WP_Post && current_user_can( 'edit_post', $original->ID ) ? describe( $original ) : null;
	$copy     = $copy && current_user_can( 'edit_post', (int) $copy ) ? get_post( (int) $copy ) : null;
	$record   = null;
	if ( ( new Permissions_Helper() )->is_rewrite_and_republish_copy( $post ) ) {
		$record = $original ? Rewrite\job( $original['id'] ) : null;
		if ( ( $record['copy_id'] ?? null ) !== $post->ID ) {
			$record = null;
		}
	} else {
		$record = Rewrite\job( $post->ID );
	}
	$rewrite = $record ? array_intersect_key( $record, array_flip( array( 'copy_id', 'state', 'time_utc', 'reason' ) ) ) : null;
	if ( $record && ! empty( $record['result']['draft_disposition'] ) ) {
		$rewrite += array_intersect_key( $record['result'], array_flip( array( 'draft_disposition', 'message' ) ) );
	}
	return array(
		'item'         => describe( $post ),
		'original'     => $original,
		'rewrite_copy' => $copy instanceof \WP_Post ? describe( $copy ) : null,
		'rewrite'      => $rewrite,
	);
}

/** Load Yoast's 4.7 backend in a temporary screen context, without running admin_init. */
function native_copy_backend(): bool {
	if ( ! function_exists( 'duplicate_post_create_duplicate' ) ) {
		if ( ! defined( 'DUPLICATE_POST_PATH' ) || ! is_readable( DUPLICATE_POST_PATH . 'admin-functions.php' ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		$screen = $GLOBALS['current_screen'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Yoast's admin file checks this screen; restore it immediately without firing the administrator lifecycle.
		$GLOBALS['current_screen'] = \WP_Screen::get( 'options-general' );
		try {
			require_once DUPLICATE_POST_PATH . 'admin-functions.php';
		} finally {
			if ( null === $screen ) {
				unset( $GLOBALS['current_screen'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the exact original screen.
				$GLOBALS['current_screen'] = $screen;
			}
		}
	}
	return function_exists( 'duplicate_post_create_duplicate' );
}

/**
 * Copy local upload bytes through WordPress without fetching public attachment URLs.
 *
 * @param int      $new_id Destination post ID.
 * @param \WP_Post $source Source post.
 * @param array    $files Files created during the transaction for rollback cleanup.
 * @throws \RuntimeException If the local file cannot be copied safely.
 */
function copy_attachments( int $new_id, \WP_Post $source, array &$files ): void {
	$attachments = get_children(
		array(
			'post_parent' => $source->ID,
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'numberposts' => 21,
		)
	);
	if ( ! $attachments ) {
		return;
	}
	$uploads = wp_get_upload_dir();
	$root    = realpath( $uploads['basedir'] );
	if ( ! $root || ! current_user_can( 'upload_files' ) || count( $attachments ) > 20 ) {
		throw new \RuntimeException( 'Attached files require upload permission and a local uploads directory. A copy can include up to twenty attached files.' );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$total = 0;
	foreach ( $attachments as $attachment ) {
		$file   = realpath( (string) get_attached_file( $attachment->ID, true ) );
		$size   = $file && is_readable( $file ) ? filesize( $file ) : false;
		$total += (int) $size;
		if ( ! $file || ! str_starts_with( wp_normalize_path( $file ), trailingslashit( wp_normalize_path( $root ) ) )
			|| ! current_user_can( 'read_post', $attachment->ID ) || ! $size || $total > 50 * MB_IN_BYTES ) {
			throw new \RuntimeException( 'Attached files must be readable local WordPress uploads and fit within the 50 MiB copy limit.' );
		}
		$temp     = wp_tempnam( wp_basename( $file ) );
		$new_file = static function ( array $upload, string $context ) use ( &$files ): array {
			if ( 'sideload' === $context && ! empty( $upload['file'] ) ) {
				$files[] = $upload['file'];
			}
			return $upload;
		};
		$parts    = static function ( array $metadata, int $id ) use ( &$files ): array {
			$main = get_attached_file( $id, true );
			if ( $main && in_array( $main, $files, true ) ) {
				foreach ( array_column( $metadata['sizes'] ?? array(), 'file' ) as $name ) {
					$files[] = dirname( $main ) . '/' . wp_basename( $name );
				}
				if ( isset( $metadata['original_image'] ) ) {
					$files[] = dirname( $main ) . '/' . wp_basename( $metadata['original_image'] );
				}
			}
			return $metadata;
		};
		add_filter( 'wp_handle_upload', $new_file, 0, 2 );
		add_filter( 'wp_update_attachment_metadata', $parts, PHP_INT_MAX, 2 );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Copy known local bytes into the WordPress sideload temporary file.
			if ( ! $temp || ! copy( $file, $temp ) ) {
				throw new \RuntimeException( 'Attached files could not be copied to WordPress temporary storage.' );
			}
			$copy = media_handle_sideload(
				array(
					'name'     => wp_basename( $file ),
					'tmp_name' => $temp,
				),
				$new_id,
				null,
				wp_slash(
					array(
						'post_title'   => $attachment->post_title,
						'post_excerpt' => $attachment->post_excerpt,
						'post_content' => $attachment->post_content,
					)
				)
			);
			if ( is_wp_error( $copy ) ) {
				throw new \RuntimeException( 'Attached files could not be added to the WordPress Media Library.' );
			}
			$alt = get_post_meta( $attachment->ID, '_wp_attachment_image_alt', true );
			if ( '' !== $alt ) {
				update_post_meta( $copy, '_wp_attachment_image_alt', wp_slash( $alt ) );
			}
			if ( 1 === (int) get_option( 'duplicate_post_copythumbnail' ) && get_post_thumbnail_id( $source->ID ) === $attachment->ID ) {
				set_post_thumbnail( $new_id, $copy );
			}
		} finally {
			remove_filter( 'wp_handle_upload', $new_file, 0 );
			remove_filter( 'wp_update_attachment_metadata', $parts, PHP_INT_MAX );
			if ( $temp && is_file( $temp ) ) {
				wp_delete_file( $temp );
			}
		}
	}
}

/**
 * Run Yoast’s enabled copy hooks and restore the calling request’s context.
 *
 * @param \WP_Post $post Source already checked for editorial permissions.
 * @param array    $files Local files created for rollback cleanup.
 */
function native_copy( \WP_Post $post, array &$files ) {
	if ( ! native_copy_backend() ) {
		return error( 'interfaces_missing', 'The installed Yoast copy service could not be loaded.', 503 );
	}
	$handlers = array(
		10 => array( 'duplicate_post_copy_post_meta_info', 2 ),
		50 => array( 'duplicate_post_copy_post_taxonomies', 2 ),
	);
	foreach ( array(
		20 => array( 'children', 3 ),
		40 => array( 'comments', 2 ),
	) as $priority => list( $name, $accepted ) ) {
		if ( 1 === (int) get_option( 'duplicate_post_copy' . $name ) ) {
			$handlers[ $priority ] = array( 'duplicate_post_copy_' . $name, $accepted );
		}
	}
	$copy_media    = 1 === (int) get_option( 'duplicate_post_copyattachments' );
	$created_hooks = array();
	foreach ( $handlers as $priority => list( $callback, $accepted ) ) {
		if ( ! has_action( 'duplicate_post_after_duplicated', $callback ) ) {
			add_action( 'duplicate_post_after_duplicated', $callback, $priority, $accepted );
			$created_hooks[ $priority ] = $callback;
		}
	}
	$attachment_callback = 'duplicate_post_copy_attachments';
	$restore_attachments = has_action( 'duplicate_post_after_duplicated', $attachment_callback );
	if ( false !== $restore_attachments ) {
		remove_action( 'duplicate_post_after_duplicated', $attachment_callback, $restore_attachments );
	}
	$guard     = static function ( $allowed, $source ) {
		if ( ! $allowed || is_wp_error( post( $source->ID, true ) ) || ( new Permissions_Helper() )->is_rewrite_and_republish_copy( $source ) ) {
			throw new \RuntimeException( 'Copy permission was denied for a source or child.' );
		}
		return true;
	};
	$draft     = static function ( array $data ): array {
		$data['post_status'] = 'draft';
		return $data;
	};
	$die       = static function () {
		return static function () {
			throw new \RuntimeException( 'Yoast or a WordPress extension declined this copy.' );
		};
	};
	$die_hooks = array( 'wp_die_handler', 'wp_die_json_handler', 'wp_die_ajax_handler', 'wp_die_xml_handler', 'wp_die_jsonp_handler', 'wp_die_xmlrpc_handler' );
	$media     = static function ( $id, $source ) use ( &$files, $copy_media ) {
		if ( 'draft' !== get_post_status( $id ) ) {
			throw new \RuntimeException( 'Yoast returned a copy with an unexpected publication status.' );
		}
		if ( $copy_media ) {
			copy_attachments( $id, $source, $files );
		}
	};
	add_action( 'duplicate_post_after_duplicated', $media, 30, 2 );
	add_filter( 'duplicate_post_allow', $guard, PHP_INT_MAX, 2 );
	add_filter( 'duplicate_post_new_post', $draft, PHP_INT_MAX );
	foreach ( $die_hooks as $hook ) {
		add_filter( $hook, $die, PHP_INT_MAX );
	}
	try {
		return duplicate_post_create_duplicate( $post, 'draft' );
	} finally {
		foreach ( $created_hooks as $priority => $callback ) {
			remove_action( 'duplicate_post_after_duplicated', $callback, $priority );
		}
		if ( false !== $restore_attachments ) {
			add_action( 'duplicate_post_after_duplicated', $attachment_callback, $restore_attachments, 2 );
		}
		remove_action( 'duplicate_post_after_duplicated', $media, 30 );
		remove_filter( 'duplicate_post_allow', $guard, PHP_INT_MAX );
		remove_filter( 'duplicate_post_new_post', $draft, PHP_INT_MAX );
		foreach ( $die_hooks as $hook ) {
			remove_filter( $hook, $die, PHP_INT_MAX );
		}
	}
}

/**
 * Retire a copy receipt after the retry window.
 *
 * @param string $key Hashed idempotency key.
 */
function expire_copy( string $key ): void {
	if ( preg_match( '/\A[a-f0-9]{64}\z/', $key ) ) {
		delete_option( RECEIPT . $key );
	}
}

/**
 * Read the authoritative receipt with a database lock inside an editorial transaction.
 *
 * @param string $name Receipt option name.
 */
function locked_batch( string $name ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize concurrent retries and verify the actual stored receipt.
	$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, $name ) );
	if ( $wpdb->last_error ) {
		return error( 'storage', 'WordPress could not lock the batch receipt. Retry with the same request ID.', 503 );
	}
	wp_cache_delete( $name, 'options' );
	return maybe_unserialize( $value );
}

/**
 * Reserve the batch and its original hierarchy for every retry.
 *
 * @param string $key Site-, user- and request-specific hash.
 * @param array  $ids Requested sources in input order.
 * @param array  $groups Selected sources grouped by their outermost selected ancestor.
 */
function begin_batch( string $key, array $ids, array $groups ) {
	$name    = RECEIPT . $key;
	$initial = array(
		'source_ids' => $ids,
		'items'      => array(),
		'complete'   => false,
		'groups'     => $groups,
	);
	return Rewrite\atomic(
		array( min( $ids ) ),
		static function () use ( $name, $key, $ids, $initial ) {
			$new   = RestTools\insert_lock( $name, maybe_serialize( $initial ) );
			$saved = locked_batch( $name );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			if ( ! is_array( $saved ) || ( $saved['source_ids'] ?? null ) !== $ids ) {
				return error( 'request_in_use', 'This request ID belongs to another selection or has an unverified earlier receipt.' );
			}
			if ( ! $saved['complete'] && empty( $saved['groups'] ) ) {
				return new \WP_Error(
					'church_connector_yoast_legacy_batch',
					'This earlier incomplete batch cannot be resumed safely. Check the existing drafts before copying the remaining items.',
					array(
						'status'  => 409,
						'receipt' => $saved,
					)
				);
			}
			if ( $new && true !== wp_schedule_single_event( time() + DAY_IN_SECONDS, EXPIRE_COPY, array( $key ), true ) ) {
				return error( 'storage', 'WordPress could not retain the copy request receipt.', 503 );
			}
			return $saved;
		}
	);
}

/**
 * Capture the actual IDs Yoast produces for selected sources, including children.
 *
 * @param int   $root Source passed to Yoast.
 * @param array $group Selected IDs expected within this native copy.
 * @param array $ids All selected IDs in the request.
 * @param array $files Local files created by the native copy.
 */
function copy_selection( int $root, array $group, array $ids, array &$files ) {
	$source = post( $root, true );
	if ( is_wp_error( $source ) ) {
		return $source;
	}
	$copies = array();
	$track  = static function ( $copy, $original ) use ( &$copies, $ids ) {
		if ( in_array( $original->ID, $ids, true ) ) {
			$copies[ $original->ID ][] = $copy;
		}
	};
	add_action( 'duplicate_post_post_copy', $track, PHP_INT_MAX, 2 );
	try {
		$copy = native_copy( $source, $files );
	} catch ( \RuntimeException $exception ) {
		return error( 'copy', str_starts_with( $exception->getMessage(), 'Attached files' ) ? $exception->getMessage() : 'Yoast or a WordPress extension declined this copy.' );
	} finally {
		remove_action( 'duplicate_post_post_copy', $track, PHP_INT_MAX );
	}
	if ( is_wp_error( $copy ) ) {
		return $copy;
	}
	if ( count( $copies ) !== count( $group ) ) {
		return error( 'hierarchy', 'The copied hierarchy differs from the selection recorded for this batch.' );
	}
	$items = array();
	foreach ( $group as $id ) {
		$created = $copies[ $id ] ?? array();
		$draft   = count( $created ) === 1 && is_int( $created[0] ) ? get_post( $created[0] ) : null;
		if ( ! $draft || 'draft' !== $draft->post_status || (int) get_post_meta( $draft->ID, '_dp_original', true ) !== $id ) {
			return error( 'copy_verification', 'WordPress could not verify the new Yoast draft.', 503 );
		}
		$items[ $id ] = array(
			'original_id' => $id,
			'copy'        => describe( $draft ),
		);
	}
	return $items;
}

/**
 * Commit a native copy and its receipt together, or record a rolled-back item failure.
 *
 * @param string         $name Receipt option name.
 * @param int            $root Root of this group.
 * @param array          $group Selected sources covered by this root.
 * @param array          $files Local files to clean up on rollback.
 * @param \WP_Error|null $item_error Failure of the native copy, distinct from a receipt/storage failure.
 */
function batch_step( string $name, int $root, array $group, array &$files, ?\WP_Error &$item_error ): array|\WP_Error {
	return Rewrite\atomic(
		$group,
		static function () use ( $name, $root, $group, &$files, &$item_error ) {
			$saved = locked_batch( $name );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			if ( ! is_array( $saved ) || ( $saved['groups'][ $root ] ?? null ) !== $group ) {
				return error( 'request_expired', 'The saved batch is no longer available. Check its drafts before starting another request.' );
			}
			$items = array_column( $saved['items'], null, 'original_id' );
			if ( isset( $items[ $root ] ) ) {
				return $saved;
			}
			if ( is_wp_error( $item_error ) ) {
				foreach ( $group as $id ) {
					$items[ $id ] = array(
						'original_id' => $id,
						'error'       => $item_error->get_error_message(),
					);
				}
			} else {
				$created = copy_selection( $root, $group, $saved['source_ids'], $files );
				if ( is_wp_error( $created ) ) {
					$item_error = $created;
					return $created;
				}
				$items += $created;
			}
			$saved['items'] = array();
			foreach ( $saved['source_ids'] as $id ) {
				if ( isset( $items[ $id ] ) ) {
					$saved['items'][] = $items[ $id ];
				}
			}
			$saved['complete'] = count( $saved['items'] ) === count( $saved['source_ids'] );
			update_option( $name, $saved, false );
			if ( locked_batch( $name ) !== $saved ) {
				return error( 'storage', 'The batch receipt could not be saved. Retry with the same request ID.', 503 );
			}
			foreach ( $created ?? array() as $id => $item ) {
				$copy_id = $item['copy']['id'];
				Rewrite\clear_read_caches( $copy_id );
				$copy = get_post( $copy_id );
				if ( ! $copy || describe( $copy ) !== $item['copy'] || (int) get_post_meta( $copy_id, '_dp_original', true ) !== $id ) {
					return error( 'copy_verification', 'A saved draft changed while recording the batch. Retry with the same request ID.', 503 );
				}
			}
			return $saved;
		},
		static function () use ( &$files ): void {
			// Disarm shutdown cleanup before post-commit cache hooks can interrupt the request.
			$files = array();
		}
	);
}

/**
 * Remove only uploads pending in the interrupted or rolled-back group.
 *
 * @param array $files Paths captured by native upload and metadata callbacks.
 */
function cleanup_copy_files( array &$files ): void {
	if ( ! $files ) {
		return;
	}
	$uploads = realpath( wp_get_upload_dir()['basedir'] );
	foreach ( array_unique( $files ) as $file ) {
		if ( $uploads && is_file( $file ) ) {
			wp_delete_file_from_directory( $file, $uploads );
		}
	}
	$files = array();
}

/**
 * Copy independently and retain each result so a bulk retry cannot repeat it.
 *
 * @param mixed $input Source IDs and a client request UUID.
 */
function apply_copy( $input ) {
	$result = authorize( $input, array( 'ids', 'request_id' ) );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$ids = $input['ids'] ?? null;
	$key = $input['request_id'] ?? null;
	if ( ! is_array( $ids ) || ! array_is_list( $ids ) || count( $ids ) < 1 || count( $ids ) > 20
		|| ! is_string( $key ) || ! wp_is_uuid( $key, 4 ) ) {
		return error( 'input', 'Supply one to twenty distinct item IDs and a v4 UUID request_id.', 400 );
	}
	$ids           = array_values( array_unique( $ids, SORT_REGULAR ) );
	$groups        = array();
	$copy_children = 1 === (int) get_option( 'duplicate_post_copychildren' );
	foreach ( $ids as $id ) {
		$source = post( $id, true );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( ( new Permissions_Helper() )->is_rewrite_and_republish_copy( $source ) ) {
			return error( 'rewrite_copy', 'Choose an original or an ordinary copy for this operation.' );
		}
		$ancestors         = $copy_children && is_post_type_hierarchical( $source->post_type ) ? array_intersect( get_post_ancestors( $source ), $ids ) : array();
		$root              = $ancestors ? array_last( $ancestors ) : $id;
		$groups[ $root ][] = $id;
	}
	$key   = hash( 'sha256', Connector\identity_fingerprint( Connector\current_identity() ) . ':' . get_current_user_id() . ':' . strtolower( $key ) );
	$saved = begin_batch( $key, $ids, $groups );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	if ( ! $saved['complete'] ) {
		$files   = array();
		$cleanup = static function () use ( &$files ): void {
			cleanup_copy_files( $files );
		};
		register_shutdown_function( $cleanup );
		foreach ( $saved['groups'] as $root => $group ) {
			$item_error = null;
			$saved      = batch_step( RECEIPT . $key, $root, $group, $files, $item_error );
			if ( is_wp_error( $saved ) ) {
				$cleanup();
				if ( is_wp_error( $item_error ) ) {
					$saved = batch_step( RECEIPT . $key, $root, $group, $files, $item_error );
				}
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
			}
		}
	}
	unset( $saved['groups'] );
	return $saved;
}

/**
 * Remove an ordinary copy’s original reference through Yoast REST.
 *
 * @param mixed $input Bound-site request and ordinary copy ID.
 */
function apply_unlink( $input ) {
	$result = authorize( $input, array( 'id' ), false );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$post = post( $input['id'] ?? null );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( ( new Permissions_Helper() )->is_rewrite_and_republish_copy( $post ) ) {
		return error( 'rewrite_copy', 'Use the reviewed discard operation for a linked rewrite.' );
	}
	if ( ! metadata_exists( 'post', $post->ID, '_dp_original' ) ) {
		return array(
			'id'       => $post->ID,
			'unlinked' => true,
		);
	}
	$response = rest_do_request( new \WP_REST_Request( 'DELETE', '/duplicate-post/v1/original/' . $post->ID ) );
	return $response->is_error() ? $response->as_error() : array(
		'id'       => $post->ID,
		'unlinked' => true,
	);
}

/**
 * Check the shared transport permission before operation-specific checks.
 */
function permission(): bool {
	return Connector\is_bound() && true === RestTools\permission();
}

/** One allowlisted operation table drives both transports. */
function operations(): array {
	$id       = array(
		'type'    => 'integer',
		'minimum' => 1,
	);
	$token    = array(
		'type'    => 'string',
		'pattern' => '^[a-f0-9]{64}$',
	);
	$approved = array(
		'type' => 'boolean',
		'enum' => array( true ),
	);
	return array(
		'yoast-duplicate-post-status'     => array( 'Check Yoast Duplicate Post readiness', 'Reports installed and supported versions and the signed-in user’s ability to copy.', __NAMESPACE__ . '\diagnostics', array() ),
		'get-yoast-copy'                  => array( 'Read original and copy relationships', 'Reads a post and its Yoast original or rewrite draft and schedule state.', __NAMESPACE__ . '\get_copy', array( 'id' => $id ) ),
		'apply-yoast-copy'                => array(
			'Copy posts to new Yoast drafts',
			'Creates drafts using Yoast settings. A selected child copied under its parent is included once. Reuse the same v4 UUID to resume an interrupted batch within one day.',
			__NAMESPACE__ . '\apply_copy',
			array(
				'ids'        => array(
					'type'        => 'array',
					'items'       => $id,
					'minItems'    => 1,
					'maxItems'    => 20,
					'uniqueItems' => true,
				),
				'request_id' => array(
					'type'      => 'string',
					'maxLength' => 36,
				),
			),
		),
		'apply-yoast-start-rewrite'       => array( 'Start or resume a Yoast rewrite', 'Creates or resumes a private working draft linked to the selected published original. Edit the returned draft ID.', '\ChurchWebsiteConnector\YoastRepublish\start', array( 'id' => $id ) ),
		'preview-yoast-republish'         => array(
			'Compare and review a Yoast rewrite',
			'Previews all supported draft changes and reports conflicts or omitted fields. Optional date_local schedules the reviewed changes in the site timezone.',
			'\ChurchWebsiteConnector\YoastRepublish\preview',
			array( 'id' => $id ),
			array(
				'date_local' => array(
					'type'      => 'string',
					'maxLength' => 19,
				),
			),
		),
		'apply-yoast-republish'           => array(
			'Apply an approved Yoast action',
			'Applies, schedules, cancels or discards a rewrite after approval of the supplied preview token. Report the read-back status.',
			'\ChurchWebsiteConnector\YoastRepublish\apply',
			array(
				'id'            => $id,
				'preview_token' => $token,
				'approved'      => $approved,
			),
		),
		'diagnose-yoast-discard'          => array(
			'Diagnose an unmanaged rewrite discard refusal',
			'Check discard_existing for the published original id and expected draft_id. Read only. No preview or approval is issued.',
			'\ChurchWebsiteConnector\YoastRepublish\diagnose_discard',
			array(
				'id'       => $id,
				'draft_id' => $id,
			),
		),
		'preview-yoast-cancel-or-discard' => array(
			'Review cancellation or discard of a Yoast rewrite',
			'Cancel a waiting schedule and keep its draft, or move the working draft to Trash. For an unmanaged linked draft use discard_existing only after checking both IDs. Approve the preview through apply-yoast-republish.',
			'\ChurchWebsiteConnector\YoastRepublish\preview_stop',
			array(
				'id'     => $id,
				'action' => array(
					'type' => 'string',
					'enum' => array( 'cancel', 'discard', 'discard_existing' ),
				),
			),
		),
		'apply-yoast-unlink-copy'         => array( 'Unlink an ordinary Yoast copy', 'Removes the original reference from an ordinary copy using Yoast REST permissions.', __NAMESPACE__ . '\apply_unlink', array( 'id' => $id ) ),
	);
}

/**
 * Register the fixed operations in the selected transport.
 *
 * @param bool $rest Whether to register REST routes or WordPress abilities.
 */
function register( bool $rest ): void {
	if ( ! Connector\is_bound() || ! Connector\feature_enabled( 'rest_tools' ) || ( ! $rest && ! function_exists( 'wp_register_ability' ) ) ) {
		return;
	}
	foreach ( operations() as $name => $definition ) {
		list( $label, $description, $callback, $required ) = $definition;
		$fields = array(
			'site_url' => array(
				'type' => 'string',
				'enum' => array( Connector\bound_site() ),
			),
		) + $required + ( $definition[4] ?? array() );
		$keys   = array_merge( array( 'site_url' ), array_keys( $required ) );
		$read   = in_array( $name, array( 'yoast-duplicate-post-status', 'get-yoast-copy', 'diagnose-yoast-discard' ), true );
		if ( $rest ) {
			foreach ( $keys as $key ) {
				$fields[ $key ]['required'] = true;
			}
			register_rest_route(
				'church-connector/v1',
				'/duplicate-post/' . $name,
				array(
					'methods'             => $read ? 'GET' : 'POST',
					'args'                => $fields,
					'permission_callback' => __NAMESPACE__ . '\permission',
					'callback'            => static fn( \WP_REST_Request $request ) => $callback( $request->get_params() ),
				)
			);
		} else {
			wp_register_ability(
				'church-connector/' . $name,
				array(
					'label'               => $label,
					'description'         => $description,
					'category'            => 'church-connector',
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => $fields,
						'required'             => $keys,
						'additionalProperties' => false,
					),
					'permission_callback' => __NAMESPACE__ . '\permission',
					'execute_callback'    => $callback,
					'meta'                => array(
						'show_in_rest' => false,
						'mcp'          => array( 'public' => true ),
						'annotations'  => array(
							'readonly'    => $read,
							'destructive' => in_array( $name, array( 'apply-yoast-republish', 'apply-yoast-unlink-copy' ), true ),
							'idempotent'  => $read || 'apply-yoast-copy' === $name,
						),
					),
				)
			);
		}
	}
}

add_action( 'wp_abilities_api_init', static fn() => register( false ) );
add_action( 'rest_api_init', static fn() => register( true ) );
add_action( EXPIRE_COPY, __NAMESPACE__ . '\expire_copy' );
