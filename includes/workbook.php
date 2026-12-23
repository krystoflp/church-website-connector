<?php
/**
 * Bounded, read-only validation of ordinary XLSX packages.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Workbook;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

const MIME    = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
const SHEET   = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const REL     = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';

/**
 * Accept ordinary stored/DEFLATE ZIP32 entries. Never extract files to disk.
 *
 * @param string $bytes Original workbook.
 */
function entries( string $bytes ): ?array {
	$end = strlen( $bytes ) - 22;
	if ( $end < 46 || ! str_starts_with( $bytes, "PK\x03\x04" ) || "PK\x05\x06" !== substr( $bytes, $end, 4 ) ) {
		return null;
	}
	$index  = unpack( 'vdisk/vstart/vcount/vtotal/Vlength/Voffset/vcomment', $bytes, $end + 4 );
	$cursor = $index['offset'];
	if ( $index['disk'] || $index['start'] || $index['comment'] || $index['count'] !== $index['total'] || $index['total'] > 512 || $cursor + $index['length'] !== $end ) {
		return null;
	}
	$list  = array();
	$seen  = array();
	$total = 0;
	for ( $i = 0; $i < $index['total']; ++$i ) {
		if ( $cursor + 46 > $end || "PK\x01\x02" !== substr( $bytes, $cursor, 4 ) ) {
			return null;
		}
		$item    = unpack( 'vflags/vmethod/x4/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/x6/Voffset', $bytes, $cursor + 8 );
		$name    = substr( $bytes, $cursor + 46, $item['name'] );
		$cursor += 46 + $item['name'] + $item['extra'] + $item['comment'];
		$offset  = $item['offset'];
		$total  += $item['size'];
		if ( $cursor > $end || $item['disk'] || ( $item['flags'] & ~0x080e ) || ! in_array( $item['method'], array( 0, 8 ), true )
			|| $item['size'] > 16 * MB_IN_BYTES || $total > 48 * MB_IN_BYTES || $item['name'] > 240
			|| isset( $seen[ strtolower( $name ) ] ) || isset( $list[ $offset ] ) || $offset + 30 > $index['offset']
			|| ! preg_match( '~^(?:[a-zA-Z0-9_-]+/)*(?:[a-zA-Z0-9_.\[\]-]*\.(?:xml|rels)|[a-zA-Z0-9_-]+\.(?:png|jpeg|jpg|gif))$~D', $name )
			|| preg_match( '~vba|macro|activex|embeddings/|externallinks/|customui/|oleobject~i', $name ) ) {
			return null;
		}
		$seen[ strtolower( $name ) ] = true;
		$list[ $offset ]             = $item + array( 'path' => $name );
	}
	if ( $cursor !== $end || ! isset( $list[0] ) ) {
		return null;
	}
	ksort( $list );
	$next = 0;
	foreach ( $list as $offset => &$item ) {
		$local         = unpack( 'Vmagic/x2/vflags/vmethod/x4/Vcrc/Vpacked/Vsize/vname/vextra', $bytes, $offset );
		$item['start'] = $offset + 30 + $local['name'] + $local['extra'];
		$next_end      = $item['start'] + $item['packed'];
		if ( $next !== $offset || 0x04034b50 !== $local['magic'] || $next_end > $index['offset']
			|| $item['flags'] !== $local['flags'] || $item['method'] !== $local['method']
			|| substr( $bytes, $offset + 30, $local['name'] ) !== $item['path'] ) {
			return null;
		}
		$next = $next_end;
		if ( $item['flags'] & 8 ) {
			if ( "PK\x07\x08" === substr( $bytes, $next, 4 ) ) {
				$next += 4;
			}
			if ( $next + 12 > $index['offset'] ) {
				return null;
			}
			$local = unpack( 'Vcrc/Vpacked/Vsize', $bytes, $next );
			$next += 12;
		}
		foreach ( array( 'crc', 'packed', 'size' ) as $field ) {
			if ( $local[ $field ] !== $item[ $field ] ) {
				return null;
			}
		}
	}
	return $next === $index['offset'] ? $list : null;
}

/**
 * Check package relationships and XML without resolving entities or loading a DOM.
 *
 * @param string $path Package part.
 * @param string $xml Uncompressed bytes.
 * @param array  $facts Workbook relationships.
 */
function inspect_xml( string $path, string $xml, array &$facts ): bool {
	if ( '' === $xml || str_contains( $xml, "\0" ) || false !== stripos( $xml, '<!DOCTYPE' ) ) {
		return false;
	}
	$parser = xml_parser_create_ns( 'UTF-8', '|' );
	xml_parser_set_option( $parser, XML_OPTION_CASE_FOLDING, false );
	$root     = null;
	$accepted = true;
	$start    = static function ( \XMLParser $parser, string $name, array $attrs ) use ( $path, &$facts, &$root, &$accepted ): void {
		if ( ! $accepted ) {
			return;
		}
		if ( null === $root ) {
			$root = $name;
			if ( SHEET . '|worksheet' === $name ) {
				$facts['worksheets'][ $path ] = true;
			}
			if ( 'xl/workbook.xml' === $path && SHEET . '|workbook' !== $name ) {
				$accepted = false;
				return;
			}
		}
		if ( '[Content_Types].xml' === $path ) {
			$type = $attrs['ContentType'] ?? '';
			if ( preg_match( '/macro|vba|oleobject|activex/i', $type ) ) {
				$accepted = false;
				return;
			}
			if ( 'http://schemas.openxmlformats.org/package/2006/content-types|Override' === $name
				&& '/xl/workbook.xml' === ( $attrs['PartName'] ?? null ) && MIME . '.main+xml' === $type ) {
				$facts['type'] = true;
			}
		} elseif ( str_ends_with( $path, '.rels' ) && ( 'Relationship' === $name || str_ends_with( $name, '|Relationship' ) ) ) {
			$type   = $attrs['Type'] ?? '';
			$target = $attrs['Target'] ?? '';
			if ( PACKAGE . '|Relationship' !== $name || preg_match( '/macro|vba|oleobject|activex|externalLink/i', $type )
				|| ( 'External' === ( $attrs['TargetMode'] ?? null ) && REL . '/hyperlink' !== $type ) ) {
				$accepted = false;
				return;
			}
			if ( '_rels/.rels' === $path && REL . '/officeDocument' === $type ) {
				$facts['document'] = 'xl/workbook.xml' === ltrim( $target, '/' );
			}
			if ( 'xl/_rels/workbook.xml.rels' === $path && REL . '/worksheet' === $type ) {
				$id = $attrs['Id'] ?? '';
				if ( '' === $id || isset( $facts['targets'][ $id ] ) ) {
					$accepted = false;
					return;
				}
				$facts['targets'][ $id ] = str_starts_with( $target, '/' ) ? substr( $target, 1 ) : 'xl/' . $target;
			}
		} elseif ( 'xl/workbook.xml' === $path && SHEET . '|sheet' === $name ) {
			$id = $attrs[ REL . '|id' ] ?? '';
			if ( ! $id || isset( $facts['sheets'][ $id ] ) ) {
				$accepted = false;
				return;
			}
			$facts['sheets'][ $id ] = true;
		}
	};
	xml_set_element_handler( $parser, $start, null );
	return 1 === xml_parse( $parser, $xml, true ) && $accepted && null !== $root;
}

/**
 * Read a ZIP member through zlib's bounded gzip stream API. Corrupt data
 * returns false without changing the application's PHP error handler.
 *
 * ZIP and gzip both use raw DEFLATE. Supply the fixed gzip header and the
 * member's CRC and length as the trailer. Only local bytes enter the stream.
 *
 * @param string $part Raw DEFLATE stream.
 * @param int    $limit Checked uncompressed size.
 * @param int    $crc Expected CRC from the ZIP directory.
 */
function inflate_part( string $part, int $limit, int $crc ): string|false {
	$gzip   = "\x1f\x8b\x08\x00\x00\x00\x00\x00\x00\xff" . $part . pack( 'VV', $crc, $limit );
	$stream = gzopen( 'data://application/gzip,' . rawurlencode( $gzip ), 'rb' );
	if ( false === $stream ) {
		return false;
	}
	try {
		$bytes = gzread( $stream, $limit + 1 );
		return gzeof( $stream ) ? $bytes : false;
	} finally {
		gzclose( $stream );
	}
}

/** Check parser support before opening a local data stream. */
function supported(): bool {
	return function_exists( 'xml_parser_create_ns' ) && function_exists( 'gzopen' )
		&& ini_get( 'allow_url_fopen' ) && in_array( 'data', stream_get_wrappers(), true );
}

/**
 * Inspect every part and require a connected macro-free workbook.
 *
 * @param string $bytes Original bytes.
 */
function valid( string $bytes ): bool {
	if ( strlen( $bytes ) > Connector\PdfUpload\MAX_BYTES || ! supported() ) {
		return false;
	}
	$list = entries( $bytes );
	if ( ! $list ) {
		return false;
	}
	$facts = array();
	foreach ( $list as $item ) {
		$part = substr( $bytes, $item['start'], $item['packed'] );
		if ( 8 === $item['method'] ) {
			$part = inflate_part( $part, $item['size'], $item['crc'] );
		}
		if ( false === $part || strlen( $part ) !== $item['size'] || crc32( $part ) !== $item['crc'] ) {
			return false;
		}
		if ( preg_match( '/\.(xml|rels)$/D', $item['path'] ) && ! inspect_xml( $item['path'], $part, $facts ) ) {
			return false;
		}
	}
	if ( empty( $facts['type'] ) || empty( $facts['document'] ) || empty( $facts['sheets'] ) ) {
		return false;
	}
	foreach ( $facts['sheets'] as $id => $unused ) {
		if ( ! isset( $facts['targets'][ $id ], $facts['worksheets'][ $facts['targets'][ $id ] ] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Verify only the exact original URL derived from an existing local upload.
 *
 * @param array $media Local identity.
 */
function public_copy( array $media ): bool {
	$url      = $media['url'];
	$relative = get_post_meta( $media['attachment_id'], '_wp_attached_file', true );
	if ( ! is_string( $relative ) || ! preg_match( '~^(?:[0-9]{4}/[0-9]{2}/)?[a-zA-Z0-9_-][a-zA-Z0-9_.-]*\.[a-zA-Z0-9]+$~D', $relative )
		|| wp_get_upload_dir()['baseurl'] . '/' . $relative !== $url || ! str_starts_with( $url, trailingslashit( Connector\bound_site() ) ) ) {
		return false;
	}
	$response = wp_safe_remote_get(
		$url,
		array(
			'redirection'         => 0,
			'cookies'             => array(),
			'timeout'             => 12,
			'limit_response_size' => $media['bytes'] + 1,
		)
	);
	$body     = wp_remote_retrieve_body( $response );
	return 200 === wp_remote_retrieve_response_code( $response ) && strlen( $body ) === $media['bytes'] && hash( 'sha256', $body ) === $media['sha256'];
}

/**
 * Recheck the stored original. Do not re-encode or modify the file.
 *
 * @param int  $id Media Library attachment.
 * @param bool $inspect Validate the workbook before using it as a successor.
 */
function original( int $id, bool $inspect = false ): ?array {
	require_once __DIR__ . '/post-files.php';
	wp_cache_delete( $id, 'posts' );
	wp_cache_delete( $id, 'post_meta' );
	$post = get_post( $id );
	if ( ! $post || 'attachment' !== $post->post_type || 'inherit' !== $post->post_status || ! current_user_can( 'read_post', $id ) ) {
		return null;
	}
	$path = Connector\PostFiles\reviewable_upload( $id );
	$url  = wp_get_attachment_url( $id );
	if ( ! $path || ! $url || ! str_starts_with( $url, trailingslashit( Connector\bound_site() ) )
		|| get_attached_file( $id ) !== $path || wp_check_filetype( $path )['type'] !== $post->post_mime_type ) {
		return null;
	}
	clearstatcache( true, $path );
	$size = wp_filesize( $path );
	if ( ! $size || $size > 50 * MB_IN_BYTES ) {
		return null;
	}
	if ( $inspect && MIME === $post->post_mime_type ) {
		if ( $size > Connector\PdfUpload\MAX_BYTES ) {
			return null;
		}
		try {
			$file  = new \SplFileObject( $path, 'rb' );
			$bytes = $file->fread( $size + 1 );
		} catch ( \RuntimeException ) {
			return null;
		}
		if ( false === $bytes || strlen( $bytes ) !== $size || ! valid( $bytes ) ) {
			return null;
		}
		$digest = hash( 'sha256', $bytes );
	} else {
		$digest = hash_file( 'sha256', $path );
	}
	return $digest ? array(
		'attachment_id' => $id,
		'url'           => $url,
		'mime'          => $post->post_mime_type,
		'filename'      => wp_basename( $path ),
		'bytes'         => $size,
		'sha256'        => $digest,
	) : null;
}

/**
 * Match an approved successor to a different original of the same type.
 *
 * @param int    $old Previous attachment ID.
 * @param int    $replacement_id Successor ID.
 * @param string $digest Approved successor SHA-256.
 * @param bool   $check_public Check signed-out bytes as well as stored bytes.
 */
function pair( int $old, int $replacement_id, string $digest, bool $check_public ): ?array {
	$before = original( $old );
	$after  = original( $replacement_id, true );
	if ( ! $before || ! $after || $before['mime'] !== $after['mime'] || $before['url'] === $after['url']
		|| $before['sha256'] === $after['sha256'] || $after['sha256'] !== $digest || ( $check_public && ! public_copy( $after ) ) ) {
		return null;
	}
	return array(
		'previous'    => $before,
		'replacement' => $after,
	);
}

/**
 * Upload the exact customer-approved bytes using the core media controller.
 *
 * @param mixed $input Site, filename, digest and canonical base64.
 */
function upload( mixed $input ): array|\WP_Error {
	$permission = Connector\PdfUpload\permission();
	if ( is_wp_error( $permission ) ) {
		return $permission;
	}
	$filename = $input['filename'] ?? null;
	$encoded  = $input['data_base64'] ?? null;
	if ( ! is_array( $input ) || array_diff( array_keys( $input ), array( 'site_url', 'filename', 'data_base64', 'sha256' ) )
		|| ( $input['site_url'] ?? null ) !== Connector\bound_site() || ! is_string( $filename )
		|| ! preg_match( '/^[a-z0-9_-][a-z0-9_ .-]{0,194}\.xlsx$/iD', $filename )
		|| MIME !== wp_check_filetype( $filename, get_allowed_mime_types() )['type']
		|| ! is_string( $encoded ) || strlen( $encoded ) > Connector\PdfUpload\MAX_BASE64 ) {
		return RestTools\error( 'xlsx_input', 'Check the exact site, allowed XLSX filename and 10 MiB upload limit.' );
	}
	if ( ! supported() ) {
		return RestTools\error( 'xlsx_runtime', 'Workbook validation is unavailable. PHP XML, zlib and the local data stream wrapper with allow_url_fopen are required.', 503 );
	}
	$bytes = Connector\PdfUpload\decode_upload( $encoded );
	if ( ! $bytes || strlen( $bytes ) > wp_max_upload_size()
		|| hash( 'sha256', $bytes ) !== ( $input['sha256'] ?? null ) || ! valid( $bytes ) ) {
		return RestTools\error( 'xlsx_invalid', 'Check the original digest, size and workbook format. Only bounded macro-free XLSX workbooks with ordinary worksheets are supported.' );
	}
	$request = new \WP_REST_Request( 'POST', '/wp/v2/media' );
	$request->set_header( 'Content-Type', MIME );
	$request->set_header( 'Content-Disposition', 'attachment; filename="' . sanitize_file_name( $filename ) . '"' );
	$request->set_body( $bytes );
	$response = RestTools\checked_response( rest_do_request( $request ) );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$id    = $response->get_data()['id'] ?? null;
	$media = 201 === $response->get_status() && is_int( $id ) ? original( $id ) : null;
	if ( ! $media || MIME !== $media['mime'] || strlen( $bytes ) !== $media['bytes'] || $media['sha256'] !== $input['sha256'] ) {
		return RestTools\error( 'xlsx_storage', 'WordPress refused the workbook or stored bytes could not be verified. Inspect the Media Library before retrying.', 502 );
	}
	return $media + array(
		'site_url'        => Connector\bound_site(),
		'public_verified' => public_copy( $media ),
	);
}

/** Register only on a bound website with REST tools enabled. */
function register_upload(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! Connector\feature_enabled( 'rest_tools' ) ) {
		return;
	}
	$fields = array(
		'site_url'    => array(
			'type' => 'string',
			'enum' => array( Connector\bound_site() ),
		),
		'filename'    => array(
			'type'      => 'string',
			'maxLength' => 200,
		),
		'sha256'      => array(
			'type'    => 'string',
			'pattern' => '^[a-f0-9]{64}$',
		),
		'data_base64' => array(
			'type'      => 'string',
			'maxLength' => Connector\PdfUpload\MAX_BASE64,
		),
	);
	wp_register_ability(
		'church-connector/upload-xlsx',
		array(
			'label'               => 'Upload and verify an Excel workbook',
			'description'         => 'WRITE: public upload of an approved original macro-free XLSX up to 10 MiB. Supply the original SHA-256 and canonical base64. Inspect hidden content before upload. Check public_verified. If false, the attachment already exists. Investigate the download without re-uploading.',
			'category'            => 'church-connector',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => $fields,
				'required'             => array_keys( $fields ),
				'additionalProperties' => false,
			),
			'permission_callback' => 'ChurchWebsiteConnector\PdfUpload\permission',
			'execute_callback'    => __NAMESPACE__ . '\\upload',
			'meta'                => array(
				'show_in_rest' => false,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_upload' );
