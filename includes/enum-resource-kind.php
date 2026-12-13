<?php
/**
 * Resource kinds for REST metadata tools.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;

/** Keep the public resource names and order stable across REST and MCP. */
enum ResourceKind: string {
	case Post  = 'post';
	case Page  = 'page';
	case Media = 'media';

	/**
	 * Reject non-string keys without allowing scalar coercion.
	 *
	 * @param mixed $kind Requested or stored resource name.
	 */
	public static function parse( mixed $kind ): ?self {
		return is_string( $kind ) ? self::tryFrom( $kind ) : null;
	}

	/** Fields that may be reviewed and written for this resource. */
	public function fields(): array {
		return match ( $this ) {
			self::Post => array( 'title', 'excerpt', 'slug', 'featured_media', 'categories', 'tags', 'comment_status', 'ping_status' ),
			self::Page => array( 'title', 'excerpt', 'slug', 'featured_media', 'parent', 'menu_order', 'comment_status', 'ping_status' ),
			self::Media => array( 'title', 'alt_text', 'caption', 'description' ),
		};
	}

	/** Core collection under the fixed wp/v2 namespace. */
	public function collection(): string {
		return match ( $this ) {
			self::Post => 'posts',
			self::Page => 'pages',
			self::Media => 'media',
		};
	}
}
