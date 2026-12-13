<?php
/**
 * Structural items in the WS Form design editor.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Integrations\Forms;

defined( 'ABSPATH' ) || exit;

/** The only kinds of design item that support structural edits. */
enum NodeKind: string {
	case Tab     = 'tab';
	case Section = 'section';
	case Field   = 'field';

	/**
	 * Read only the siblings at the approved insertion point.
	 *
	 * @param array $design    Editor layout from the native form.
	 * @param int   $parent_id Parent section or tab, or zero for top-level tabs.
	 */
	public function siblings( array $design, int $parent_id ): array {
		return match ( $this ) {
			self::Tab => $design['groups'],
			self::Section => nodes( $design, 'tab' )[ $parent_id ]['sections'] ?? array(),
			self::Field => nodes( $design, 'section' )[ $parent_id ]['fields'] ?? array(),
		};
	}
}
